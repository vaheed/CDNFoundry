package main

import (
	"errors"
	"io"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
)

func TestWorkerCapabilityUsesEachNetworkFamilyIndependently(t *testing.T) {
	for _, allowed := range []string{"", "udp4", "udp6", "both"} {
		t.Run(allowed, func(t *testing.T) {
			calls := 0
			status := originProbeEgress(func(network, address string) (net.Conn, error) {
				calls++
				if address != "192.0.2.1:9" && address != "[2001:db8::1]:9" {
					t.Fatalf("unexpected route destination %q", address)
				}
				if network != allowed && allowed != "both" {
					return nil, errors.New("network unreachable")
				}
				a, b := net.Pipe()
				_ = b.Close()
				return a, nil
			})
			if calls != 2 || !status.Ready || status.IPv4 != (allowed == "udp4" || allowed == "both") || status.IPv6 != (allowed == "udp6" || allowed == "both") {
				t.Fatalf("wrong capabilities: %+v, calls %d", status, calls)
			}
		})
	}
}

func TestAgentReportsOnlyWorkerNamespaceCapabilities(t *testing.T) {
	worker := newProbeWorker()
	worker.capabilities = func() originProbeWorkerStatus { return originProbeWorkerStatus{Ready: true, IPv6: true} }
	socket := serveWorker(t, worker)
	if status := readProbeWorkerStatus(socket); !status.Ready || status.IPv4 || !status.IPv6 {
		t.Fatalf("agent must preserve IPv6-only worker capabilities: %+v", status)
	}
	for _, socket := range []string{"", filepath.Join(t.TempDir(), "absent.sock")} {
		if status := readProbeWorkerStatus(socket); status != (originProbeWorkerStatus{}) {
			t.Fatalf("missing worker must not claim host capabilities: %+v", status)
		}
	}
}

func TestOriginProbeWorkerCapabilitiesInItsNamespace(t *testing.T) {
	socket := serveWorker(t, newProbeWorker())
	status := readProbeWorkerStatus(socket)
	if !status.Ready {
		t.Fatal("the running worker must answer through its private socket")
	}
	if os.Getenv("CDNF_QUALIFY_IPV6") == "1" && (!status.IPv4 || !status.IPv6) {
		t.Fatalf("the required dual-stack worker namespace must report both routes: %+v", status)
	}
	if os.Getenv("CDNF_QUALIFY_NO_EGRESS") == "1" && (status.IPv4 || status.IPv6) {
		t.Fatalf("a namespace without egress must not inherit host or agent routes: %+v", status)
	}
}

func TestOriginProbeWorkerRefusesFamilyLostBeforeExecution(t *testing.T) {
	worker := newProbeWorker()
	worker.capabilities = func() originProbeWorkerStatus { return originProbeWorkerStatus{Ready: true, IPv4: true} }
	requests := &atomic.Int32{}
	worker.run = func(edgeTask) map[string]any { requests.Add(1); return map[string]any{"status": "healthy"} }
	socket := serveWorker(t, worker)
	task := edgeTask{Type: "origin_test"}
	task.Payload.AddressFamily = 6
	if result := forwardToProbeWorker(socket, task); result["failure_reason"] != "worker_unavailable" || requests.Load() != 0 {
		t.Fatalf("a lost family must be a worker fault, without probing or falling back: %+v, requests %d", result, requests.Load())
	}
	task.Payload.AddressFamily = 4
	if result := forwardToProbeWorker(socket, task); result["status"] != "healthy" || requests.Load() != 1 {
		t.Fatalf("the worker's available family must remain usable: %+v", result)
	}
}

func TestWorkerCapabilityRejectsMalformedIncompleteOversizedAndOldReplies(t *testing.T) {
	for name, body := range map[string]string{"invalid": "no", "incomplete": `{"ready":true,"ipv4":true}`, "oversized": strings.Repeat(" ", 513), "not ready": `{"ready":false,"ipv4":true,"ipv6":true}`} {
		t.Run(name, func(t *testing.T) {
			socket := filepath.Join(t.TempDir(), "worker.sock")
			listener, err := net.Listen("unix", socket)
			if err != nil {
				t.Fatal(err)
			}
			server := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { _, _ = io.WriteString(w, body) })}
			go func() { _ = server.Serve(listener) }()
			t.Cleanup(func() { _ = server.Close(); _ = os.Remove(socket) })
			if got := readProbeWorkerStatus(socket); got != (originProbeWorkerStatus{}) {
				t.Fatalf("invalid reply must fail closed: %+v", got)
			}
		})
	}
}
