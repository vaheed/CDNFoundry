package main

import (
	"encoding/json"
	"testing"
	"time"
)

func TestOriginProbeExpiresAtItsDeadline(t *testing.T) {
	task := edgeTask{ID: "expires-at-deadline", Type: "origin_test"}
	task.Payload.ProbeExpiresAt = time.Now().Unix()
	if result := runOriginTest(task); result["failure_reason"] != "task_expired" {
		t.Fatalf("the deadline is exclusive: %v", result)
	}
}

func TestOriginProbeLeaseBindsTaskEdgeDeadlineAndInputs(t *testing.T) {
	private, public := newKey(t)
	c := &client{id: identity{EdgeID: "edge-one", PublicKey: public}}
	expires := time.Now().Add(time.Minute).Unix()
	payload, err := json.Marshal(map[string]any{"id": "task-one", "edge_id": "edge-one", "type": "origin_test", "payload": map[string]any{
		"probe_expires_at": expires, "origin": map[string]any{"host": "origin.example", "port": 443}, "addresses": []string{"8.8.8.8"}, "address_family": 6,
		"domain_id": 12, "record_id": 34, "origin_role": "primary", "probe_signal": "active", "probe_group": "continent:EU|egress:6", "origin_checksum": "signed-checksum",
	}})
	if err != nil {
		t.Fatal(err)
	}
	delivery := deliver(private, string(payload), "origin-probe:edge-one:task-one", 0)
	task := edgeTask{ID: "task-one", Type: "origin_test", ProbeLease: &originProbeLease{
		EncodedPayload: delivery.encoded, Checksum: delivery.checksum, Signature: delivery.signature,
		ExpiresAt: delivery.expiresAt, DeliverySignature: delivery.delivery,
	}}
	// A shorter signed scheduling deadline than the lease must be refused.
	if _, err := c.verifyOriginProbeLease(task); err == nil {
		t.Fatal("lease outlives its task deadline")
	}
	// A scheduling interval may exceed the shorter delivery lease.
	var data map[string]any
	_ = json.Unmarshal(payload, &data)
	data["payload"].(map[string]any)["probe_expires_at"] = time.Now().Add(10 * time.Minute).Unix()
	payload, _ = json.Marshal(data)
	delivery = deliver(private, string(payload), "origin-probe:edge-one:task-one", 0)
	task.ProbeLease = &originProbeLease{delivery.encoded, delivery.checksum, delivery.signature, delivery.expiresAt, delivery.delivery}
	task.Payload.Origin.Host = "tampered.example"
	task.Payload.AddressFamily = 4
	task.Payload.DomainID, task.Payload.RecordID = 999, 999
	task.Payload.ProbeSignal, task.Payload.OriginChecksum = "manual", "tampered"
	verified, err := c.verifyOriginProbeLease(task)
	if err != nil || verified.Payload.Origin.Host != "origin.example" || verified.Payload.ProbeExpiresAt != delivery.expiresAt || verified.Payload.AddressFamily != 6 {
		t.Fatalf("only signed inputs may reach the probe: %v %v", verified, err)
	}
	if verified.Payload.DomainID != 12 || verified.Payload.RecordID != 34 || verified.Payload.ProbeSignal != "active" || verified.Payload.OriginChecksum != "signed-checksum" || verified.Payload.ProbeGroup != "continent:EU|egress:6" {
		t.Fatal("telemetry attribution came from unsigned outer metadata")
	}
	for _, change := range []string{"task", "edge", "expiry", "payload", "signature", "missing"} {
		t.Run(change, func(t *testing.T) {
			altered := task
			receiver := &client{id: c.id}
			lease := *task.ProbeLease
			altered.ProbeLease = &lease
			switch change {
			case "task":
				altered.ID = "another-task"
			case "edge":
				receiver.id.EdgeID = "another-edge"
			case "expiry":
				lease.ExpiresAt = time.Now().Add(-time.Second).Unix()
			case "payload":
				lease.EncodedPayload = "e30="
			case "signature":
				lease.Signature = "invalid"
			case "missing":
				altered.ProbeLease = nil
			}
			if _, err := receiver.verifyOriginProbeLease(altered); err == nil {
				t.Fatal("changed or absent lease must be refused")
			}
		})
	}
}

func TestOriginProbeLeaseReachesRealOriginThroughWorkerSocket(t *testing.T) {
	task, requests := originProbeServer(t, false)
	originProbeDNS(t, []string{task.Payload.Addresses[0]})
	task.ID, task.Type = "signed-worker-probe", "origin_test"
	task.Payload.ProbeExpiresAt = time.Now().Add(10 * time.Minute).Unix()
	private, public := newKey(t)
	c := &client{id: identity{EdgeID: "edge-one", PublicKey: public}}
	payload, err := json.Marshal(map[string]any{"id": task.ID, "edge_id": c.id.EdgeID, "type": task.Type, "payload": task.Payload})
	if err != nil {
		t.Fatal(err)
	}
	delivery := deliver(private, string(payload), "origin-probe:edge-one:"+task.ID, 0)
	task.ProbeLease = &originProbeLease{delivery.encoded, delivery.checksum, delivery.signature, delivery.expiresAt, delivery.delivery}
	verified, err := c.verifyOriginProbeLease(task)
	if err != nil {
		t.Fatal(err)
	}
	socket := serveWorker(t, newProbeWorker())
	result := forwardToProbeWorker(socket, verified)
	if result["status"] != "healthy" || requests.Load() != 1 {
		t.Fatalf("signed task must reach the actual HTTP origin once: %v requests=%d", result, requests.Load())
	}
	result = forwardToProbeWorker(socket, verified)
	if result["failure_reason"] != "task_replayed" || requests.Load() != 1 {
		t.Fatalf("replayed socket delivery must not reach the origin: %v requests=%d", result, requests.Load())
	}
}
