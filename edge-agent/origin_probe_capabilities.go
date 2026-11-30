package main

import (
	"encoding/json"
	"io"
	"net"
	"net/http"
	"time"
)

type originProbeWorkerStatus struct {
	Ready bool `json:"ready"`
	IPv4  bool `json:"ipv4"`
	IPv6  bool `json:"ipv6"`
}

// A UDP connect asks the worker's own network namespace for a route without
// sending a packet. It establishes family availability, not origin health or
// proof that an upstream firewall permits traffic. No DNS or remote service is used.
func originProbeEgress(dial func(string, string) (net.Conn, error)) originProbeWorkerStatus {
	status := originProbeWorkerStatus{Ready: true}
	for _, route := range []struct {
		network string
		address string
		usable  *bool
	}{{"udp4", "192.0.2.1:9", &status.IPv4}, {"udp6", "[2001:db8::1]:9", &status.IPv6}} {
		connection, err := dial(route.network, route.address)
		if err == nil {
			*route.usable = true
			_ = connection.Close()
		}
	}
	return status
}

func workerEgressStatus() originProbeWorkerStatus {
	dialer := &net.Dialer{Timeout: 250 * time.Millisecond}
	return originProbeEgress(dialer.Dial)
}

// A missing, old, or malformed worker reports no usable families. The agent's
// own routes cannot stand in for the worker's separate network namespace.
func readProbeWorkerStatus(socket string) originProbeWorkerStatus {
	unknown := originProbeWorkerStatus{}
	if socket == "" {
		return unknown
	}
	response, err := unixClient(socket, time.Second).Get("http://worker/capabilities")
	if err != nil {
		return unknown
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return unknown
	}
	body, err := io.ReadAll(io.LimitReader(response.Body, 513))
	if err != nil || len(body) > 512 {
		return unknown
	}
	var status struct {
		Ready *bool `json:"ready"`
		IPv4  *bool `json:"ipv4"`
		IPv6  *bool `json:"ipv6"`
	}
	if err := json.Unmarshal(body, &status); err != nil || status.Ready == nil || status.IPv4 == nil || status.IPv6 == nil || !*status.Ready {
		return unknown
	}
	return originProbeWorkerStatus{Ready: true, IPv4: *status.IPv4, IPv6: *status.IPv6}
}
