package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const usageBase = int64(1784534400)

func bucket(sequence uint64, domains string) usageReport {
	report := usageReport{Sequence: sequence, BucketStart: usageBase + int64(sequence-1)*usageBucketSeconds}
	if domains != "" {
		report.Domains = json.RawMessage(domains)
	}
	return report
}

func listing(generation string, highest uint64, buckets ...usageReport) usageListing {
	return usageListing{Cell: "cell-01", Generation: generation, Base: usageBase, Highest: highest, Buckets: buckets}
}

func sequences(reports []usageReport) []uint64 {
	out := []uint64{}
	for _, report := range reports {
		out = append(out, report.Sequence)
	}
	return out
}

func TestUsageJournalTakesEachBucketOnceAndNewGenerationsStartOver(t *testing.T) {
	journal := &usageJournal{}
	journal.ingest(listing("generation-a", 2, bucket(1, `{"7":{"r":1}}`), bucket(2, "")))
	journal.ingest(listing("generation-a", 3, bucket(2, ""), bucket(3, "")))
	if got := sequences(journal.Reports); len(got) != 3 || got[0] != 1 || got[2] != 3 {
		t.Fatalf("each bucket must be journaled once: %v", got)
	}
	journal.ingest(listing("generation-b", 1, bucket(1, "")))
	last := journal.Reports[len(journal.Reports)-1]
	if last.Generation != "generation-b" || last.Sequence != 1 || journal.Cells["cell-01"].Generation != "generation-b" {
		t.Fatalf("a new generation must start a new sequence space: %#v", last)
	}
}

func TestSequencesTheAgentNeverSawAreSentAsExplicitLostMarkers(t *testing.T) {
	journal := &usageJournal{}
	// The agent met this generation late: buckets 1 to 3 are gone from the cell's ring, bucket 4 and 5 are present, and 6 and 7 closed
	// after the listing was written.
	journal.ingest(listing("generation-a", 7, bucket(4, `{"7":{"r":9}}`), bucket(5, "")))
	var lost []uint64
	for _, report := range journal.Reports {
		if report.Lost {
			lost = append(lost, report.Sequence)
			if report.Domains != nil || report.BucketStart != usageBase+int64(report.Sequence-1)*usageBucketSeconds {
				t.Fatalf("a lost marker carries no counts and the time of its bucket: %#v", report)
			}
		}
	}
	if len(lost) != 5 || lost[0] != 1 || lost[1] != 2 || lost[2] != 3 || lost[3] != 6 || lost[4] != 7 {
		t.Fatalf("every sequence not seen must be marked lost: %v", lost)
	}
}

func TestAReportMovingTheWrongWayInTimeIsNotJournaled(t *testing.T) {
	journal := &usageJournal{}
	wrong := bucket(2, "")
	wrong.BucketStart += 300
	journal.ingest(listing("generation-a", 2, bucket(1, ""), wrong))
	if got := sequences(journal.Reports); len(got) < 1 || got[0] != 1 {
		t.Fatalf("the consistent bucket must be kept: %v", got)
	}
	for _, report := range journal.Reports {
		if report.Sequence == 2 && !report.Lost {
			t.Fatalf("an inconsistent bucket must not be sent as a count: %#v", report)
		}
	}
}

func TestAcknowledgementRemovesEveryAnsweredReportWhateverTheAnswer(t *testing.T) {
	journal := &usageJournal{}
	journal.ingest(listing("generation-a", 3, bucket(1, ""), bucket(2, ""), bucket(3, "")))
	journal.acknowledge([]usageResult{
		{Cell: "cell-01", Generation: "generation-a", Sequence: 1, Result: "accepted"},
		{Cell: "cell-01", Generation: "generation-a", Sequence: 2, Result: "rejected"},
	})
	if got := sequences(journal.Reports); len(got) != 1 || got[0] != 3 {
		t.Fatalf("only the unanswered report may stay: %v", got)
	}
}

func TestTheJournalIsBoundedAndTurnsTheOldestCountsIntoLostMarkers(t *testing.T) {
	journal := &usageJournal{}
	padding := `{"1":{"r":1},"2":{"r":1},"3":{"r":1}}`
	buckets := []usageReport{}
	for sequence := uint64(1); sequence <= usageJournalReports+50; sequence++ {
		buckets = append(buckets, bucket(sequence, padding))
	}
	journal.ingest(listing("generation-a", usageJournalReports+50, buckets...))
	journal.bound()
	if len(journal.Reports) != usageJournalReports {
		t.Fatalf("the journal must hold at most %d reports, has %d", usageJournalReports, len(journal.Reports))
	}
	if journal.Reports[len(journal.Reports)-1].Lost {
		t.Fatal("the newest report must keep its counts")
	}
	big := &usageJournal{}
	huge := json.RawMessage(`{"1":{"r":` + strings.Repeat("9", 1<<20) + `}}`)
	for sequence := uint64(1); sequence <= 20; sequence++ {
		report := bucket(sequence, "")
		report.Domains = huge
		report.Cell, report.Generation = "cell-01", "generation-a"
		big.Reports = append(big.Reports, report)
	}
	big.bound()
	sum, counted := 0, 0
	for _, report := range big.Reports {
		sum += report.size()
		if !report.Lost {
			counted++
		}
	}
	if sum > usageJournalBytes || counted == 0 || big.Reports[0].Domains != nil {
		t.Fatalf("the byte bound must free the oldest counts first: %d bytes, %d counted", sum, counted)
	}
}

func TestSyncPullsFromTheCellAndKeepsTheJournalWhenTheControlPlaneIsDown(t *testing.T) {
	cell := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("X-Edge-Status-Token") != "status-secret" || r.URL.Path != "/usage" {
			http.NotFound(w, r)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string]any{"data": listing("generation-a", 2, bucket(1, `{"7":{"r":4}}`), bucket(2, ""))})
	}))
	defer cell.Close()
	dir := t.TempDir()
	c := &client{http: cell.Client(), statusToken: "status-secret", statusURLs: []string{cell.URL + "/passive-failures"}, dir: dir}
	journal := c.loadUsageJournal()
	c.pullUsage(c.statusURLs[0], journal)
	if err := atomicJSON(c.usageJournalPath(), journal); err != nil {
		t.Fatal(err)
	}
	restarted := &client{dir: dir}
	reloaded := restarted.loadUsageJournal()
	if got := sequences(reloaded.Reports); len(got) != 2 || reloaded.Cells["cell-01"].Seen != 2 {
		t.Fatalf("the journal must survive an agent restart: %v %#v", got, reloaded.Cells)
	}
	// A second pull of the same ring adds nothing.
	restarted.http, restarted.statusToken, restarted.statusURLs = cell.Client(), "status-secret", c.statusURLs
	restarted.pullUsage(c.statusURLs[0], reloaded)
	if len(reloaded.Reports) != 2 {
		t.Fatalf("a repeated pull must not duplicate reports: %d", len(reloaded.Reports))
	}
	// Without the control plane the sync keeps everything.
	restarted.base = "https://127.0.0.1:1"
	restarted.syncUsage()
	if kept := restarted.loadUsageJournal(); len(kept.Reports) != 2 {
		t.Fatalf("an undelivered journal must be kept: %d", len(kept.Reports))
	}
	if _, err := os.Stat(filepath.Join(dir, "usage-journal.json")); err != nil {
		t.Fatal(err)
	}
}

func TestAnUnreadableJournalStartsOverInsteadOfGuessing(t *testing.T) {
	dir := t.TempDir()
	if err := os.WriteFile(filepath.Join(dir, "usage-journal.json"), []byte("{not json"), 0600); err != nil {
		t.Fatal(err)
	}
	journal := (&client{dir: dir}).loadUsageJournal()
	if len(journal.Reports) != 0 || journal.Cells == nil {
		t.Fatalf("an unreadable journal must be replaced by an empty one: %#v", journal)
	}
}
