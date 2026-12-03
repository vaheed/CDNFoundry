package main

import (
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// Counter-backed usage. Each cell closes UTC-aligned five-minute buckets with a sequence number per generation and keeps the newest
// few. The agent pulls them about once a minute into a durable journal and sends them to the control plane, which acknowledges every
// report it has accounted for. A report leaves the journal only after that answer, so a control-plane outage keeps them, bounded to
// the limits below. A sequence the agent never saw (a restart of the agent, a pull that came too late) is sent as an explicit lost
// marker, so the control plane records an interval that is missing, never a zero. Nothing here is on the request path of a cell.
const (
	usagePullInterval      = time.Minute
	usageBatchSize         = 24
	usageBatchesPerSync    = 4
	usageBucketSeconds     = 300
	usageMaximumLostMarker = 288 // one day of buckets
	usageJournalReports    = 2000
	usageJournalBytes      = 10 << 20
)

var (
	usageCellPattern       = regexp.MustCompile(`^cell-(0[1-9]|[12][0-9]|3[0-2])$`)
	usageGenerationPattern = regexp.MustCompile(`^[A-Za-z0-9-]{8,64}$`)
)

type usageReport struct {
	Cell         string          `json:"cell"`
	Generation   string          `json:"generation"`
	Sequence     uint64          `json:"sequence"`
	BucketStart  int64           `json:"bucket_start"`
	Partial      bool            `json:"partial,omitempty"`
	Lost         bool            `json:"lost,omitempty"`
	Domains      json.RawMessage `json:"domains,omitempty"`
	Unattributed json.RawMessage `json:"unattributed,omitempty"`
}

type usageCellState struct {
	Generation string `json:"generation"`
	Seen       uint64 `json:"seen"`
	Base       int64  `json:"base"`
}

type usageJournal struct {
	Cells   map[string]usageCellState `json:"cells"`
	Reports []usageReport             `json:"reports"`
}

type usageListing struct {
	Cell       string        `json:"cell"`
	Generation string        `json:"generation"`
	Base       int64         `json:"base"`
	Highest    uint64        `json:"highest"`
	Buckets    []usageReport `json:"buckets"`
}

type usageResult struct {
	Cell       string `json:"cell"`
	Generation string `json:"generation"`
	Sequence   uint64 `json:"sequence"`
	Result     string `json:"result"`
}

func (j *usageJournal) lostMarker(cell, generation string, base int64, sequence uint64) usageReport {
	return usageReport{Cell: cell, Generation: generation, Sequence: sequence, BucketStart: base + int64(sequence-1)*usageBucketSeconds, Lost: true}
}

// ingest adds the buckets of one cell's listing that the journal has not seen. A new generation starts a new sequence space.
func (j *usageJournal) ingest(listing usageListing) {
	if j.Cells == nil {
		j.Cells = map[string]usageCellState{}
	}
	if !usageCellPattern.MatchString(listing.Cell) || !usageGenerationPattern.MatchString(listing.Generation) || listing.Base <= 0 || listing.Base%usageBucketSeconds != 0 {
		return
	}
	state := j.Cells[listing.Cell]
	if state.Generation != listing.Generation {
		state = usageCellState{Generation: listing.Generation, Base: listing.Base}
	}
	sort.Slice(listing.Buckets, func(a, b int) bool { return listing.Buckets[a].Sequence < listing.Buckets[b].Sequence })
	missing := func(from, to uint64) {
		// Only the most recent day of missing buckets is marked: older ones stay an open gap in the control plane's ledger.
		if to >= from && to-from+1 > usageMaximumLostMarker {
			from = to - usageMaximumLostMarker + 1
		}
		for sequence := from; sequence <= to && sequence >= from; sequence++ {
			j.Reports = append(j.Reports, j.lostMarker(listing.Cell, listing.Generation, state.Base, sequence))
		}
	}
	for _, bucket := range listing.Buckets {
		if bucket.Sequence <= state.Seen || bucket.Sequence == 0 || bucket.BucketStart != state.Base+int64(bucket.Sequence-1)*usageBucketSeconds {
			continue
		}
		missing(state.Seen+1, bucket.Sequence-1)
		bucket.Cell, bucket.Generation = listing.Cell, listing.Generation
		j.Reports = append(j.Reports, bucket)
		state.Seen = bucket.Sequence
	}
	// Buckets the cell closed and has already dropped from its ring are missing for good.
	if listing.Highest > state.Seen {
		missing(state.Seen+1, listing.Highest)
		state.Seen = listing.Highest
	}
	j.Cells[listing.Cell] = state
}

func (r usageReport) size() int { return 160 + len(r.Domains) + len(r.Unattributed) }

// bound keeps the journal inside its limits. For the byte limit the oldest report with counts becomes a lost marker, so the loss is
// explicit and the space is freed. For the count limit the oldest lost markers go first and only then the oldest reports, which the
// control plane sees as a gap in the sequence, never as zero.
func (j *usageJournal) bound() {
	total := 0
	for _, report := range j.Reports {
		total += report.size()
	}
	for index := 0; total > usageJournalBytes && index < len(j.Reports); index++ {
		if j.Reports[index].Lost {
			continue
		}
		before := j.Reports[index].size()
		j.Reports[index] = usageReport{Cell: j.Reports[index].Cell, Generation: j.Reports[index].Generation, Sequence: j.Reports[index].Sequence, BucketStart: j.Reports[index].BucketStart, Lost: true}
		total -= before - j.Reports[index].size()
	}
	for len(j.Reports) > usageJournalReports {
		drop := 0
		for index, report := range j.Reports {
			if report.Lost {
				drop = index
				break
			}
		}
		j.Reports = append(j.Reports[:drop], j.Reports[drop+1:]...)
	}
}

func (j *usageJournal) batch() []usageReport {
	if len(j.Reports) > usageBatchSize {
		return j.Reports[:usageBatchSize]
	}
	return j.Reports
}

// acknowledge removes every report the control plane answered, whatever the answer: accepted, a duplicate and a refusal are all final.
func (j *usageJournal) acknowledge(results []usageResult) {
	answered := make(map[string]bool, len(results))
	for _, result := range results {
		answered[result.Cell+"|"+result.Generation+"|"+strconv.FormatUint(result.Sequence, 10)] = true
	}
	kept := j.Reports[:0]
	for _, report := range j.Reports {
		if !answered[report.Cell+"|"+report.Generation+"|"+strconv.FormatUint(report.Sequence, 10)] {
			kept = append(kept, report)
		}
	}
	j.Reports = kept
}

func (c *client) usageJournalPath() string { return filepath.Join(c.dir, "usage-journal.json") }

func (c *client) loadUsageJournal() *usageJournal {
	journal := &usageJournal{Cells: map[string]usageCellState{}}
	if raw, err := os.ReadFile(c.usageJournalPath()); err == nil {
		if json.Unmarshal(raw, journal) != nil || journal.Cells == nil {
			// A journal that cannot be read is not guessed at: the next pull records what is missing as lost.
			logger.Warn("usage journal unreadable; starting a new one", "event", "usage_journal_unreadable", "edge_id", c.id.EdgeID)
			journal = &usageJournal{Cells: map[string]usageCellState{}}
		}
	}
	return journal
}

func (c *client) pullUsage(endpoint string, journal *usageJournal) {
	base := strings.TrimSuffix(endpoint, "/passive-failures")
	if base == endpoint {
		return
	}
	// The cell keeps only its newest few buckets, so the listing is small and the journal decides what is new.
	req, err := http.NewRequest("GET", base+"/usage?after=0", nil)
	if err != nil {
		return
	}
	req.Header.Set("X-Edge-Status-Token", c.statusToken)
	response, err := c.http.Do(req)
	if err != nil {
		return
	}
	defer response.Body.Close()
	var decoded struct {
		Data usageListing `json:"data"`
	}
	if response.StatusCode != http.StatusOK || json.NewDecoder(io.LimitReader(response.Body, 32<<20)).Decode(&decoded) != nil {
		return
	}
	journal.ingest(decoded.Data)
}

// syncUsage pulls closed buckets from every cell and sends what the control plane has not acknowledged. It runs at most once a minute
// and never fails a heartbeat: a problem is logged, and the journal keeps what could not be sent.
func (c *client) syncUsage() {
	if time.Since(c.usageSyncedAt) < usagePullInterval {
		return
	}
	c.usageSyncedAt = time.Now()
	journal := c.loadUsageJournal()
	for _, endpoint := range c.statusURLs {
		c.pullUsage(endpoint, journal)
	}
	journal.bound()
	if err := atomicJSON(c.usageJournalPath(), journal); err != nil {
		logger.Warn("usage journal not saved", "event", "usage_journal_unsaved", "edge_id", c.id.EdgeID, "error", err.Error())
		return
	}
	for sent := 0; sent < usageBatchesPerSync && len(journal.Reports) > 0; sent++ {
		var response struct {
			Data struct {
				Results []usageResult `json:"results"`
			} `json:"data"`
		}
		if err := c.request("POST", "/edge/v1/usage/reports", map[string]any{"reports": journal.batch()}, &response, true); err != nil {
			var status *httpStatusError
			if !errors.As(err, &status) || !status.permanent() {
				logger.Warn("usage reports not delivered", "event", "usage_reports_unavailable", "edge_id", c.id.EdgeID, "pending", len(journal.Reports))
			}
			return
		}
		journal.acknowledge(response.Data.Results)
		if err := atomicJSON(c.usageJournalPath(), journal); err != nil {
			return
		}
	}
}
