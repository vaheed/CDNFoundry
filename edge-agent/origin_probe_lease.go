package main

import (
	"encoding/json"
	"errors"
)

// The signed payload binds every probe input to its assigned edge and task.
// Verification precedes both direct probing and delivery over the worker socket.
type originProbeLease struct {
	EncodedPayload    string `json:"encoded_payload"`
	Checksum          string `json:"checksum"`
	Signature         string `json:"signature"`
	ExpiresAt         int64  `json:"expires_at"`
	DeliverySignature string `json:"delivery_signature"`
}

func (c *client) verifyOriginProbeLease(task edgeTask) (edgeTask, error) {
	lease := task.ProbeLease
	if lease == nil || len(lease.EncodedPayload) > probeWorkerTaskBytes {
		return edgeTask{}, errors.New("missing or oversized probe lease")
	}
	payload, err := c.verifySigned(lease.EncodedPayload, lease.Checksum, lease.Signature,
		"origin-probe:"+c.id.EdgeID+":"+task.ID, 0, lease.ExpiresAt, lease.DeliverySignature)
	if err != nil {
		return edgeTask{}, err
	}
	var signed struct {
		EdgeID string `json:"edge_id"`
		edgeTask
	}
	if json.Unmarshal(payload, &signed) != nil || signed.EdgeID != c.id.EdgeID || signed.ID != task.ID || signed.Type != "origin_test" || signed.Payload.ProbeExpiresAt < lease.ExpiresAt {
		return edgeTask{}, errors.New("probe lease assignment or deadline mismatch")
	}
	// The worker uses the lease deadline, which can be shorter than the scheduling interval.
	signed.Payload.ProbeExpiresAt = lease.ExpiresAt
	signed.ProbeLease = lease
	return signed.edgeTask, nil
}
