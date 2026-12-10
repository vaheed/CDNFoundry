package main

import (
	"fmt"
	"io"
	"net"
	"os"
	"strconv"
	"syscall"
	"testing"
	"time"
)

func processCPU() time.Duration {
	var usage syscall.Rusage
	_ = syscall.Getrusage(syscall.RUSAGE_SELF, &usage)
	return time.Duration(usage.Utime.Nano() + usage.Stime.Nano())
}

// TestRelayThroughputProbe measures the gateway relay's throughput and CPU per gigabyte over loopback, beside a plain
// io.Copy pair (which the kernel can splice) as the floor. CPU is the whole test process, sender and reader included, so
// compare the two lines rather than reading either alone. It runs only when CDNF_RELAY_PROBE_GIB names the volume per
// run; tests/benchmarks/probes.py runs it and records the result. Each relay prints one JSON line.
func TestRelayThroughputProbe(t *testing.T) {
	volume, err := strconv.Atoi(os.Getenv("CDNF_RELAY_PROBE_GIB"))
	if err != nil {
		t.Skip("set CDNF_RELAY_PROBE_GIB to run the relay throughput probe")
	}
	if volume < 1 || volume > 64 {
		t.Fatalf("CDNF_RELAY_PROBE_GIB must be 1 to 64, got %d", volume)
	}
	total := volume << 30
	measure := func(name string, forward func(client, upstream net.Conn)) {
		backend, err := net.Listen("tcp", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		front, err := net.Listen("tcp", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		defer backend.Close()
		defer front.Close()
		go func() {
			connection, err := backend.Accept()
			if err != nil {
				return
			}
			buffer := make([]byte, 256<<10)
			for sent := 0; sent < total; {
				written, err := connection.Write(buffer)
				if err != nil {
					break
				}
				sent += written
			}
			connection.Close()
		}()
		go func() {
			client, err := front.Accept()
			if err != nil {
				return
			}
			upstream, err := net.Dial("tcp", backend.Addr().String())
			if err != nil {
				client.Close()
				return
			}
			forward(client, upstream)
		}()
		reader, err := net.Dial("tcp", front.Addr().String())
		if err != nil {
			t.Fatal(err)
		}
		started, cpu := time.Now(), processCPU()
		received, _ := io.Copy(io.Discard, reader)
		wall, used := time.Since(started), processCPU()-cpu
		reader.Close()
		if received < int64(total) {
			t.Fatalf("%s relayed %d of %d bytes", name, received, total)
		}
		fmt.Printf("{\"relay\":%q,\"gib\":%d,\"gbit_per_second\":%.2f,\"cpu_seconds_per_gb\":%.3f}\n", name, volume,
			float64(received)*8/wall.Seconds()/1e9, used.Seconds()/(float64(received)/1e9))
	}
	measure("gateway", func(client, upstream net.Conn) { relay(client, upstream, 2*time.Minute, 30*time.Second) })
	measure("io_copy", func(client, upstream net.Conn) {
		done := make(chan struct{})
		go func() { io.Copy(upstream, client); close(done) }()
		io.Copy(client, upstream)
		client.Close()
		upstream.Close()
		<-done
	})
}
