package main

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"log/slog"
	mathrand "math/rand/v2"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"os/signal"
	"path/filepath"
	"reflect"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

var version = "2.4.1"

const (
	generationMismatchGrace       = 15 * time.Second
	generationMismatchLogInterval = 5 * time.Minute
)

var logger = slog.New(slog.NewJSONHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelInfo}))

type identity struct {
	EdgeID, Certificate, PrivateKey, PublicKey string
	BootstrapTokenHash                         string `json:",omitempty"`
	// AcceptedPublicKeys holds signing keys a trusted key endorsed during a rotation and that have
	// not yet signed a delivery.
	AcceptedPublicKeys []string `json:",omitempty"`
}
type state struct {
	Sequence uint64                     `json:"sequence"`
	Domains  map[string]json.RawMessage `json:"domains"`
}
type ack struct {
	Sequence        uint64 `json:"sequence"`
	Rejected        bool   `json:"rejected"`
	Reason, Details string
}
type generationMismatchTracker struct {
	signature  string
	since      time.Time
	lastLog    time.Time
	suppressed uint64
}
type generationMismatchReport struct {
	counts     map[string]int
	total      int
	suppressed uint64
}
type client struct {
	// reportedSecurity holds the security-event totals the control plane last accepted, so a heartbeat carries only what changed.
	reportedSecurity map[securityKey]float64
	// reportedSecurityAt is, per domain, the count of the accepted heartbeat that last carried it, so the domain reported longest ago goes first.
	reportedSecurityAt                 map[int64]uint64
	securityRound                      uint64
	base, dir, runtimeDir, statusToken string
	backupKey                          []byte
	gatewayBindings                    string
	gatewayBindingsConfigured          bool
	gatewayRevision                    uint64
	gatewayStatusURL                   string
	derivedEnsured                     bool
	keyUnassigned                      map[string]time.Time
	challenge                          challengeKeySet
	challengeFetched                   time.Time
	rateMitigations                    rateMitigationSet
	rateMitigationsFetched             time.Time
	longRate                           []map[string]any
	offenders                          []map[string]any
	uploadScanner                      map[string]any
	statusURLs                         []string
	usageSyncedAt                      time.Time
	cellAssignments                    map[string]string
	cellTargets                        map[string]cellTarget
	gatewayAddresses                   []string
	gatewayAddressMap                  map[string]string
	gatewayAddressMapRequired          bool
	http                               *http.Client
	lifetime                           context.Context
	originPolicy                       originPolicy
	originPolicyChecksum               string
	originPolicyLoaded                 bool
	storedDigests                      map[string]string
	dns                                dnsState
	dnsAPIURL, dnsAPIKey               string
	dnsHTTP                            *http.Client
	dnsReport                          map[string]any
	lastBackup                         time.Time
	id                                 identity
	generationMismatches               generationMismatchTracker
	renewalRetryAt                     time.Time
	controlRoute                       controlState
	controlLoaded                      bool
	controlDialed                      string
	seedAddresses                      []string
	telemetryURL                       string
	tlsFailures                        tlsFailureReporter
	probeObservations                  originProbeReporter
	probeHeadroomAt                    time.Time
}
type manifest struct {
	Sequence                              uint64  `json:"sequence"`
	Kind                                  string  `json:"kind"`
	DomainID                              *uint64 `json:"domain_id"`
	Checksum, Signature, Minimum, Maximum string
}

func main() {
	if len(os.Args) == 2 && os.Args[1] == "--version" {
		fmt.Println(version)
		return
	}
	if len(os.Args) == 2 && os.Args[1] == "--origin-probe-worker" {
		if err := runProbeWorker(env("EDGE_PROBE_SOCKET", "")); err != nil {
			fatal(err)
		}
		return
	}
	if len(os.Args) == 2 && os.Args[1] == "--origin-probe-worker-healthcheck" {
		os.Exit(probeWorkerHealth(env("EDGE_PROBE_SOCKET", "")))
	}
	if len(os.Args) == 2 && os.Args[1] == "--healthcheck" {
		os.Exit(healthcheck(env("EDGE_STATE_DIR", "/var/lib/cdnfoundry/agent")))
	}
	c := &client{
		base: strings.TrimRight(required("EDGE_CONTROL_URL"), "/"), dir: env("EDGE_STATE_DIR", "/var/lib/cdnfoundry/agent"),
		runtimeDir: required("EDGE_RUNTIME_DIR"), statusToken: env("EDGE_STATUS_TOKEN", ""),
		gatewayBindings:  env("EDGE_GATEWAY_BINDINGS", ""),
		gatewayStatusURL: env("EDGE_GATEWAY_STATUS_URL", ""),
		telemetryURL:     env("EDGE_TELEMETRY_URL", ""),
		statusURLs:       splitNonempty(env("EDGE_CELL_STATUS_URLS", "")), http: &http.Client{Timeout: 15 * time.Second},
		dnsAPIURL: env("EDGE_DNS_API_URL", ""), dnsAPIKey: env("EDGE_DNS_API_KEY", ""), dnsHTTP: &http.Client{Timeout: 10 * time.Second},
	}
	c.gatewayBindingsConfigured = c.gatewayBindings != ""
	if seed := splitNonempty(env("EDGE_CONTROL_ADDRESSES", "")); len(seed) > 0 {
		addresses, err := parseControlAddresses(seed)
		if err != nil {
			fatal(errors.New("EDGE_CONTROL_ADDRESSES: " + err.Error()))
		}
		c.seedAddresses = addresses
	}
	if err := json.Unmarshal([]byte(env("EDGE_CELL_ASSIGNMENTS", "{}")), &c.cellAssignments); err != nil || len(c.cellAssignments) > 32 {
		fatal(errors.New("EDGE_CELL_ASSIGNMENTS must be an object with at most 32 slots"))
	}
	if err := json.Unmarshal([]byte(env("EDGE_CELL_TARGETS", "{}")), &c.cellTargets); err != nil || len(c.cellTargets) > 32 {
		fatal(errors.New("EDGE_CELL_TARGETS must be an object with at most 32 slots"))
	}
	for cellName, target := range c.cellTargets {
		if !validCellName(cellName) || !validGatewayEndpoint(target.HTTP) || !validGatewayEndpoint(target.HTTPS) {
			fatal(errors.New("EDGE_CELL_TARGETS contains an invalid slot or endpoint"))
		}
	}
	if err := json.Unmarshal([]byte(env("EDGE_GATEWAY_ADDRESSES", "[]")), &c.gatewayAddresses); err != nil || len(c.gatewayAddresses) > 2 {
		fatal(errors.New("EDGE_GATEWAY_ADDRESSES must be an array with at most two IP addresses"))
	}
	for _, address := range c.gatewayAddresses {
		if net.ParseIP(address) == nil {
			fatal(errors.New("EDGE_GATEWAY_ADDRESSES contains an invalid IP address"))
		}
	}
	var err error
	c.gatewayAddressMap, err = parseGatewayAddressMap(env("EDGE_GATEWAY_ADDRESS_MAP", "{}"))
	if err != nil {
		fatal(err)
	}
	if len(c.gatewayAddresses) > 0 && len(c.gatewayAddressMap) > 0 {
		fatal(errors.New("EDGE_GATEWAY_ADDRESSES and EDGE_GATEWAY_ADDRESS_MAP cannot both be set"))
	}
	c.gatewayAddressMapRequired = env("EDGE_GATEWAY_REQUIRE_ADDRESS_MAP", "false") == "true"
	if c.gatewayBindingsConfigured {
		c.gatewayBindings, err = rewriteGatewayBindingsJSON(c.gatewayBindings, c.gatewayAddressMap, c.gatewayAddressMapRequired)
		if err != nil {
			fatal(err)
		}
	}
	for cellName, poolName := range c.cellAssignments {
		if !validCellName(cellName) || poolName != "" && !validPoolName(poolName) {
			fatal(errors.New("EDGE_CELL_ASSIGNMENTS contains an invalid slot or pool"))
		}
	}
	if err := c.configureServerTrust(env("EDGE_CONTROL_CA_CERTIFICATE", "")); err != nil {
		fatal(err)
	}
	if err := os.MkdirAll(c.dir, 0700); err != nil {
		fatal(err)
	}
	if c.backupKey, err = readBackupKey(env("EDGE_STATE_ENCRYPTION_KEY_FILE", "")); err != nil {
		fatal(err)
	}
	if len(c.backupKey) > 0 {
		var filesystem syscall.Statfs_t
		if err := syscall.Statfs(c.runtimeDir, &filesystem); err != nil || filesystem.Type != tmpfsMagic {
			fatal(errors.New("active edge runtime must be on tmpfs"))
		}
	}
	if err := c.loadOrRegister(); err != nil {
		fatal(err)
	}
	if err := c.configureMutualTLS(); err != nil {
		fatal(err)
	}
	if err := c.restoreBackup(); err != nil {
		logger.Error("encrypted runtime recovery failed", "event", "runtime_recovery_failed", "edge_id", c.id.EdgeID, "error_code", "runtime_recovery_failed", "error", err.Error())
	}
	logger.Info("edge agent started", "event", "service_started", "edge_id", c.id.EdgeID, "version", version)
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	c.lifetime = ctx
	once := env("EDGE_ONCE", "false") == "true"
	if !once {
		go c.probeLoop(ctx)
	}
	var lastFailure string
	var lastFailureAt time.Time
	failures := 0
	for {
		// Liveness is the loop itself. An unreachable control plane must not
		// restart the agent, but a hung loop must.
		touchLiveness(c.dir)
		if err := c.renewIdentityIfDue(time.Now()); err != nil {
			logger.Error("edge identity renewal failed", "event", "edge_identity_renewal_failed", "edge_id", c.id.EdgeID, "error_code", "edge_identity_renewal_failed", "error", err.Error())
		}
		failed := false
		// The DNS node is brought up to date first, so this synchronization's heartbeat reports it.
		c.dnsReport = c.syncDNS()
		if err := c.sync(); err != nil {
			failed = true
			if err.Error() != lastFailure || time.Since(lastFailureAt) >= time.Minute {
				logger.Error("edge synchronization failed", "event", "edge_sync_failed", "edge_id", c.id.EdgeID, "error_code", "edge_sync_failed", "error", err.Error())
				lastFailure, lastFailureAt = err.Error(), time.Now()
			}
		} else if lastFailure != "" {
			logger.Info("edge synchronization recovered", "event", "edge_sync_recovered", "edge_id", c.id.EdgeID)
			lastFailure = ""
		}
		if err := c.processTasks(); err != nil {
			failed = true
			logger.Error("edge task polling failed", "event", "edge_task_poll_failed", "edge_id", c.id.EdgeID, "error_code", "edge_task_poll_failed", "error", err.Error())
		}
		if once {
			logger.Info("edge agent stopped", "event", "service_stopped", "edge_id", c.id.EdgeID)
			return
		}
		if failed {
			failures++
		} else {
			failures = 0
		}
		select {
		case <-ctx.Done():
			logger.Info("edge agent stopped", "event", "service_stopped", "edge_id", c.id.EdgeID)
			return
		case <-time.After(nextInterval(failures, mathrand.Float64)):
		}
	}
}

func (c *client) configureServerTrust(path string) error {
	if path == "" {
		return nil
	}
	pemBytes, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	roots, err := x509.SystemCertPool()
	if err != nil || roots == nil {
		roots = x509.NewCertPool()
	}
	if !roots.AppendCertsFromPEM(pemBytes) {
		return errors.New("EDGE_CONTROL_CA_CERTIFICATE contains no certificates")
	}
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.TLSClientConfig = &tls.Config{RootCAs: roots, MinVersion: tls.VersionTLS12}
	c.http.Transport = transport
	return nil
}

func (c *client) ensureDerivedRuntime(current state) error {
	if c.derivedEnsured {
		return nil
	}

	return c.activate(current)
}

type edgeTask struct {
	ProbeLease *originProbeLease `json:"probe_lease,omitempty"`
	ID         string            `json:"id"`
	Type       string            `json:"type"`
	Payload    struct {
		CellName           string            `json:"cell_name"`
		Addresses          []string          `json:"addresses"`
		AddressFamily      int               `json:"address_family,omitempty"`
		Allowlist          []string          `json:"private_allowlist"`
		BlockedNetworks    []string          `json:"blocked_networks"`
		Domain             string            `json:"domain"`
		ProbeAddress       string            `json:"address"`
		ProbeZone          string            `json:"zone"`
		PurgeType          string            `json:"type"`
		CacheEpoch         uint64            `json:"cache_epoch"`
		PurgeID            uint64            `json:"purge_id"`
		CacheKeys          []string          `json:"cache_keys"`
		CellNames          []string          `json:"cell_names"`
		EmergencyActive    bool              `json:"active"`
		EmergencyActions   []string          `json:"actions"`
		EmergencyExpiresAt *int64            `json:"expires_at"`
		Versions           map[string]string `json:"versions"`
		ProbeExpiresAt     int64             `json:"probe_expires_at"`
		DomainID           int64             `json:"domain_id"`
		RecordID           int64             `json:"record_id"`
		OriginRole         string            `json:"origin_role"`
		ProbeGroup         string            `json:"probe_group"`
		ProbeSignal        string            `json:"probe_signal"`
		OriginChecksum     string            `json:"origin_checksum"`
		OperationID        string            `json:"operation_id"`
		OverlaySequence    uint64            `json:"overlay_sequence"`
		OverlayState       string            `json:"state"`
		OverlayLimits      map[string]int64  `json:"limits"`
		OverlayIncident    *securityIncident `json:"incident"`
		Origin             struct {
			Host              string `json:"host"`
			Scheme            string `json:"scheme"`
			HostHeader        string `json:"host_header"`
			SNI               string `json:"sni"`
			Port              int    `json:"port"`
			VerifyTLS         bool   `json:"verify_tls"`
			ConnectTimeoutMS  int    `json:"connect_timeout_ms"`
			ResponseTimeoutMS int    `json:"response_timeout_ms"`
			HealthCheck       *struct {
				Path string `json:"path"`
			} `json:"health_check"`
		} `json:"origin"`
	} `json:"payload"`
}

func (c *client) processTasks() error {
	defer c.flushOriginProbeObservations()
	var response struct {
		Data []edgeTask `json:"data"`
	}
	if err := c.request("GET", "/edge/v1/tasks", nil, &response, true); err != nil {
		return err
	}
	for _, task := range response.Data {
		startedAt := time.Now()
		logger.Info("edge task started", append([]any{"event", "edge_task_started", "task_id", task.ID, "task_type", task.Type, "edge_id", c.id.EdgeID}, task.logFields()...)...)
		if task.Type == "runtime_upgrade" {
			logger.Info("runtime upgrade intent received", "event", "runtime_upgrade_intent", "task_id", task.ID, "edge_id", c.id.EdgeID)
			complete, result, status := c.runRuntimeUpgrade(task)
			if !complete {
				logger.Info("runtime upgrade intent persisted", "event", "runtime_upgrade_intent_persisted", "task_id", task.ID, "edge_id", c.id.EdgeID)
				continue
			}
			if err := c.request("POST", "/edge/v1/tasks/"+task.ID+"/result", map[string]any{"status": status, "result": result}, &map[string]any{}, true); err != nil {
				return err
			}
			logger.Info("edge task completed", "event", "edge_task_result", "task_id", task.ID, "task_type", task.Type, "status", status, "edge_id", c.id.EdgeID, "duration_ms", time.Since(startedAt).Milliseconds())
			continue
		}
		result := map[string]any{"status": "failed", "failure_reason": "cell_supervisor_unavailable"}
		status := "failed"
		if task.Type == "origin_test" {
			verified, err := c.verifyOriginProbeLease(task)
			if err != nil {
				logger.Error("origin probe lease rejected", "event", "origin_probe_lease_rejected", "task_id", task.ID, "edge_id", c.id.EdgeID, "error", err.Error())
				continue
			}
			task = verified
			// Origin checks stay in the worker's resource and network namespace, including when the worker is unavailable.
			result = c.runOriginProbe(task)
			c.queueOriginProbeObservation(task, result)
			status = "succeeded"
		} else if strings.HasPrefix(task.Type, "cell_") {
			result, status = c.runCellTask(task)
		} else if task.Type == "cache_purge" {
			result, status = c.runCachePurge(task)
		} else if task.Type == "emergency_mode" {
			result, status = c.runEmergencyMode(task)
		} else if task.Type == "security_overlay" {
			result, status = c.runSecurityOverlay(task)
		} else if task.Type == "dns_probe" {
			result, status = runDNSProbe(task)
		}
		if err := c.request("POST", "/edge/v1/tasks/"+task.ID+"/result", map[string]any{"status": status, "result": result}, &map[string]any{}, true); err != nil {
			return err
		}
		logger.Info("edge task completed", append([]any{"event", "edge_task_result", "task_id", task.ID, "task_type", task.Type, "status", status, "edge_id", c.id.EdgeID, "duration_ms", time.Since(startedAt).Milliseconds()}, task.logFields()...)...)
	}
	return nil
}

func (c *client) runRuntimeUpgrade(task edgeTask) (bool, map[string]any, string) {
	if len(task.Payload.Versions) != 4 {
		return true, map[string]any{"status": "failed", "failure_reason": "invalid_runtime_versions"}, "failed"
	}
	for _, component := range []string{"gateway", "agent", "normal_cell", "waf_cell"} {
		reference := task.Payload.Versions[component]
		parts := strings.Split(reference, "@sha256:")
		if len(parts) != 2 || len(parts[1]) != 64 {
			return true, map[string]any{"status": "failed", "failure_reason": "invalid_runtime_versions"}, "failed"
		}
		if _, err := hex.DecodeString(parts[1]); err != nil {
			return true, map[string]any{"status": "failed", "failure_reason": "invalid_runtime_versions"}, "failed"
		}
	}
	current := runtimeVersions()
	if reflect.DeepEqual(current, task.Payload.Versions) {
		return true, map[string]any{"status": "completed"}, "succeeded"
	}
	if err := atomicJSON(filepath.Join(c.dir, "desired-runtime.json"), map[string]any{
		"schema_version": 1, "task_id": task.ID, "versions": task.Payload.Versions,
	}); err != nil {
		return true, map[string]any{"status": "failed", "failure_reason": "runtime_intent_write_failed"}, "failed"
	}
	// A fixed, privileged installer watches this bounded intent file. The agent
	// deliberately has no container-engine socket and executes no commands.
	return false, nil, ""
}

func runtimeVersions() map[string]string {
	versions := map[string]string{}
	_ = json.Unmarshal([]byte(env("EDGE_RUNTIME_VERSIONS", "{}")), &versions)
	return versions
}

func (c *client) runEmergencyMode(task edgeTask) (map[string]any, string) {
	if len(task.Payload.EmergencyActions) > 11 || len(task.Payload.CellNames) > 32 {
		return map[string]any{"status": "failed", "failure_reason": "invalid_emergency_task"}, "failed"
	}
	command := map[string]any{
		"task_id": task.ID, "action": "emergency_mode", "active": task.Payload.EmergencyActive,
		"actions": task.Payload.EmergencyActions, "expires_at": task.Payload.EmergencyExpiresAt,
	}
	applied := 0
	for _, endpoint := range c.statusURLs {
		cell, ok := c.cellStatus(endpoint)
		if !ok {
			continue
		}
		cellName, _ := cell["name"].(string)
		if cellName == "" || len(task.Payload.CellNames) > 0 && !containsString(task.Payload.CellNames, cellName) {
			continue
		}
		if err := c.control(endpoint, command); err != nil {
			return map[string]any{"status": "failed", "failure_reason": "emergency_control_failed", "applied_cells": applied}, "failed"
		}
		if err := c.saveEmergencyControl(cellName, emergencyControl{Active: task.Payload.EmergencyActive, Actions: task.Payload.EmergencyActions, ExpiresAt: task.Payload.EmergencyExpiresAt}); err != nil {
			return map[string]any{"status": "failed", "failure_reason": "control_state_persist_failed", "applied_cells": applied}, "failed"
		}
		applied++
	}
	if applied == 0 {
		return map[string]any{"status": "failed", "failure_reason": "cell_not_found"}, "failed"
	}
	return map[string]any{"status": "completed", "applied_cells": applied, "active": task.Payload.EmergencyActive}, "succeeded"
}

func containsString(values []string, expected string) bool {
	for _, value := range values {
		if value == expected {
			return true
		}
	}
	return false
}

func (c *client) runCachePurge(task edgeTask) (map[string]any, string) {
	if task.Payload.Domain == "" || (task.Payload.PurgeType != "all" && task.Payload.PurgeType != "urls") || task.Payload.CacheEpoch == 0 || task.Payload.PurgeID == 0 || len(task.Payload.CacheKeys) > 100 {
		return map[string]any{"status": "failed", "failure_reason": "invalid_cache_purge_task"}, "failed"
	}
	if task.Payload.PurgeType == "all" && len(task.Payload.CacheKeys) != 0 || task.Payload.PurgeType == "urls" && len(task.Payload.CacheKeys) == 0 {
		return map[string]any{"status": "failed", "failure_reason": "invalid_cache_purge_task"}, "failed"
	}
	keys := task.Payload.CacheKeys
	if keys == nil {
		// The cell control protocol requires an array even when the API sends
		// null for a full purge. Preserve its strict typed validation.
		keys = []string{}
	}
	command := map[string]any{
		"task_id": task.ID, "action": "cache_purge", "domain": task.Payload.Domain,
		"type": task.Payload.PurgeType, "cache_epoch": task.Payload.CacheEpoch, "purge_id": task.Payload.PurgeID, "cache_keys": keys,
	}
	if err := c.persistPurge(persistedPurge{
		PurgeID: task.Payload.PurgeID, Domain: task.Payload.Domain, Type: task.Payload.PurgeType,
		Epoch: task.Payload.CacheEpoch, Keys: keys, At: time.Now().Unix(),
	}); err != nil {
		reason := "cache_purge_persist_failed"
		if errors.Is(err, errPurgeCapacity) {
			reason = "cache_purge_capacity_exceeded"
		}
		return map[string]any{"status": "failed", "failure_reason": reason}, "failed"
	}
	applied := 0
	for _, endpoint := range c.statusURLs {
		if err := c.control(endpoint, command); err != nil {
			return map[string]any{"status": "failed", "failure_reason": "cache_purge_control_failed", "applied_cells": applied}, "failed"
		}
		applied++
	}
	if applied == 0 {
		return map[string]any{"status": "failed", "failure_reason": "cell_not_found"}, "failed"
	}
	return map[string]any{"status": "completed", "applied_cells": applied, "type": task.Payload.PurgeType}, "succeeded"
}

func (c *client) runCellTask(task edgeTask) (map[string]any, string) {
	action := strings.TrimPrefix(task.Type, "cell_")
	if task.Payload.CellName == "" || (action != "drain" && action != "undrain" && action != "restart") {
		return map[string]any{"status": "failed", "failure_reason": "invalid_cell_task"}, "failed"
	}
	for _, endpoint := range c.statusURLs {
		cell, ok := c.cellStatus(endpoint)
		if !ok || cell["name"] != task.Payload.CellName {
			continue
		}
		if err := c.controlCell(endpoint, task.ID, action); err != nil {
			return map[string]any{"status": "failed", "failure_reason": "control_request_failed"}, "failed"
		}
		if action == "drain" || action == "undrain" {
			if err := c.saveCellControl(task.Payload.CellName, action == "drain"); err != nil {
				return map[string]any{"status": "failed", "failure_reason": "control_state_persist_failed"}, "failed"
			}
		}
		return map[string]any{"status": "completed", "cell_name": task.Payload.CellName, "action": action}, "succeeded"
	}
	return map[string]any{"status": "failed", "failure_reason": "cell_not_found"}, "failed"
}

func (c *client) controlCell(endpoint, taskID, action string) error {
	return c.control(endpoint, map[string]any{"task_id": taskID, "action": action})
}

func (c *client) control(endpoint string, command map[string]any) error {
	controlURL := strings.TrimSuffix(endpoint, "/passive-failures") + "/control"
	body, err := json.Marshal(command)
	if err != nil {
		return err
	}
	if len(body) > 128<<10 {
		return errors.New("cell control payload exceeds 128 KiB")
	}
	req, err := http.NewRequest("POST", controlURL, bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Edge-Status-Token", c.statusToken)
	response, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer response.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 4096))
	if response.StatusCode != http.StatusOK {
		return fmt.Errorf("cell control returned %s", response.Status)
	}
	return nil
}

func (c *client) saveCellControl(cellName string, drained bool) error {
	controls, err := c.loadCellControls()
	if err != nil {
		return err
	}
	controls[cellName] = drained
	return atomicJSON(filepath.Join(c.dir, "cell-controls.json"), controls)
}

func (c *client) loadCellControls() (map[string]bool, error) {
	controls := map[string]bool{}
	body, err := os.ReadFile(filepath.Join(c.dir, "cell-controls.json"))
	if errors.Is(err, os.ErrNotExist) {
		return controls, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(body, &controls); err != nil {
		return nil, err
	}
	return controls, nil
}

type emergencyControl struct {
	Active    bool     `json:"active"`
	Actions   []string `json:"actions"`
	ExpiresAt *int64   `json:"expires_at"`
}

func (c *client) saveEmergencyControl(cellName string, control emergencyControl) error {
	controls, err := c.loadEmergencyControls()
	if err != nil {
		return err
	}
	if control.Active {
		controls[cellName] = control
	} else {
		delete(controls, cellName)
	}
	return atomicJSON(filepath.Join(c.dir, "emergency-controls.json"), controls)
}

func (c *client) loadEmergencyControls() (map[string]emergencyControl, error) {
	controls := map[string]emergencyControl{}
	body, err := os.ReadFile(filepath.Join(c.dir, "emergency-controls.json"))
	if errors.Is(err, os.ErrNotExist) {
		return controls, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(body, &controls); err != nil {
		return nil, err
	}
	return controls, nil
}

// The ceilings of one origin probe: the connection and the whole exchange. They clamp the origin's own timeouts.
const (
	probeConnectCeiling = 3 * time.Second
	probeTotalCeiling   = 5 * time.Second
)

// logFields are the identifiers a task carries that a log search joins on: the domain and the operation. A task without them adds none,
// and nothing else of the payload (an origin, an address, a key) is ever logged.
func (t edgeTask) logFields() []any {
	fields := []any{}
	if t.Payload.DomainID > 0 {
		fields = append(fields, "domain_id", t.Payload.DomainID)
	}
	if id := t.Payload.OperationID; id != "" && len(id) <= 64 {
		fields = append(fields, "operation_id", id)
	}
	return fields
}

// A probe task runs once. The ids of the tasks already run are remembered for a while, so a task the control plane delivers again
// (a retry after a lost answer, or a replayed message) is answered as replayed without contacting the origin a second time.
const (
	probeSeenLimit = 4096
	probeSeenTTL   = 15 * time.Minute
)

var probeSeen = struct {
	sync.Mutex
	at map[string]time.Time
}{at: map[string]time.Time{}}

// probeAlreadyRun records the task id and reports whether it had been run before. Old entries leave first when the list is full.
func probeAlreadyRun(id string, now time.Time) bool {
	if id == "" {
		return false
	}
	probeSeen.Lock()
	defer probeSeen.Unlock()
	if seen, ok := probeSeen.at[id]; ok && now.Sub(seen) < probeSeenTTL {
		return true
	}
	if len(probeSeen.at) >= probeSeenLimit {
		for key, seen := range probeSeen.at {
			if now.Sub(seen) >= probeSeenTTL {
				delete(probeSeen.at, key)
			}
		}
		for len(probeSeen.at) >= probeSeenLimit {
			oldest, oldestAt := "", now
			for key, seen := range probeSeen.at {
				if oldest == "" || seen.Before(oldestAt) {
					oldest, oldestAt = key, seen
				}
			}
			delete(probeSeen.at, oldest)
		}
	}
	probeSeen.at[id] = now
	return false
}

func runOriginTest(task edgeTask) (result map[string]any) {
	started := time.Now()
	result = map[string]any{"status": "unhealthy"}
	defer func() { result["latency_ms"] = min(time.Since(started).Milliseconds(), int64(60000)) }()
	if task.Payload.AddressFamily != 0 && task.Payload.AddressFamily != 4 && task.Payload.AddressFamily != 6 {
		result["failure_reason"] = "blocked_destination"
		return result
	}
	// A task the control plane gave an expiry is dropped once it has passed, so a backlog after an outage is not probed late.
	if task.Payload.ProbeExpiresAt > 0 && time.Now().Unix() >= task.Payload.ProbeExpiresAt {
		result["failure_reason"] = "task_expired"
		return result
	}
	if probeAlreadyRun(task.ID, time.Now()) {
		result["failure_reason"] = "task_replayed"
		return result
	}
	if len(task.Payload.Addresses) == 0 || len(task.Payload.Addresses) > 64 {
		result["failure_reason"] = "dns_resolution_failed"
		return result
	}
	approved := make(map[netip.Addr]bool, len(task.Payload.Addresses))
	for _, address := range task.Payload.Addresses {
		if blockedIP(address, task.Payload.Allowlist, task.Payload.BlockedNetworks) {
			result["failure_reason"] = "blocked_destination"
			return result
		}
		ip, _ := netip.ParseAddr(address)
		approved[ip] = true
	}
	origin := task.Payload.Origin
	if !allowedOriginPorts[origin.Port] {
		result["failure_reason"] = "blocked_destination"
		return result
	}
	// A probe is bounded whatever the origin's own settings ask for, so one origin cannot hold the agent for a minute.
	connectTimeout := min(boundedDuration(origin.ConnectTimeoutMS, 100, 10000), probeConnectCeiling)
	responseTimeout := min(boundedDuration(origin.ResponseTimeoutMS, 500, 60000), probeTotalCeiling)
	ctx, cancel := context.WithTimeout(context.Background(), responseTimeout)
	defer cancel()
	var resolved []netip.Addr
	var err error
	if literal, parseErr := netip.ParseAddr(origin.Host); parseErr == nil {
		resolved = []netip.Addr{literal}
	} else {
		lookupCtx, cancelLookup := context.WithTimeout(ctx, min(connectTimeout, 3*time.Second))
		resolved, err = net.DefaultResolver.LookupNetIP(lookupCtx, "ip", origin.Host)
		cancelLookup()
	}
	if err != nil || len(resolved) == 0 || len(resolved) > 64 {
		result["failure_reason"] = "dns_resolution_failed"
		return result
	}
	current := make(map[netip.Addr]bool, len(resolved))
	for _, address := range resolved {
		// A probe may only contact an address approved for this operation.
		// New answers require a fresh control-plane safety check, which also
		// excludes platform/edge addresses unavailable to the agent.
		if !approved[address] || blockedIP(address.String(), task.Payload.Allowlist, task.Payload.BlockedNetworks) {
			result["failure_reason"] = "blocked_destination"
			return result
		}
		current[address] = true
	}
	address := ""
	for _, candidate := range task.Payload.Addresses {
		ip, _ := netip.ParseAddr(candidate)
		family := task.Payload.AddressFamily
		if current[ip] && (family == 0 || (family == 4 && ip.Is4()) || (family == 6 && ip.Is6() && !ip.Is4In6())) {
			address = ip.String()
			break
		}
	}
	if address == "" {
		// Every fresh answer was safety-checked above, including the other family.
		// A missing answer for the assigned family must never fall back or dial an empty host.
		result["failure_reason"] = "dns_resolution_failed"
		return result
	}
	transport := &http.Transport{
		DisableKeepAlives:      true,
		MaxResponseHeaderBytes: 64 * 1024,
		TLSHandshakeTimeout:    connectTimeout,
		DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return (&net.Dialer{Timeout: connectTimeout}).DialContext(ctx, "tcp", net.JoinHostPort(address, strconv.Itoa(origin.Port)))
		},
		TLSClientConfig: &tls.Config{ServerName: first(origin.SNI, origin.HostHeader), InsecureSkipVerify: !origin.VerifyTLS, MinVersion: tls.VersionTLS12},
	}
	path := "/"
	if origin.HealthCheck != nil && strings.HasPrefix(origin.HealthCheck.Path, "/") {
		path = origin.HealthCheck.Path
	}
	req, err := http.NewRequestWithContext(ctx, "GET", origin.Scheme+"://"+net.JoinHostPort(origin.Host, strconv.Itoa(origin.Port))+path, nil)
	if err == nil {
		req.Host = origin.HostHeader
		client := &http.Client{Transport: transport, Timeout: responseTimeout, CheckRedirect: func(_ *http.Request, _ []*http.Request) error { return http.ErrUseLastResponse }}
		var response *http.Response
		response, err = client.Do(req)
		if response != nil {
			result["http_status"] = response.StatusCode
			_ = response.Body.Close()
			if response.StatusCode >= 200 && response.StatusCode < 400 {
				result["status"] = "healthy"
				result["failure_reason"] = nil
			} else {
				result["failure_reason"] = "http_status_unhealthy"
			}
		}
	}
	result["resolved_address"] = address
	if origin.Scheme == "https" {
		if err == nil && origin.VerifyTLS {
			result["tls_result"] = "verified"
		} else if err == nil {
			result["tls_result"] = "unverified"
		} else {
			result["tls_result"] = "failed"
		}
	}
	if err != nil {
		if timeout, ok := err.(net.Error); ok && timeout.Timeout() {
			result["failure_reason"] = "connect_timeout"
		} else if origin.Scheme == "https" {
			result["failure_reason"] = "tls_handshake_failed"
		} else {
			result["failure_reason"] = "connect_failed"
		}
	}
	return result
}

func boundedDuration(milliseconds, minimum, maximum int) time.Duration {
	if milliseconds < minimum {
		milliseconds = minimum
	}
	if milliseconds > maximum {
		milliseconds = maximum
	}
	return time.Duration(milliseconds) * time.Millisecond
}

func first(values ...string) string {
	for _, value := range values {
		if value != "" {
			return value
		}
	}
	return ""
}

// allowedOriginPorts is the only set of ports an origin may use. It mirrors
// OriginData::ALLOWED_PORTS in the control plane and allowed_origin_ports in runtime.lua.
var allowedOriginPorts = map[int]bool{80: true, 443: true, 2052: true, 2053: true, 2082: true, 2083: true, 2086: true, 2087: true, 2095: true, 2096: true, 8000: true, 8008: true, 8080: true, 8081: true, 8088: true, 8443: true, 8444: true, 8880: true, 8888: true, 9000: true, 9443: true}

func blockedIP(address string, allowlist, blockedNetworks []string) bool {
	parsed, err := netip.ParseAddr(address)
	if err != nil || parsed.Is4In6() || parsed.Zone() != "" {
		return true
	}
	ip := net.IP(parsed.AsSlice())
	if ip.IsUnspecified() || ip.IsLoopback() || ip.IsLinkLocalUnicast() || ip.IsLinkLocalMulticast() || ip.IsMulticast() {
		return true
	}
	if inNetworks(ip, blockedNetworks) {
		return true
	}
	private := ip.IsPrivate() || inNetworks(ip, []string{"100.64.0.0/10", "fec0::/10"})
	if !private {
		return inNetworks(ip, []string{
			"0.0.0.0/8", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "198.18.0.0/15",
			"198.51.100.0/24", "203.0.113.0/24", "224.0.0.0/4", "240.0.0.0/4",
			"64:ff9b::/96", "64:ff9b:1::/48", "2001:db8::/32",
			// Transition ranges embed an IPv4 address that would bypass the IPv4 rules.
			"::/96", "2002::/16", "2001::/23", "100::/64",
		})
	}
	for _, cidr := range allowlist {
		_, network, err := net.ParseCIDR(cidr)
		if err == nil && network.Contains(ip) {
			return false
		}
	}
	return true
}

func inNetworks(ip net.IP, cidrs []string) bool {
	for _, cidr := range cidrs {
		_, network, err := net.ParseCIDR(cidr)
		if err == nil && network.Contains(ip) {
			return true
		}
	}
	return false
}

func (c *client) loadOrRegister() error {
	p := filepath.Join(c.dir, "identity.json")
	bootstrapToken := env("EDGE_BOOTSTRAP_TOKEN", "")
	if err := c.readAgentSecret(p, &c.id); err == nil {
		if c.id.Certificate == "" || c.id.PrivateKey == "" {
			return errors.New("legacy edge identity requires administrator rotation")
		}
		// A consumed token may briefly remain in the environment while the host
		// activation script removes it. Remember its hash so a container restart
		// during that boundary cannot accidentally request another identity.
		if bootstrapToken == "" || c.id.BootstrapTokenHash != "" && hashToken(bootstrapToken) == c.id.BootstrapTokenHash {
			return nil
		}
	}
	edgeID := required("EDGE_ID")
	if c.id.EdgeID != "" && c.id.EdgeID != edgeID {
		return errors.New("EDGE_ID does not match the persisted edge identity")
	}
	pendingPath := filepath.Join(c.dir, "pending-registration.json")
	var pending struct {
		EdgeID, CSR, PrivateKey string
	}
	if err := c.readAgentSecret(pendingPath, &pending); err == nil {
		if pending.EdgeID != edgeID || pending.CSR == "" || pending.PrivateKey == "" {
			return errors.New("invalid pending edge registration; rotate the bootstrap identity")
		}
	} else if errors.Is(err, os.ErrNotExist) {
		csr, privateKey, err := certificateRequest(edgeID)
		if err != nil {
			return err
		}
		pending.EdgeID, pending.CSR, pending.PrivateKey = edgeID, csr, privateKey
		if err := c.writeAgentSecret(pendingPath, pending); err != nil {
			return err
		}
	} else {
		return err
	}
	bootstrapToken = required("EDGE_BOOTSTRAP_TOKEN")
	body := map[string]any{"edge_id": edgeID, "bootstrap_token": bootstrapToken, "agent_version": version, "certificate_request": pending.CSR}
	// Explicit decode avoids relying on field-name matching for snake_case.
	var raw struct {
		Data map[string]string `json:"data"`
	}
	if err := c.request("POST", "/edge/v1/register", body, &raw, false); err != nil {
		return err
	}
	c.id = identity{
		EdgeID: raw.Data["edge_id"], Certificate: raw.Data["identity_certificate"], PrivateKey: pending.PrivateKey,
		PublicKey: raw.Data["signing_public_key"], BootstrapTokenHash: hashToken(bootstrapToken),
	}
	if err := c.writeAgentSecret(p, c.id); err != nil {
		return err
	}
	if err := os.Remove(pendingPath); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

func hashToken(token string) string {
	digest := sha256.Sum256([]byte(token))
	return hex.EncodeToString(digest[:])
}

func certificateRequest(edgeID string) (string, string, error) {
	privateKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return "", "", err
	}
	request, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{Subject: pkix.Name{CommonName: edgeID}}, privateKey)
	if err != nil {
		return "", "", err
	}
	encodedKey, err := x509.MarshalPKCS8PrivateKey(privateKey)
	if err != nil {
		return "", "", err
	}
	return string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE REQUEST", Bytes: request})), string(pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: encodedKey})), nil
}

func (c *client) configureMutualTLS() error {
	certificate, err := tls.X509KeyPair([]byte(c.id.Certificate), []byte(c.id.PrivateKey))
	if err != nil {
		return err
	}
	transport := http.DefaultTransport.(*http.Transport).Clone()
	if existing, ok := c.http.Transport.(*http.Transport); ok {
		transport = existing.Clone()
	}
	if transport.TLSClientConfig == nil {
		transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
	} else {
		transport.TLSClientConfig = transport.TLSClientConfig.Clone()
	}
	transport.TLSClientConfig.Certificates = []tls.Certificate{certificate}
	transport.DialContext = dialControl(&net.Dialer{Timeout: controlDialTimeout, KeepAlive: 30 * time.Second})
	if previous, ok := c.http.Transport.(*http.Transport); ok {
		// Connections opened with the previous certificate must not outlive it.
		previous.CloseIdleConnections()
	}
	c.http.Transport = transport
	return nil
}

func (c *client) sync() error {
	_ = c.flushAcks()
	if !c.gatewayBindingsConfigured {
		if err := c.refreshGatewayBindings(); err != nil {
			return err
		}
	}
	c.syncControlAddresses()
	policyChanged, err := c.syncOriginPolicy()
	if err != nil {
		return err
	}
	current, err := c.loadStoredState()
	if errors.Is(err, os.ErrNotExist) {
		return c.full()
	}
	if err != nil {
		return err
	}
	if err := c.ensureDerivedRuntime(current); err != nil {
		return err
	}
	if policyChanged {
		// Only the agent recompiles; no domain artifact changes when the policy does.
		if err := c.activate(current); err != nil {
			return err
		}
	}
	var response struct {
		Data        []manifestItem `json:"data"`
		KeyRotation *struct {
			PublicKey   string `json:"public_key"`
			Endorsement string `json:"endorsement"`
		} `json:"key_rotation"`
	}
	if err := c.request("GET", "/edge/v1/config/manifest?cursor="+strconv.FormatUint(current.Sequence, 10), nil, &response, true); err != nil {
		return err
	}
	if response.KeyRotation != nil {
		if err := c.noteRotation(response.KeyRotation.PublicKey, response.KeyRotation.Endorsement); err != nil {
			logger.Error("signing key rotation notice rejected", "event", "signing_key_rotation_rejected", "edge_id", c.id.EdgeID, "error", err.Error())
		}
	}
	if len(response.Data) == 0 {
		return c.heartbeat(current.Sequence)
	}
	logger.Info("runtime candidate received", "event", "runtime_candidate_received", "edge_id", c.id.EdgeID, "revision_id", response.Data[len(response.Data)-1].Sequence)
	last := current.Sequence
	var prepared []preparedArtifact
	var rejections []rejection
	for _, item := range response.Data {
		if item.Sequence > last {
			last = item.Sequence
		}
		artifact, rejected, err := c.prepareArtifact(item, current.Sequence)
		if err != nil {
			return err
		}
		if rejected != nil {
			rejections = append(rejections, *rejected)
			continue
		}
		prepared = append(prepared, artifact)
	}
	applied, more, err := c.applyArtifacts(current, prepared, last)
	if err != nil {
		return err
	}
	rejections = append(rejections, more...)
	sortRejections(rejections)
	// Rejections are queued before the applied sequence so the control plane
	// marks those domains failed before it counts the sequence as applied.
	for _, item := range rejections {
		c.queueAck(ack{Sequence: item.Sequence, Rejected: true, Reason: item.Reason, Details: item.Details})
	}
	c.queueAck(ack{Sequence: applied.Sequence})
	logger.Info("runtime candidate activated", "event", "runtime_candidate_activated", "edge_id", c.id.EdgeID, "revision_id", applied.Sequence, "rejected_artifacts", len(rejections))
	_ = c.flushAcks()
	return c.heartbeat(applied.Sequence)
}

func (c *client) refreshGatewayBindings() error {
	var response struct {
		Data struct {
			Revision uint64           `json:"revision"`
			Bindings []gatewayBinding `json:"bindings"`
		} `json:"data"`
	}
	if err := c.request("GET", "/edge/v1/gateway/config", nil, &response, true); err != nil {
		return err
	}
	rewriteGatewayTargets(response.Data.Bindings, c.cellTargets)
	if err := validateGatewayAddressMapCoverage(response.Data.Bindings, c.gatewayAddressMap, c.gatewayAddressMapRequired); err != nil {
		return err
	}
	response.Data.Bindings = rewriteGatewayAddressMap(response.Data.Bindings, c.gatewayAddressMap)
	response.Data.Bindings = rewriteGatewayAddresses(response.Data.Bindings, c.gatewayAddresses)
	c.updateGatewayRevision(response.Data.Revision)
	if len(response.Data.Bindings) == 0 {
		if c.gatewayBindings != "[]" {
			c.derivedEnsured = false
		}
		c.gatewayBindings = "[]"
		return nil
	}
	raw, err := json.Marshal(response.Data.Bindings)
	if err != nil {
		return err
	}
	if c.gatewayBindings != string(raw) {
		c.derivedEnsured = false
	}
	c.gatewayBindings = string(raw)
	return nil
}

func (c *client) updateGatewayRevision(revision uint64) {
	if c.gatewayRevision != revision {
		c.gatewayRevision = revision
		c.derivedEnsured = false
	}
}

func rewriteGatewayAddresses(bindings []gatewayBinding, addresses []string) []gatewayBinding {
	if len(addresses) == 0 {
		return bindings
	}
	rewritten := make([]gatewayBinding, 0, len(bindings)*len(addresses))
	seenPools := map[string]bool{}
	for _, binding := range bindings {
		if seenPools[binding.Pool] {
			continue
		}
		seenPools[binding.Pool] = true
		for _, address := range addresses {
			candidate := binding
			candidate.Address = address
			rewritten = append(rewritten, candidate)
		}
	}
	return rewritten
}

func parseGatewayAddressMap(raw string) (map[string]string, error) {
	configured := map[string]string{}
	if err := json.Unmarshal([]byte(raw), &configured); err != nil || len(configured) > 64 {
		return nil, errors.New("EDGE_GATEWAY_ADDRESS_MAP must be an object with at most 64 IP address pairs")
	}
	addresses := make(map[string]string, len(configured))
	localAddresses := map[string]bool{}
	for advertisedRaw, localRaw := range configured {
		advertised, local := net.ParseIP(advertisedRaw), net.ParseIP(localRaw)
		if advertised == nil || local == nil || advertised.IsUnspecified() || local.IsUnspecified() ||
			(!local.IsPrivate() && !advertised.Equal(local)) {
			return nil, errors.New("EDGE_GATEWAY_ADDRESS_MAP local IP must be private or exactly match its advertised IP")
		}
		if (advertised.To4() == nil) != (local.To4() == nil) {
			return nil, errors.New("EDGE_GATEWAY_ADDRESS_MAP address pairs must use the same IP family")
		}
		canonicalLocal := local.String()
		if localAddresses[canonicalLocal] {
			return nil, errors.New("EDGE_GATEWAY_ADDRESS_MAP local addresses must be unique")
		}
		localAddresses[canonicalLocal] = true
		addresses[advertised.String()] = canonicalLocal
	}
	return addresses, nil
}

func rewriteGatewayAddressMap(bindings []gatewayBinding, addresses map[string]string) []gatewayBinding {
	if len(addresses) == 0 {
		return bindings
	}
	rewritten := make([]gatewayBinding, len(bindings))
	copy(rewritten, bindings)
	for index := range rewritten {
		advertised := net.ParseIP(rewritten[index].Address)
		if advertised == nil {
			continue
		}
		if local, configured := addresses[advertised.String()]; configured {
			rewritten[index].Address = local
		}
	}
	return rewritten
}

func validateGatewayAddressMapCoverage(bindings []gatewayBinding, addresses map[string]string, required bool) error {
	if !required {
		return nil
	}
	for _, binding := range bindings {
		advertised := net.ParseIP(binding.Address)
		if advertised == nil || addresses[advertised.String()] == "" {
			return fmt.Errorf("EDGE_GATEWAY_ADDRESS_MAP has no local address for advertised service address %q", binding.Address)
		}
	}
	return nil
}

func rewriteGatewayBindingsJSON(raw string, addresses map[string]string, required bool) (string, error) {
	if len(addresses) == 0 && !required {
		return raw, nil
	}
	var bindings []gatewayBinding
	if len(raw) > 64<<10 || json.Unmarshal([]byte(raw), &bindings) != nil || len(bindings) > 32 {
		return "", errors.New("invalid gateway bindings")
	}
	if err := validateGatewayAddressMapCoverage(bindings, addresses, required); err != nil {
		return "", err
	}
	rewritten, err := json.Marshal(rewriteGatewayAddressMap(bindings, addresses))
	if err != nil {
		return "", err
	}
	return string(rewritten), nil
}

func rewriteGatewayTargets(bindings []gatewayBinding, targets map[string]cellTarget) {
	for bindingIndex := range bindings {
		for cellIndex := range bindings[bindingIndex].Cells {
			cell := &bindings[bindingIndex].Cells[cellIndex]
			target, configured := targets[cell.Name]
			if !configured {
				continue
			}
			cell.HTTP, cell.HTTPS = target.HTTP, target.HTTPS
		}
	}
}

func (c *client) gatewayActiveRevision(sequence uint64) uint64 {
	if c.gatewayRevision > sequence {
		return c.gatewayRevision
	}
	return sequence
}

func (c *client) full() error {
	var response struct {
		Encoded, Checksum, Signature, Public, DeliverySignature string
		Sequence                                                uint64
		ExpiresAt                                               int64
	}
	var raw map[string]json.RawMessage
	if err := c.requestLimit("GET", "/edge/v1/config/full", nil, &raw, true, 96<<20); err != nil {
		return err
	}
	json.Unmarshal(raw["encoded_snapshot"], &response.Encoded)
	json.Unmarshal(raw["checksum"], &response.Checksum)
	json.Unmarshal(raw["signature"], &response.Signature)
	json.Unmarshal(raw["signing_public_key"], &response.Public)
	json.Unmarshal(raw["sequence"], &response.Sequence)
	json.Unmarshal(raw["expires_at"], &response.ExpiresAt)
	json.Unmarshal(raw["delivery_signature"], &response.DeliverySignature)
	payload, err := c.verifySigned(response.Encoded, response.Checksum, response.Signature, snapshotDeliveryScope, response.Sequence, response.ExpiresAt, response.DeliverySignature)
	if err != nil {
		return err
	}
	reader, err := gzip.NewReader(bytes.NewReader(payload))
	if err != nil {
		return err
	}
	payload, err = io.ReadAll(io.LimitReader(reader, (64<<20)+1))
	closeErr := reader.Close()
	if err != nil {
		return err
	}
	if closeErr != nil {
		return closeErr
	}
	if len(payload) > 64<<20 {
		return errors.New("full snapshot exceeds the 64 MiB activation bound")
	}
	var snapshot struct {
		SchemaVersion int    `json:"schema_version"`
		Minimum       string `json:"minimum_agent_version"`
		Maximum       string `json:"maximum_agent_version"`
		Artifacts     []struct {
			Sequence uint64          `json:"sequence"`
			DomainID *uint64         `json:"domain_id"`
			Kind     string          `json:"kind"`
			Payload  json.RawMessage `json:"payload"`
		} `json:"artifacts"`
	}
	if err := json.Unmarshal(payload, &snapshot); err != nil {
		return err
	}
	if snapshot.SchemaVersion != 1 || !compatible(snapshot.Minimum, snapshot.Maximum) {
		return errors.New("full snapshot is incompatible")
	}
	var prepared []preparedArtifact
	var rejections []rejection
	var last uint64
	for _, a := range snapshot.Artifacts {
		if a.Sequence > last {
			last = a.Sequence
		}
		if a.DomainID == nil || a.Kind == "tombstone" {
			continue
		}
		key := strconv.FormatUint(*a.DomainID, 10)
		// One domain that cannot compile must not stop a new PoP from serving
		// every other domain.
		if _, _, err := compileRuntime(state{Sequence: a.Sequence, Domains: map[string]json.RawMessage{key: a.Payload}}, nil); err != nil {
			logger.Warn("snapshot artifact rejected; the domain is skipped", "event", "runtime_candidate_rejected", "edge_id", c.id.EdgeID, "revision_id", a.Sequence, "error_code", reasonCandidateValidation)
			rejections = append(rejections, rejection{Sequence: a.Sequence, Reason: reasonCandidateValidation, Details: err.Error()})
			continue
		}
		prepared = append(prepared, preparedArtifact{Sequence: a.Sequence, Kind: "domain", DomainKey: key, Payload: a.Payload})
	}
	if last != response.Sequence {
		return errors.New("full snapshot sequence mismatch")
	}
	next := state{Sequence: last, Domains: map[string]json.RawMessage{}}
	if len(prepared) == 0 {
		// An empty snapshot still activates the bootstrap generation.
		if err := c.activate(next); err != nil {
			return err
		}
	} else {
		applied, more, err := c.applyArtifacts(state{Domains: map[string]json.RawMessage{}}, prepared, last)
		if err != nil {
			return err
		}
		next = applied
		rejections = append(rejections, more...)
	}
	sortRejections(rejections)
	for _, item := range rejections {
		c.queueAck(ack{Sequence: item.Sequence, Rejected: true, Reason: item.Reason, Details: item.Details})
	}
	c.queueAck(ack{Sequence: next.Sequence})
	return c.flushAcks()
}

func (c *client) activate(s state) error {
	if s.Domains == nil || len(s.Domains) > 100000 {
		return errors.New("invalid domain count")
	}
	keys, err := c.certificateKeys(s)
	if err != nil {
		return err
	}
	if err := c.activateWithKeys(s, keys); err != nil {
		return err
	}
	c.pruneCertificateKeys(keys)
	return nil
}

func (c *client) activateWithKeys(s state, keys map[string]string) error {
	logger.Info("runtime generation activation started", "event", "runtime_generation_activation_started", "edge_id", c.id.EdgeID, "revision_id", s.Sequence)
	manifest, err := replaceGeneration(c.runtimeDir, c.gatewayActiveRevision(s.Sequence), func(candidate, generationID string) error {
		runtime, pools, err := compileRuntime(s, keys)
		if err != nil {
			return candidateError{err}
		}
		applyOriginPolicy(runtime, c.originPolicy)
		for name := range pools {
			if !validPoolName(name) {
				return errors.New("invalid runtime pool name")
			}
		}
		// A generation always holds at least this small summary, so an empty PoP still has a
		// verifiable, publishable generation.
		if err := atomicJSON(filepath.Join(candidate, "summary.json"), map[string]any{
			"schema_version": 1, "generation_id": generationID, "sequence": s.Sequence, "domain_count": len(s.Domains),
		}); err != nil {
			return err
		}
		if err := c.writeCellRuntimesAt(candidate, s.Sequence, pools); err != nil {
			return err
		}
		if c.gatewayBindings != "" {
			gateway, err := compileGateway(c.gatewayActiveRevision(s.Sequence), pools, c.gatewayBindings)
			if err != nil {
				return err
			}
			gateway["generation_id"] = generationID
			if err := atomicJSON(filepath.Join(candidate, "gateway.json"), gateway); err != nil {
				return err
			}
		}
		return nil
	})
	if err != nil {
		return err
	}
	// The compiled runtime is published; now the durable state follows it. A crash in between
	// leaves the state behind the runtime, and the agent catches up from its older sequence.
	if _, err := c.persistState(s); err != nil {
		return err
	}
	if c.lastBackup.IsZero() || time.Since(c.lastBackup) >= backupInterval {
		if err := c.saveBackup(s); err != nil {
			return err
		}
		c.lastBackup = time.Now()
	}
	c.derivedEnsured = true
	logger.Info("runtime generation activation succeeded", "event", "runtime_generation_activation_succeeded", "edge_id", c.id.EdgeID, "generation_id", manifest.GenerationID, "revision_id", manifest.Revision)
	return nil
}

func (c *client) writeCellRuntimesAt(directory string, sequence uint64, pools map[string]map[string]any) error {
	for cellName, poolName := range c.resolvedCellAssignments(pools) {
		runtime := pools[cellName]
		if runtime == nil {
			runtime = pools[poolName]
		}
		if runtime == nil {
			runtime = map[string]any{"schema_version": 1, "sequence": sequence, "hosts": map[string]any{}, "certificates": map[string]any{}}
		}
		pools[cellName] = runtime
		if err := c.writeCellRuntime(directory, cellName, sequence, runtime); err != nil {
			return err
		}
	}
	return nil
}

// writeCellRuntime writes one cell's runtime file and its stamp. The stamp is the cell's content
// identity: a digest of the runtime with its sequence and identity blanked, so it changes only when
// what the cell serves changes. The file carries that identity as its generation_id, and the
// sequence at which the content last changed. When the previous generation holds the same content,
// its file is hardlinked instead of written again, so a change confined to one pool's domains
// rewrites only the cells that serve that pool, and the other cells do not even reload.
func (c *client) writeCellRuntime(directory, cellName string, sequence uint64, runtime map[string]any) error {
	delete(runtime, "generation_id")
	runtime["sequence"] = uint64(0)
	base, err := json.Marshal(runtime)
	if err != nil {
		return err
	}
	identity := digest(base)
	file := filepath.Join(directory, cellName+".json")
	if directory != c.runtimeDir {
		previous := filepath.Join(c.runtimeDir, "current", cellName+".json")
		if stamp, err := os.ReadFile(runtimeStampPath(previous)); err == nil && strings.TrimSpace(string(stamp)) == identity {
			if os.Link(previous, file) == nil && os.Link(runtimeStampPath(previous), runtimeStampPath(file)) == nil {
				var carried struct {
					Sequence uint64 `json:"sequence"`
				}
				if body, err := os.ReadFile(file); err == nil && json.Unmarshal(body, &carried) == nil {
					runtime["sequence"], runtime["generation_id"] = carried.Sequence, identity
				}
				return nil
			}
			_ = os.Remove(file)
			_ = os.Remove(runtimeStampPath(file))
		}
	}
	runtime["generation_id"], runtime["sequence"] = identity, sequence
	body, err := json.Marshal(runtime)
	if err != nil {
		return err
	}
	if err := writeAtomic(file, body); err != nil {
		return err
	}
	return writeAtomic(runtimeStampPath(file), []byte(identity+"\n"))
}

func (c *client) resolvedCellAssignments(pools map[string]map[string]any) map[string]string {
	resolved := make(map[string]string, len(c.cellAssignments))
	assigned := map[string]bool{}
	emptyCells := []string{}
	for cellName, poolName := range c.cellAssignments {
		resolved[cellName] = poolName
		if poolName == "" {
			emptyCells = append(emptyCells, cellName)
		} else {
			assigned[poolName] = true
		}
	}
	unassignedPools := []string{}
	for poolName := range pools {
		if !assigned[poolName] && !validCellName(poolName) {
			unassignedPools = append(unassignedPools, poolName)
		}
	}
	sort.Strings(emptyCells)
	sort.Strings(unassignedPools)
	for index, poolName := range unassignedPools {
		if index >= len(emptyCells) {
			break
		}
		resolved[emptyCells[index]] = poolName
	}
	return resolved
}

func validCellName(name string) bool {
	if len(name) != 7 || !strings.HasPrefix(name, "cell-") {
		return false
	}
	slot, err := strconv.Atoi(name[5:])
	return err == nil && slot >= 1 && slot <= 32 && fmt.Sprintf("cell-%02d", slot) == name
}

func compileRuntime(s state, keys map[string]string) (map[string]any, map[string]map[string]any, error) {
	hosts := map[string]any{}
	poolHosts := map[string]map[string]any{}
	certificates := map[string]any{}
	unassigned := map[string]bool{}
	poolCertificates := map[string]map[string]any{}
	cellHosts := map[string]map[string]any{}
	cellCertificates := map[string]map[string]any{}
	combinedLists := map[string]any{}
	poolLists := map[string]map[string]any{}
	cellLists := map[string]map[string]any{}
	cellListRanges := map[string]int{}
	for _, raw := range s.Domains {
		var domain struct {
			SchemaVersion int            `json:"schema_version"`
			Domain        string         `json:"domain"`
			DomainID      uint64         `json:"domain_id"`
			Revision      uint64         `json:"revision"`
			Settings      map[string]any `json:"settings"`
			Cache         map[string]any `json:"cache"`
			Compression   map[string]any `json:"compression"`
			Security      map[string]any `json:"security"`
			WAF           map[string]any `json:"waf"`
			SafeUpload    map[string]any `json:"safe_upload"`
			Rules         map[string]any `json:"rules"`
			TLS           map[string]any `json:"tls"`
			Pools         []string       `json:"pools"`
			Cells         []string       `json:"cells"`
			Hostnames     []struct {
				Hostname         string         `json:"hostname"`
				Origin           map[string]any `json:"origin"`
				TLSCertificateID string         `json:"tls_certificate_id"`
			} `json:"hostnames"`
		}
		if err := json.Unmarshal(raw, &domain); err != nil {
			return nil, nil, err
		}
		if domain.SchemaVersion != 1 || domain.Domain == "" || len(domain.Hostnames) > 10000 {
			return nil, nil, errors.New("invalid runtime domain")
		}
		if domain.Settings == nil {
			domain.Settings = map[string]any{}
		}
		if domain.Cache == nil {
			domain.Cache = map[string]any{}
		}
		if domain.Security == nil {
			domain.Security = map[string]any{}
		}
		if domain.Compression == nil {
			domain.Compression = map[string]any{}
		}
		if domain.WAF == nil {
			domain.WAF = map[string]any{}
		}
		// A snapshot without request rules carries no rules.
		if domain.Rules == nil {
			domain.Rules = map[string]any{}
		}
		if err := validateRequestRules(domain.Rules); err != nil {
			return nil, nil, err
		}
		// Lists are carried once per domain beside the hosts, not copied into every hostname of the domain.
		domainLists := domain.Security["ip_lists"]
		delete(domain.Security, "ip_lists")
		listRanges, err := validateIPLists(domainLists)
		if err != nil {
			return nil, nil, err
		}
		if listRanges > 0 {
			combinedLists[strconv.FormatUint(domain.DomainID, 10)] = domainLists
		}
		if domain.TLS == nil {
			domain.TLS = map[string]any{}
		}
		tlsReference := map[string]any{"mode": domain.TLS["mode"]}
		var certificateID string
		if certificateList, ok := domain.TLS["certificates"].([]any); ok {
			if len(certificateList) > 100 {
				return nil, nil, errors.New("too many runtime certificates for domain")
			}
			for _, item := range certificateList {
				certificate, ok := item.(map[string]any)
				if !ok {
					return nil, nil, errors.New("invalid runtime certificate")
				}
				id, _ := certificate["id"].(string)
				if id == "" || certificate["certificate_pem"] == nil {
					return nil, nil, errors.New("invalid runtime certificate")
				}
				key, available := keys[id]
				if !available {
					unassigned[id] = true
					continue
				}
				certificate["private_key_pem"] = key
				certificates[id] = certificate
			}
		}
		if certificate, ok := domain.TLS["certificate"].(map[string]any); ok && certificate != nil {
			certificateID, _ = certificate["id"].(string)
			if certificateID == "" || certificate["certificate_pem"] == nil {
				return nil, nil, errors.New("invalid runtime certificate")
			}
			if key, available := keys[certificateID]; available {
				certificate["private_key_pem"] = key
				certificates[certificateID] = certificate
				tlsReference["certificate_id"] = certificateID
			} else {
				unassigned[certificateID] = true
				certificateID = ""
			}
		}
		for _, host := range domain.Hostnames {
			name := strings.ToLower(strings.TrimSuffix(host.Hostname, "."))
			if name == "" || host.Origin["host"] == nil || hosts[name] != nil {
				return nil, nil, errors.New("invalid or duplicate runtime hostname")
			}
			hostTLS := map[string]any{"mode": domain.TLS["mode"]}
			hostCertificateID := host.TLSCertificateID
			if hostCertificateID == "" {
				hostCertificateID = certificateID
			}
			if hostCertificateID != "" && unassigned[hostCertificateID] {
				hostCertificateID = ""
			}
			if hostCertificateID != "" {
				if certificates[hostCertificateID] == nil {
					return nil, nil, errors.New("runtime hostname references an unavailable certificate")
				}
				hostTLS["certificate_id"] = hostCertificateID
			}
			compiled := map[string]any{"domain": domain.Domain, "domain_id": domain.DomainID, "revision": domain.Revision, "settings": domain.Settings, "cache": domain.Cache, "compression": domain.Compression, "security": domain.Security, "waf": domain.WAF, "rules": domain.Rules, "tls": hostTLS, "origin": host.Origin}
			if domain.SafeUpload != nil {
				compiled["safe_upload"] = domain.SafeUpload
			}
			hosts[name] = compiled
			for _, cell := range domain.Cells {
				if !validCellName(cell) {
					return nil, nil, errors.New("invalid runtime cell name")
				}
				if cellHosts[cell] == nil {
					cellHosts[cell] = map[string]any{}
					cellCertificates[cell] = map[string]any{}
				}
				if cellHosts[cell][name] != nil {
					return nil, nil, errors.New("duplicate runtime cell hostname")
				}
				cellHosts[cell][name] = compiled
				if listRanges > 0 && cellLists[cell][strconv.FormatUint(domain.DomainID, 10)] == nil {
					if cellLists[cell] == nil {
						cellLists[cell] = map[string]any{}
					}
					cellLists[cell][strconv.FormatUint(domain.DomainID, 10)] = domainLists
					cellListRanges[cell] += listRanges
					if cellListRanges[cell] > maximumIPListRangesPerCell {
						return nil, nil, errors.New("ip lists exceed the cell budget")
					}
				}
				if hostCertificateID != "" {
					cellCertificates[cell][hostCertificateID] = certificates[hostCertificateID]
				}
			}
			for _, pool := range domain.Pools {
				if !validPoolName(pool) {
					return nil, nil, errors.New("invalid runtime pool name")
				}
				if len(domain.Cells) > 0 {
					continue
				}
				if listRanges > 0 {
					if poolLists[pool] == nil {
						poolLists[pool] = map[string]any{}
					}
					poolLists[pool][strconv.FormatUint(domain.DomainID, 10)] = domainLists
				}
				if poolHosts[pool] == nil {
					poolHosts[pool] = map[string]any{}
					poolCertificates[pool] = map[string]any{}
				}
				if poolHosts[pool][name] != nil {
					return nil, nil, errors.New("duplicate runtime pool hostname")
				}
				poolHosts[pool][name] = compiled
				if hostCertificateID != "" {
					poolCertificates[pool][hostCertificateID] = certificates[hostCertificateID]
				}
			}
		}
	}
	pools := map[string]map[string]any{}
	for name, assigned := range poolHosts {
		pools[name] = map[string]any{"schema_version": 1, "sequence": s.Sequence, "hosts": assigned, "certificates": poolCertificates[name], "ip_lists": orEmpty(poolLists[name])}
	}
	for name, assigned := range cellHosts {
		pools[name] = map[string]any{"schema_version": 1, "sequence": s.Sequence, "hosts": assigned, "certificates": cellCertificates[name], "ip_lists": orEmpty(cellLists[name])}
	}
	combined := map[string]any{"schema_version": 1, "sequence": s.Sequence, "hosts": hosts, "certificates": certificates, "ip_lists": combinedLists}
	documents := []map[string]any{combined}
	for _, document := range pools {
		documents = append(documents, document)
	}
	for _, document := range documents {
		encoded, err := json.Marshal(document["ip_lists"])
		if err != nil {
			return nil, nil, err
		}
		checksum := sha256.Sum256(encoded)
		document["dataset_versions"] = map[string]string{"ip_lists": hex.EncodeToString(checksum[:])}
	}
	return combined, pools, nil
}

func orEmpty(in map[string]any) map[string]any {
	if in == nil {
		return map[string]any{}
	}
	return in
}

func validPoolName(name string) bool {
	if name == "" || len(name) > 100 {
		return false
	}
	for _, character := range name {
		if !(character >= 'a' && character <= 'z' || character >= 'A' && character <= 'Z' || character >= '0' && character <= '9' || character == '-' || character == '_') {
			return false
		}
	}
	return true
}

type gatewayBinding struct {
	Address string `json:"address"`
	Pool    string `json:"pool"`
	HTTP    string `json:"http"`
	HTTPS   string `json:"https"`
	Cells   []struct {
		Name  string `json:"name"`
		HTTP  string `json:"http"`
		HTTPS string `json:"https"`
	} `json:"cells"`
}

type cellTarget struct {
	HTTP  string `json:"http"`
	HTTPS string `json:"https"`
}

func validGatewayEndpoint(endpoint string) bool {
	host, port, err := net.SplitHostPort(endpoint)
	value, conversionError := strconv.Atoi(port)
	return err == nil && conversionError == nil && value >= 1 && value <= 65535 &&
		(net.ParseIP(host) != nil || validPoolName(host))
}

func compileGateway(sequence uint64, pools map[string]map[string]any, raw string) (map[string]any, error) {
	var bindings []gatewayBinding
	if len(raw) > 64<<10 || json.Unmarshal([]byte(raw), &bindings) != nil || len(bindings) > 32 {
		return nil, errors.New("invalid gateway bindings")
	}
	listenerSet := map[string]bool{}
	routes := []map[string]any{}
	routeSet := map[string]bool{}
	for _, binding := range bindings {
		address := net.ParseIP(binding.Address)
		poolRuntime := pools[binding.Pool]
		hosts, _ := poolRuntime["hosts"].(map[string]any)
		if address == nil || !validPoolName(binding.Pool) || len(binding.Cells) > 32 {
			return nil, errors.New("invalid gateway binding")
		}
		targets := []struct {
			name, http, https string
			hosts             map[string]any
		}{}
		if len(binding.Cells) == 0 {
			if hosts == nil || binding.HTTP == "" || binding.HTTPS == "" {
				return nil, errors.New("invalid gateway binding")
			}
			targets = append(targets, struct {
				name, http, https string
				hosts             map[string]any
			}{binding.Pool, binding.HTTP, binding.HTTPS, hosts})
		} else {
			for _, cell := range binding.Cells {
				cellHosts, _ := pools[cell.Name]["hosts"].(map[string]any)
				if !validCellName(cell.Name) || cellHosts == nil {
					return nil, errors.New("invalid gateway cell binding")
				}
				targets = append(targets, struct {
					name, http, https string
					hosts             map[string]any
				}{cell.Name, cell.HTTP, cell.HTTPS, cellHosts})
			}
		}
		for _, target := range targets {
			for _, endpoint := range []string{target.http, target.https} {
				if !validGatewayEndpoint(endpoint) {
					return nil, errors.New("invalid gateway target")
				}
			}
		}
		listenerSet[net.JoinHostPort(address.String(), "80")] = true
		listenerSet[net.JoinHostPort(address.String(), "443")] = true
		for _, target := range targets {
			names := make([]string, 0, len(target.hosts))
			for name := range target.hosts {
				names = append(names, name)
			}
			sort.Strings(names)
			for _, name := range names {
				key := address.String() + "|" + name
				if routeSet[key] {
					return nil, errors.New("duplicate gateway address and hostname")
				}
				routeSet[key] = true
				routes = append(routes, map[string]any{
					"address": address.String(), "hostname": name, "http": target.http, "https": target.https, "cell": target.name,
					"tls_handshakes_per_second": tlsHandshakeBudget(target.hosts[name]),
				})
			}
		}
	}
	listeners := make([]string, 0, len(listenerSet))
	for listener := range listenerSet {
		listeners = append(listeners, listener)
	}
	sort.Strings(listeners)
	return map[string]any{"schema_version": 1, "revision": sequence, "listeners": listeners, "routes": routes}, nil
}

// tlsHandshakeBudget is the host's per-client TLS handshake budget per second, from its security
// limits. The gateway enforces it per client prefix.
func tlsHandshakeBudget(host any) int {
	entry, _ := host.(map[string]any)
	security, _ := entry["security"].(map[string]any)
	limits, _ := security["limits"].(map[string]any)
	if value, ok := limits["tls_handshakes_per_second"].(float64); ok && value >= 1 && value <= 1000 {
		return int(value)
	}
	return defaultTLSHandshakeBudget
}

const defaultTLSHandshakeBudget = 50

// expectedCellIdentity is the identity a cell should have loaded: the stamp of its file in the
// current generation, or the generation's own identity when the cell has no file there.
func (c *client) expectedCellIdentity(cell map[string]any, generation string) string {
	name, _ := cell["name"].(string)
	if !validCellName(name) {
		return generation
	}
	if stamp, err := os.ReadFile(runtimeStampPath(filepath.Join(c.runtimeDir, "current", name+".json"))); err == nil {
		if identity := strings.TrimSpace(string(stamp)); identity != "" {
			return identity
		}
	}
	return generation
}

func (c *client) heartbeat(sequence uint64) error {
	c.syncUsage()
	cells, failures, security := c.runtimeStatus()
	// Only entries whose total changed are sent. Every domain with a change gets a slot before any domain gets a second one, and the
	// domains reported longest ago come first, so a cell with more noisy domains than one heartbeat holds is covered over several.
	security, _ = fairSecurityEvents(c.pendingSecurityEvents(security), maximumSecurityEntries, c.reportedSecurityAt)
	listenerReady := false
	expectedGeneration := ""
	if manifest, err := readGenerationPointer(c.runtimeDir, "current"); err == nil {
		expectedGeneration = manifest.GenerationID
	}
	mismatchedGenerations := map[string]int{}
	for _, cell := range cells {
		capacity, _ := cell["capacity"].(map[string]any)
		generation, _ := capacity["active_generation"].(string)
		// A cell's identity is its content digest, which stays the same across generations that do not
		// change what it serves, so each cell is compared with its own expected identity.
		expected := c.expectedCellIdentity(cell, expectedGeneration)
		if cell["status"] == "ready" && (expected == "" || generation == expected) {
			listenerReady = true
		} else if expected != "" && generation != expected {
			if generation == "" {
				generation = "unknown"
			}
			mismatchedGenerations[generation]++
		}
	}
	if report := c.generationMismatches.observe(time.Now(), expectedGeneration, mismatchedGenerations); report != nil {
		logger.Warn("runtime readers have not converged on the active generation", "event", "runtime_reader_generation_mismatch", "edge_id", c.id.EdgeID, "expected_generation_id", expectedGeneration, "mismatched_readers", report.total, "loaded_generation_counts", report.counts, "suppressed_heartbeats", report.suppressed)
	}
	gateway := c.gatewayStatus()
	if c.gatewayStatusURL != "" {
		listenerReady = gateway["ready"] == true && gateway["active_revision"] == c.gatewayActiveRevision(sequence) && (expectedGeneration == "" || gateway["active_generation"] == expectedGeneration)
	}
	payload := map[string]any{
		"agent_version": version, "listener_ready": listenerReady, "active_sequence": sequence,
		"active_generation": expectedGeneration, "cells": cells, "passive_origins": failures, "noisy_domains": security, "gateway": gateway,
		"origin_probe_worker": c.originProbeStatus(),
	}
	if len(c.offenders) > 0 {
		payload["client_offenders"] = c.offenders
	}
	if len(c.longRate) > 0 {
		payload["long_rate"] = c.longRate
	}
	if c.uploadScanner != nil {
		payload["upload_scanner"] = c.uploadScanner
	}
	if versions := runtimeVersions(); len(versions) == 4 {
		payload["runtime_versions"] = versions
	}
	if c.controlRoute.Checksum != "" {
		payload["control_addresses_checksum"] = c.controlRoute.Checksum
	}
	if c.dnsReport != nil {
		payload["dns"] = c.dnsReport
	}
	if _, notAfter, err := c.identityValidity(); err == nil {
		payload["identity_expires_at"] = notAfter.Unix()
	}
	if err := c.request("POST", "/edge/v1/heartbeat", payload, &map[string]any{}, true); err != nil {
		return err
	}
	c.markSecurityReported(security)
	return nil
}

func (tracker *generationMismatchTracker) observe(now time.Time, expected string, counts map[string]int) *generationMismatchReport {
	if expected == "" || len(counts) == 0 {
		*tracker = generationMismatchTracker{}
		return nil
	}
	keys := make([]string, 0, len(counts))
	for generation := range counts {
		keys = append(keys, generation)
	}
	sort.Strings(keys)
	var signature strings.Builder
	signature.WriteString(expected)
	total := 0
	for _, generation := range keys {
		count := counts[generation]
		total += count
		fmt.Fprintf(&signature, "|%s=%d", generation, count)
	}
	if signature.String() != tracker.signature {
		tracker.signature = signature.String()
		tracker.since = now
		tracker.lastLog = time.Time{}
		tracker.suppressed = 0
		return nil
	}
	if now.Sub(tracker.since) < generationMismatchGrace || (!tracker.lastLog.IsZero() && now.Sub(tracker.lastLog) < generationMismatchLogInterval) {
		tracker.suppressed++
		return nil
	}
	reportCounts := make(map[string]int, len(counts))
	for generation, count := range counts {
		reportCounts[generation] = count
	}
	report := &generationMismatchReport{counts: reportCounts, total: total, suppressed: tracker.suppressed}
	tracker.lastLog = now
	tracker.suppressed = 0
	return report
}

func (c *client) gatewayStatus() map[string]any {
	status := map[string]any{"ready": false}
	if c.gatewayStatusURL == "" {
		return status
	}
	request, err := http.NewRequest("GET", c.gatewayStatusURL, nil)
	if err != nil {
		return status
	}
	response, err := c.http.Do(request)
	if err != nil {
		return status
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return status
	}
	body, err := io.ReadAll(io.LimitReader(response.Body, (64<<10)+1))
	if err != nil || len(body) > 64<<10 {
		return status
	}
	c.reportTLSFailures(string(body))
	names := map[string]string{
		"cdnfoundry_gateway_ready": "ready", "cdnfoundry_gateway_active_revision": "active_revision",
		"cdnfoundry_gateway_routes": "routes", "cdnfoundry_gateway_listeners": "listeners",
		"cdnfoundry_gateway_connections_active":         "connections_active",
		"cdnfoundry_gateway_connections_accepted_total": "connections_accepted",
		"cdnfoundry_gateway_connections_rejected_total": "connections_rejected",
		"cdnfoundry_gateway_errors_total":               "errors",
		"cdnfoundry_gateway_activations_total":          "activations",
		"cdnfoundry_gateway_candidate_rejections_total": "candidate_rejections",
	}
	for _, line := range strings.Split(string(body), "\n") {
		if strings.HasPrefix(line, "cdnfoundry_gateway_generation_info{generation_id=\"") {
			value := strings.TrimPrefix(line, "cdnfoundry_gateway_generation_info{generation_id=\"")
			if end := strings.Index(value, "\""); end > 0 && end <= 64 {
				status["active_generation"] = value[:end]
			}
			continue
		}
		fields := strings.Fields(line)
		key := names[first(fields...)]
		if len(fields) != 2 || key == "" {
			continue
		}
		value, err := strconv.ParseUint(fields[1], 10, 64)
		if err != nil {
			continue
		}
		if key == "ready" {
			status[key] = value == 1
		} else {
			status[key] = value
		}
	}
	return status
}

func (c *client) runtimeStatus() ([]map[string]any, []map[string]any, []map[string]any) {
	sampledAt := time.Now()
	c.probeHeadroomAt = time.Time{}
	cellsWithHeadroom := 0
	cells := []map[string]any{}
	failures := []map[string]any{}
	security := []map[string]any{}
	controls, _ := c.loadCellControls()
	emergencyControls, _ := c.loadEmergencyControls()
	c.refreshChallengeKeys()
	c.refreshRateMitigations()
	c.longRate = c.longRate[:0]
	c.offenders = c.offenders[:0]
	c.uploadScanner = nil
	for _, endpoint := range c.statusURLs {
		decoded, ok := c.runtimeEndpointStatus(endpoint)
		if !ok {
			continue
		}
		if decoded.ProbeHeadroom {
			cellsWithHeadroom++
		}
		if restored, reported := decoded.Cell["purges_restored"].(bool); reported && !restored {
			c.restorePurges(endpoint)
		}
		if restored, reported := decoded.Cell["overlays_restored"].(bool); reported && !restored {
			c.restoreOverlays(endpoint)
		}
		c.pushChallengeKeys(endpoint, decoded.Cell["challenge_keys_version"])
		c.pushRateMitigations(endpoint, decoded.Cell["rate_mitigations_version"])
		cellName, _ := decoded.Cell["name"].(string)
		c.collectLongRate(cellName, decoded.Cell["long_rate"])
		c.collectOffenders(cellName, decoded.Cell["client_offenders"])
		if report, ok := decoded.Cell["upload_scanner"].(map[string]any); ok {
			c.uploadScanner = worseScannerReport(c.uploadScanner, report)
		}
		if decoded.Cell != nil && len(cells) < 32 {
			name, _ := decoded.Cell["name"].(string)
			if desiredDrained, configured := controls[name]; configured {
				status, _ := decoded.Cell["status"].(string)
				if (desiredDrained && status != "drained") || (!desiredDrained && status == "drained") {
					action := "undrain"
					if desiredDrained {
						action = "drain"
					}
					restoreKey := sha256.Sum256([]byte(name + "|" + action))
					_ = c.controlCell(endpoint, "restore-"+hex.EncodeToString(restoreKey[:16]), action)
				}
			}
			if emergency, configured := emergencyControls[name]; configured {
				active := emergency.Active
				if emergency.ExpiresAt != nil && *emergency.ExpiresAt <= time.Now().Unix() {
					active = false
				}
				restoreKey := sha256.Sum256([]byte(name + "|emergency|" + strconv.FormatBool(active) + "|" + strings.Join(emergency.Actions, ",")))
				_ = c.control(endpoint, map[string]any{
					"task_id": "restore-" + hex.EncodeToString(restoreKey[:16]), "action": "emergency_mode",
					"active": active, "actions": emergency.Actions, "expires_at": emergency.ExpiresAt,
				})
				if !active {
					_ = c.saveEmergencyControl(name, emergencyControl{})
				}
			}
			cells = append(cells, decoded.Cell)
		}
		for _, failure := range decoded.Data {
			if len(failures) >= 100 {
				return cells, failures, mergeSecurityEvents(security)
			}
			failures = append(failures, failure)
		}
		// Every cell's events are kept here; heartbeat chooses fairly among those that changed.
		security = append(security, decoded.Security...)
	}
	if cellsWithHeadroom > 0 && cellsWithHeadroom == len(c.statusURLs) {
		c.probeHeadroomAt = sampledAt
	}
	return cells, failures, mergeSecurityEvents(security)
}

// The cells of a host share one scanner, so one report describes it: a cell that cannot reach it wins over one that can,
// and between two that can, the older signature database wins.
func worseScannerReport(current, next map[string]any) map[string]any {
	if current == nil {
		return next
	}
	if current["ready"] != true {
		return current
	}
	if next["ready"] != true {
		return next
	}
	currentAt, _ := current["signatures_at"].(float64)
	nextAt, _ := next["signatures_at"].(float64)
	if nextAt < currentAt {
		return next
	}
	return current
}

func (c *client) cellStatus(endpoint string) (map[string]any, bool) {
	decoded, ok := c.runtimeEndpointStatus(endpoint)
	return decoded.Cell, ok && decoded.Cell != nil
}

type runtimeEndpointResponse struct {
	Data          []map[string]any `json:"data"`
	Security      []map[string]any `json:"security"`
	Cell          map[string]any   `json:"cell"`
	ProbeHeadroom bool             `json:"probe_headroom"`
}

func (c *client) runtimeEndpointStatus(endpoint string) (runtimeEndpointResponse, bool) {
	var decoded runtimeEndpointResponse
	req, err := http.NewRequest("GET", endpoint, nil)
	if err != nil {
		return decoded, false
	}
	req.Header.Set("X-Edge-Status-Token", c.statusToken)
	response, err := c.http.Do(req)
	if err != nil {
		return decoded, false
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK || json.NewDecoder(io.LimitReader(response.Body, 1<<20)).Decode(&decoded) != nil {
		return decoded, false
	}
	return decoded, true
}
func (c *client) queueAck(a ack) {
	var q []ack
	p := filepath.Join(c.dir, "acks.json")
	if b, e := os.ReadFile(p); e == nil {
		_ = json.Unmarshal(b, &q)
	}
	if len(q) >= 1000 {
		q = q[len(q)-999:]
	}
	q = append(q, a)
	_ = atomicJSON(p, q)
}
func (c *client) flushAcks() error {
	p := filepath.Join(c.dir, "acks.json")
	b, e := os.ReadFile(p)
	if errors.Is(e, os.ErrNotExist) {
		return nil
	}
	if e != nil {
		return e
	}
	var q []ack
	if json.Unmarshal(b, &q) != nil {
		return errors.New("invalid ack buffer")
	}
	for i, a := range q {
		path := "/edge/v1/config/applied"
		body := map[string]any{"sequence": a.Sequence}
		if a.Rejected {
			path = "/edge/v1/config/rejected"
			body = map[string]any{"sequence": a.Sequence, "reason": a.Reason, "details": a.Details}
		}
		if e = c.request("POST", path, body, &map[string]any{}, true); e != nil {
			// An acknowledgement the control plane refuses for good must not
			// hold back every later one.
			var status *httpStatusError
			if errors.As(e, &status) && status.permanent() {
				logger.Warn("edge acknowledgement refused and dropped", "event", "edge_ack_dropped", "edge_id", c.id.EdgeID, "revision_id", a.Sequence, "error_code", "edge_ack_refused", "error", e.Error())
				continue
			}
			_ = atomicJSON(p, q[i:])
			return e
		}
	}
	return os.Remove(p)
}

func (c *client) request(method, path string, body any, out any, auth bool) error {
	return c.requestLimit(method, path, body, out, auth, 16<<20)
}

func (c *client) requestLimit(method, path string, body any, out any, auth bool, responseLimit int64) error {
	base, err := url.Parse(c.base)
	if err != nil || base.Scheme != "https" || base.Hostname() == "" || base.User != nil || base.RawQuery != "" || base.ForceQuery || base.Fragment != "" || base.Path != "" {
		return errors.New("EDGE_CONTROL_URL must be an HTTPS origin without credentials, path, query, or fragment")
	}
	var encodedBody []byte
	if body != nil {
		if encodedBody, err = json.Marshal(body); err != nil {
			return err
		}
	}
	// Never forward registration bodies or mTLS identities through redirects.
	// Copy the client so cell/status transports retain their separate behavior. The deadline
	// comes from the request context, sized to what the request may transfer.
	control := *c.http
	control.Timeout = 0
	control.CheckRedirect = func(_ *http.Request, _ []*http.Request) error { return http.ErrUseLastResponse }
	var failure error
	for _, address := range c.controlCandidates() {
		if address != c.controlDialed {
			// A pooled connection to another node must not carry this attempt.
			if transport, ok := c.http.Transport.(*http.Transport); ok {
				transport.CloseIdleConnections()
			}
			c.controlDialed = address
		}
		err := c.attemptControlRequest(&control, method, path, encodedBody, out, responseLimit, address)
		if err == nil {
			c.noteControlAddressWorked(address)
			return nil
		}
		var status *httpStatusError
		if errors.As(err, &status) && status.Code < 500 {
			// A definite answer from a live active node, such as a refusal, is not an address problem.
			c.noteControlAddressWorked(address)
			return err
		}
		failure = err
		if address != "" {
			logger.Warn("control address failed; trying the next", "event", "control_address_failed", "edge_id", c.id.EdgeID, "address", address, "error", err.Error())
		}
	}
	return failure
}

func (c *client) attemptControlRequest(control *http.Client, method, path string, encodedBody []byte, out any, responseLimit int64, address string) error {
	var r io.Reader
	if encodedBody != nil {
		r = bytes.NewReader(encodedBody)
	}
	ctx, cancel := c.requestContext(requestTimeout(responseLimit))
	defer cancel()
	if address != "" {
		ctx = context.WithValue(ctx, dialOverrideKey{}, address)
	}
	req, e := http.NewRequestWithContext(ctx, method, c.base+path, r)
	if e != nil {
		return e
	}
	req.Header.Set("Content-Type", "application/json")
	res, e := control.Do(req)
	if e != nil {
		return e
	}
	defer res.Body.Close()
	if err := c.controlResponseVerdict(res); err != nil {
		return &httpStatusError{Status: res.Status, Code: max(res.StatusCode, 503), Body: err.Error()}
	}
	if res.StatusCode < 200 || res.StatusCode >= 300 {
		b, _ := io.ReadAll(io.LimitReader(res.Body, 4096))
		return &httpStatusError{Status: res.Status, Code: res.StatusCode, Body: string(b)}
	}
	return json.NewDecoder(io.LimitReader(res.Body, responseLimit)).Decode(out)
}
func verify(encoded, checksum, signature, public string) (json.RawMessage, error) {
	b, e := base64.StdEncoding.DecodeString(encoded)
	if e != nil {
		return nil, e
	}
	sum := sha256.Sum256(b)
	if hex.EncodeToString(sum[:]) != checksum {
		return nil, errors.New("checksum mismatch")
	}
	pk, e := hex.DecodeString(public)
	if e != nil {
		return nil, e
	}
	if len(pk) != ed25519.PublicKeySize {
		return nil, errors.New("invalid signing public key length")
	}
	sig, e := hex.DecodeString(signature)
	if e != nil {
		return nil, e
	}
	if !ed25519.Verify(pk, []byte(checksum), sig) {
		return nil, errors.New("signature mismatch")
	}
	return b, nil
}

// deliveryScope is the part of a delivery's signed message that says what is being delivered.
// An artifact's kind, domain and revision are signed with its checksum, so a replayed or
// rewritten manifest entry cannot relabel a signed payload, and a snapshot signature can never
// stand in for an artifact signature.
func deliveryScope(kind string, domainID uint64, revision uint64) string {
	return "artifact:" + kind + ":" + strconv.FormatUint(domainID, 10) + ":" + strconv.FormatUint(revision, 10)
}

const snapshotDeliveryScope = "snapshot"

func verifyDelivery(scope, checksum string, sequence uint64, expiresAt int64, signature, public string) error {
	now := time.Now().Unix()
	if expiresAt <= now || expiresAt > now+600 {
		return errors.New("artifact delivery expired or outside clock bound")
	}
	pk, err := hex.DecodeString(public)
	if err != nil || len(pk) != ed25519.PublicKeySize {
		return errors.New("invalid delivery signing key")
	}
	sig, err := hex.DecodeString(signature)
	if err != nil || len(sig) != ed25519.SignatureSize {
		return errors.New("invalid delivery signature")
	}
	message := scope + "|" + checksum + "|" + strconv.FormatUint(sequence, 10) + "|" + strconv.FormatInt(expiresAt, 10)
	if !ed25519.Verify(pk, []byte(message), sig) {
		return errors.New("delivery signature mismatch")
	}
	return nil
}
func compatible(min, max string) bool {
	return semver(version) >= semver(min) && semver(version) <= semver(max)
}
func semver(v string) int {
	p := strings.Split(strings.SplitN(v, "-", 2)[0], ".")
	n := 0
	for i := 0; i < 3; i++ {
		n *= 1000
		if i < len(p) {
			x, _ := strconv.Atoi(p[i])
			n += x
		}
	}
	return n
}

func runtimeStampPath(p string) string {
	return strings.TrimSuffix(p, ".json") + ".stamp"
}

// replaceFile swaps a file for new content that has reached the disk: the content is synced before
// the rename and the directory after it, so a power loss leaves the old file or the new one, never a
// renamed empty file.
func replaceFile(p string, b []byte, mode os.FileMode) error {
	tmp := p + ".tmp"
	_ = os.Remove(tmp)
	if e := durableWrite(tmp, b, mode); e != nil {
		return e
	}
	if e := os.Rename(tmp, p); e != nil {
		return e
	}
	return syncDirectory(filepath.Dir(p))
}

func writeAtomic(p string, b []byte) error {
	return replaceFile(p, b, 0600)
}

func atomicJSON(p string, v any) error {
	b, e := json.Marshal(v)
	if e != nil {
		return e
	}
	return replaceFile(p, b, 0600)
}
func clone(in map[string]json.RawMessage) map[string]json.RawMessage {
	out := map[string]json.RawMessage{}
	keys := make([]string, 0, len(in))
	for k := range in {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		out[k] = append([]byte(nil), in[k]...)
	}
	return out
}
func env(k, d string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return d
}
func splitNonempty(value string) []string {
	items := []string{}
	for _, item := range strings.Split(value, ",") {
		if item = strings.TrimSpace(item); item != "" {
			items = append(items, item)
		}
	}
	return items
}
func required(k string) string {
	v := os.Getenv(k)
	if v == "" {
		fatal(errors.New(k + " is required"))
	}
	return v
}
func fatal(e error) {
	logger.Error("edge agent terminated", "event", "service_fatal", "error_code", "startup_failed", "error", e.Error())
	os.Exit(1)
}
