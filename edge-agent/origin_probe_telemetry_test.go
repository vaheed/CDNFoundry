package main

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func observationTask() edgeTask {
	task := edgeTask{ID: "916b8d03-565f-4ec4-a923-d09f9ac05035", Type: "origin_test"}
	task.Payload.DomainID, task.Payload.RecordID = 41, 82
	task.Payload.OriginRole, task.Payload.ProbeSignal = "primary", "active"
	task.Payload.ProbeGroup, task.Payload.AddressFamily = "continent:EU|egress:4", 4
	task.Payload.OriginChecksum = strings.Repeat("a", 64)
	task.Payload.ProbeExpiresAt = time.Now().Add(time.Minute).Unix()
	task.Payload.Origin.Host = "private-origin.invalid"
	return task
}

func observationClient(url string) *client {
	return &client{http: http.DefaultClient, telemetryURL: url, statusToken: "generated-node-test-token", id: identity{EdgeID: "f9c0f61c-2d84-4b1f-abf2-e53154abde20"}}
}

func TestOriginProbeObservationsKeepOnlyBoundedNonsecretFields(t *testing.T) {
	c := observationClient("http://collector.invalid")
	c.queueOriginProbeObservation(observationTask(), map[string]any{"status": "healthy", "latency_ms": float64(12), "http_status": float64(200),
		"resolved_address": "192.0.2.1", "body": "private-body", "headers": "private-headers", "token": "private-token"})
	if len(c.probeObservations.pending) != 1 {
		t.Fatal("a completed check must produce one observation")
	}
	encoded, err := json.Marshal(c.probeObservations.pending)
	if err != nil {
		t.Fatal(err)
	}
	for _, secret := range []string{"private-", "192.0.2.1", "resolved_address", "headers", "token", "body"} {
		if strings.Contains(string(encoded), secret) {
			t.Fatalf("observation leaked %s", secret)
		}
	}
	if c.probeObservations.pending[0]["latency_ms"] != int64(12) || c.probeObservations.pending[0]["http_status"] != int64(200) {
		t.Fatal("valid JSON-decoded measurements were lost")
	}
	for _, reason := range []string{"task_replayed", "task_expired", "worker_busy", "worker_unavailable", "https://private.invalid"} {
		c.queueOriginProbeObservation(observationTask(), map[string]any{"status": "unhealthy", "failure_reason": reason})
	}
	oldTask := observationTask()
	oldTask.Payload.OriginChecksum = ""
	c.queueOriginProbeObservation(oldTask, map[string]any{"status": "healthy"})
	if len(c.probeObservations.pending) != 1 {
		t.Fatal("unexecuted tasks or leases without signed metadata must not replace a completed observation")
	}
	zero := observationClient("http://collector.invalid")
	zero.queueOriginProbeObservation(observationTask(), map[string]any{"status": "healthy", "latency_ms": int64(0), "http_status": 0})
	if zero.probeObservations.pending[0]["latency_ms"] != int64(0) {
		t.Fatal("an actual zero latency was treated as missing")
	}
	if _, exists := zero.probeObservations.pending[0]["http_status"]; exists {
		t.Fatal("an absent HTTP response was recorded as status zero")
	}
}

func TestOriginProbeTelemetryIsNonblockingBoundedAndSingleFlight(t *testing.T) {
	entered, release := make(chan struct{}, 2), make(chan struct{})
	var requests atomic.Int32
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests.Add(1)
		user, password, ok := r.BasicAuth()
		if !ok || user != "cdnf" || password != "generated-node-test-token" {
			t.Error("node authentication was not supplied")
		}
		var events []map[string]any
		if err := json.NewDecoder(r.Body).Decode(&events); err != nil || len(events) != originProbeBatchLimit {
			t.Errorf("unexpected telemetry batch: %v, %d", err, len(events))
		}
		entered <- struct{}{}
		<-release
		w.WriteHeader(http.StatusAccepted)
	}))
	defer server.Close()
	defer close(release)
	c := observationClient(server.URL)
	for range originProbeBatchLimit + 7 {
		c.queueOriginProbeObservation(observationTask(), map[string]any{"status": "healthy"})
	}
	if len(c.probeObservations.pending) != originProbeBatchLimit || c.probeObservations.dropped != 7 {
		t.Fatal("pending observations exceeded their fixed bound or loss was not counted")
	}
	started := time.Now()
	c.flushOriginProbeObservations()
	if time.Since(started) > 250*time.Millisecond {
		t.Fatal("task processing waited for telemetry")
	}
	select {
	case <-entered:
	case <-time.After(2 * time.Second):
		t.Fatal("sender did not start")
	}
	for range originProbeBatchLimit + 1 {
		c.queueOriginProbeObservation(observationTask(), map[string]any{"status": "healthy"})
	}
	c.flushOriginProbeObservations()
	c.probeObservations.mu.Lock()
	pending, sending := len(c.probeObservations.pending), c.probeObservations.sending
	c.probeObservations.mu.Unlock()
	if requests.Load() != 1 || pending != originProbeBatchLimit || !sending {
		t.Fatal("a blocked collector caused unbounded queued work or parallel senders")
	}
}

func TestOriginProbeTelemetryDoesNotFollowRedirects(t *testing.T) {
	var leaked atomic.Int32
	target := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { leaked.Add(1) }))
	defer target.Close()
	redirect := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, target.URL, http.StatusTemporaryRedirect)
	}))
	defer redirect.Close()
	if observationClient(redirect.URL).sendOriginProbeObservations([]map[string]any{{"probe_id": "synthetic"}}) || leaked.Load() != 0 {
		t.Fatal("the collector redirected authenticated telemetry")
	}
}

func TestOriginProbeTelemetryHasAFiniteCollectorDeadline(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = io.Copy(io.Discard, r.Body)
		select {
		case <-r.Context().Done():
		case <-time.After(5 * time.Second):
		}
	}))
	defer server.Close()
	started := time.Now()
	if observationClient(server.URL).sendOriginProbeObservations([]map[string]any{{"probe_id": "synthetic"}}) || time.Since(started) > 4*time.Second {
		t.Fatal("a stuck collector was successful or exceeded its deadline")
	}
}
