package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"math/big"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"testing"
	"time"
)

// probeDomainTemplate is a domain artifact with the fields and sizes of a real one: a certificate and chain, the WAF,
// cache and security blocks, and one proxied hostname. Only names and ids change between domains.
const probeDomainTemplate = `{"schema_version":1,"domain_id":%[1]d,"domain":"d%[1]d.probe.test","revision":1,"pools":["shared-default"],"cells":["cell-%02[2]d"],
"settings":{"enabled":true,"diagnostics":"inherit","maintenance":null,"retry_count":0,"http_versions":["1.1","2"],"public_headers":{"pop":"","prefix":"X-CDN","enabled":true,"diagnostics":false},"redirect_https":false,"diagnostic_headers":false,"diagnostic_response_headers":false},
"tls":{"mode":"managed","certificate":%[3]s,"certificates":[%[3]s]},
"waf":{"name":"off","tuning":{"disabled_rules":[],"log_only_rules":[],"paranoia_level":null,"inbound_threshold":null,"scoped_exclusions":[],"disabled_categories":[]},"ruleset":"owasp-crs/4","blocking":false,"off_rules":[],"exclusions":[],"log_only_rules":[],"off_categories":[],"paranoia_level":0,"body_limit_bytes":0,"inbound_threshold":0,"scoped_exclusions":[],"outbound_threshold":0},
"cache":{"mode":"normal","epoch":1,"enabled":true,"profile":{"disk_bytes":1073741824,"temporary_bytes":134217728,"inactive_seconds":3600,"minimum_free_bytes":67108864,"maximum_object_bytes":104857600,"admissions_per_second":50},"profile_name":"standard","query_policy":"include_all","edge_ttl_seconds":3600,"query_parameters":[],"admission_requests":2,"status_ttl_seconds":{"200":3600,"203":3600,"204":300,"206":0,"301":3600,"302":300,"404":60},"browser_ttl_seconds":300,"ignore_cookie_names":[],"maximum_object_bytes":104857600,"development_mode_until":null,"respect_origin_headers":true,"stale_if_error_seconds":60,"maximum_variants_per_resource":32,"stale_while_revalidate_seconds":30},
"compression":{"gzip":true,"brotli":false,"profile_name":"standard","maximum_bytes":10485760,"minimum_bytes":1024,"maximum_active_requests":32},
"rules":{"caches":[],"headers":[],"rewrites":[],"redirects":[]},
"security":{"rules":[],"state":"normal","limits":%[4]s,"profile":"standard","ip_lists":[],"api_schema":{"operations":[]},"ai_protection":{"endpoints":[],"body_bytes":16384,"prompt_field":""},"cells_serving":2,"jwt_validation":null,"platform_rules":[],"sensitive_data":{"kinds":[],"response_bytes":16384},"allowed_methods":["GET","HEAD","POST","PUT","PATCH","DELETE","OPTIONS"],"client_security":{"enabled":false},"credential_check":{"body_bytes":8192,"login_paths":[]},"configured_limits":%[4]s,"effective_profile":"standard","quarantine_policy":"manual","trusted_proxy_cidrs":[]},
"hostnames":[{"ttl":60,"type":"A","origin":{"sni":null,"host":"origin.probe.test","port":80,"backup":null,"scheme":"http","failover":null,"websocket":false,"verify_tls":false,"host_header":"www.d%[1]d.probe.test","retry_count":0,"health_check":null,"connect_timeout_ms":1000,"response_timeout_ms":5000},"hostname":"www.d%[1]d.probe.test","tls_certificate_id":"c%[1]d"}]}`

const probeLimits = `{"request_burst":200,"keepalive_timeout":30,"origin_retry_limit":2,"client_body_timeout":30,"maximum_header_size":32768,"origin_read_timeout":30,"origin_send_timeout":30,"requests_per_second":100,"client_header_timeout":10,"connections_per_client":64,"connections_per_domain":512,"origin_connect_timeout":3,"origin_max_connections":128,"origin_recovery_timeout":30,"maximum_cache_key_length":4096,"maximum_request_duration":60,"origin_failure_threshold":10,"maximum_request_body_size":8388608,"tls_handshakes_per_second":50,"cache_admissions_per_second":50,"maximum_requests_per_connection":1000}`

func probeCertificatePEM(t *testing.T) (string, string) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	template := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "probe.test"}, DNSNames: []string{"probe.test", "*.probe.test"},
		NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(90 * 24 * time.Hour)}
	der, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	certificate := string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}))
	return certificate, certificate
}

// TestAgentScaleProbe measures, for synthetic domain counts, how long the agent takes to compile the cell runtime,
// serialize it, and read and digest its stored state as each poll does. It runs only when CDNF_AGENT_SCALE_DOMAINS lists
// the counts (for example "1000,10000"); tests/benchmarks/probes.py runs it and records the result. Each count prints
// one JSON line.
func TestAgentScaleProbe(t *testing.T) {
	sizes := os.Getenv("CDNF_AGENT_SCALE_DOMAINS")
	if sizes == "" {
		t.Skip("set CDNF_AGENT_SCALE_DOMAINS to run the agent scale probe")
	}
	certificatePEM, chainPEM := probeCertificatePEM(t)
	key := "-----BEGIN PRIVATE KEY-----\n" + strings.Repeat("A", 220) + "\n-----END PRIVATE KEY-----\n"
	for _, field := range strings.Split(sizes, ",") {
		count, err := strconv.Atoi(strings.TrimSpace(field))
		if err != nil || count < 1 || count > 1000000 {
			t.Fatalf("invalid domain count %q", field)
		}
		s := state{Sequence: 1, Domains: make(map[string]json.RawMessage, count)}
		keys := make(map[string]string, count)
		for index := 0; index < count; index++ {
			id := 100000 + index
			certificate, _ := json.Marshal(map[string]any{"id": fmt.Sprintf("c%d", id), "names": []string{fmt.Sprintf("d%d.probe.test", id), fmt.Sprintf("*.d%d.probe.test", id)},
				"certificate_pem": certificatePEM, "chain_pem": chainPEM, "expires_at": time.Now().Add(90 * 24 * time.Hour).Unix()})
			s.Domains[strconv.Itoa(id)] = json.RawMessage(fmt.Sprintf(probeDomainTemplate, id, id%8+1, certificate, probeLimits))
			keys[fmt.Sprintf("c%d", id)] = key
		}
		runtime.GC()
		var before, after runtime.MemStats
		runtime.ReadMemStats(&before)
		started := time.Now()
		_, cells, err := compileRuntime(s, keys)
		if err != nil {
			t.Fatal(err)
		}
		compile := time.Since(started)
		started = time.Now()
		size := 0
		for _, cell := range cells {
			encoded, _ := json.Marshal(cell)
			size += len(encoded)
		}
		marshal := time.Since(started)
		runtime.ReadMemStats(&after)
		directory := t.TempDir()
		for name, raw := range s.Domains {
			if err := os.WriteFile(filepath.Join(directory, name+".json"), raw, 0o600); err != nil {
				t.Fatal(err)
			}
		}
		started = time.Now()
		entries, _ := os.ReadDir(directory)
		for _, entry := range entries {
			raw, _ := os.ReadFile(filepath.Join(directory, entry.Name()))
			_ = digest(raw)
		}
		load := time.Since(started)
		fmt.Printf("{\"domains\":%d,\"compile_ms\":%d,\"marshal_ms\":%d,\"cell_json_mib\":%.1f,\"alloc_mib\":%.0f,\"load_stored_ms\":%d}\n", count,
			compile.Milliseconds(), marshal.Milliseconds(), float64(size)/1048576, float64(after.TotalAlloc-before.TotalAlloc)/1048576, load.Milliseconds())
	}
}
