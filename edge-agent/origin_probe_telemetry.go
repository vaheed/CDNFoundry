package main

import (
	"bytes"
	"context"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"regexp"
	"strings"
	"sync"
	"time"
)

const originProbeBatchLimit = 32

var probeUUID = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

type originProbeReporter struct {
	mu      sync.Mutex
	pending []map[string]any
	sending bool
	dropped uint64
}

// The caller supplies the canonical task returned by signed-lease verification.
func (c *client) queueOriginProbeObservation(task edgeTask, result map[string]any) {
	if c.telemetryURL == "" || task.Payload.DomainID <= 0 || task.Payload.RecordID <= 0 ||
		!probeUUID.MatchString(task.ID) || !probeUUID.MatchString(c.id.EdgeID) ||
		(task.Payload.OriginRole != "primary" && task.Payload.OriginRole != "backup") ||
		(task.Payload.ProbeSignal != "active" && task.Payload.ProbeSignal != "manual") ||
		(task.Payload.AddressFamily != 4 && task.Payload.AddressFamily != 6) ||
		task.Payload.ProbeExpiresAt <= 0 || len(task.Payload.ProbeGroup) == 0 || len(task.Payload.ProbeGroup) > 128 ||
		strings.IndexFunc(task.Payload.ProbeGroup, func(r rune) bool { return r < 32 || r == 127 }) >= 0 {
		return
	}
	checksum, err := hex.DecodeString(task.Payload.OriginChecksum)
	if err != nil || len(checksum) != 32 {
		return
	}
	status, _ := result["status"].(string)
	reason, _ := result["failure_reason"].(string)
	if status != "healthy" && status != "unhealthy" {
		return
	}
	if (status == "healthy" && reason != "") || (status == "unhealthy" && reason == "") {
		return
	}
	switch reason {
	case "", "blocked_destination", "dns_resolution_failed", "http_status_unhealthy", "connect_timeout", "tls_handshake_failed", "connect_failed":
	default:
		return
	}
	event := map[string]any{
		"event_type": "origin_probe", "observed_at": time.Now().UTC().Format(time.RFC3339Nano),
		"probe_id": task.ID, "edge_id": c.id.EdgeID, "domain_id": task.Payload.DomainID, "record_id": task.Payload.RecordID,
		"origin_role": task.Payload.OriginRole, "signal": task.Payload.ProbeSignal, "probe_group": task.Payload.ProbeGroup,
		"origin_checksum": strings.ToLower(task.Payload.OriginChecksum), "address_family": task.Payload.AddressFamily,
		"probe_expires_at": time.Unix(task.Payload.ProbeExpiresAt, 0).UTC().Format(time.RFC3339),
		"status":           status, "failure_reason": reason,
	}
	for field, limits := range map[string][2]int64{"latency_ms": {0, 60000}, "http_status": {100, 599}} {
		var value int64
		var valid bool
		switch number := result[field].(type) {
		case int64:
			value, valid = number, true
		case int:
			value, valid = int64(number), true
		case float64:
			if number >= float64(limits[0]) && number <= float64(limits[1]) {
				value, valid = int64(number), number == float64(int64(number))
			}
		}
		if valid && value >= limits[0] && value <= limits[1] {
			event[field] = value
		}
	}
	c.probeObservations.mu.Lock()
	defer c.probeObservations.mu.Unlock()
	if len(c.probeObservations.pending) >= originProbeBatchLimit {
		c.probeObservations.dropped++
		return
	}
	c.probeObservations.pending = append(c.probeObservations.pending, event)
}

func (c *client) flushOriginProbeObservations() {
	c.probeObservations.mu.Lock()
	if c.probeObservations.sending || len(c.probeObservations.pending) == 0 {
		c.probeObservations.mu.Unlock()
		return
	}
	events := c.probeObservations.pending
	dropped := c.probeObservations.dropped
	c.probeObservations.pending, c.probeObservations.dropped = nil, 0
	c.probeObservations.sending = true
	c.probeObservations.mu.Unlock()
	if dropped > 0 {
		logger.Warn("origin probe telemetry queue overflow", "event", "origin_probe_telemetry_dropped", "count", dropped)
	}
	go func() {
		defer func() {
			c.probeObservations.mu.Lock()
			c.probeObservations.sending = false
			c.probeObservations.mu.Unlock()
		}()
		if !c.sendOriginProbeObservations(events) {
			logger.Warn("origin probe telemetry batch dropped", "event", "origin_probe_telemetry_dropped", "count", len(events))
		}
	}()
}

func (c *client) sendOriginProbeObservations(events []map[string]any) bool {
	body, err := json.Marshal(events)
	if err != nil || c.http == nil {
		return false
	}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, c.telemetryURL, bytes.NewReader(body))
	if err != nil {
		return false
	}
	request.Header.Set("Content-Type", "application/json")
	request.SetBasicAuth("cdnf", c.statusToken)
	transport := &http.Client{Transport: c.http.Transport, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	response, err := transport.Do(request)
	if err != nil {
		return false
	}
	defer response.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 4096))
	return response.StatusCode >= 200 && response.StatusCode < 300
}
