#!/bin/sh
# Network settings for every CDNFoundry host. Fleet runs this as root before the host
# bootstrap. It only raises a numeric value that is lower than CDNFoundry needs, never
# lowers one an operator set higher, and skips a setting the kernel does not offer.
# The values are also written to a sysctl.d file so they survive a reboot.
# It never exits early: the bootstrap that follows must always run.
#
# Why each value:
#   somaxconn, tcp_max_syn_backlog  accept queues that hold a connection burst instead of dropping it
#   netdev_max_backlog              packets queued per CPU before the stack processes them
#   rmem_max, wmem_max, rmem_default socket buffers; DNS loses queries to full UDP receive buffers first
#   tcp_syncookies                  answers SYN floods without filling the SYN queue
#   nf_conntrack_max                Docker's port mapping tracks every DNS query and proxied connection
#   default_qdisc fq, bbr           pacing and congestion control for long-distance downloads
cdnf_proc_sys=${CDNF_PROC_SYS:-/proc/sys}
cdnf_sysctl_file=${CDNF_SYSCTL_FILE:-/etc/sysctl.d/90-cdnfoundry-network.conf}
cdnf_tuning_applied=''
cdnf_tuning_skipped=''

cdnf_raise() {
    key=$1 wanted=$2
    path="$cdnf_proc_sys/$(printf '%s' "$key" | tr . /)"
    if [ ! -w "$path" ]; then
        cdnf_tuning_skipped="$cdnf_tuning_skipped $key"
        return 0
    fi
    current=$(cat "$path" 2>/dev/null || echo 0)
    case "$current" in *[!0-9]*|'') current=0 ;; esac
    value=$wanted
    [ "$current" -le "$wanted" ] || value=$current
    if printf '%s\n' "$value" > "$path" 2>/dev/null; then
        cdnf_tuning_applied="$cdnf_tuning_applied $key=$value"
        printf '%s = %s\n' "$key" "$value" >> "$cdnf_sysctl_file.next"
    else
        cdnf_tuning_skipped="$cdnf_tuning_skipped $key"
    fi
}

cdnf_set_word() {
    key=$1 value=$2
    path="$cdnf_proc_sys/$(printf '%s' "$key" | tr . /)"
    if [ -w "$path" ] && printf '%s\n' "$value" > "$path" 2>/dev/null; then
        cdnf_tuning_applied="$cdnf_tuning_applied $key=$value"
        printf '%s = %s\n' "$key" "$value" >> "$cdnf_sysctl_file.next"
    else
        cdnf_tuning_skipped="$cdnf_tuning_skipped $key"
    fi
}

if [ "$(id -u)" = 0 ] || [ -n "${CDNF_PROC_SYS:-}" ]; then
    mkdir -p "$(dirname "$cdnf_sysctl_file")"
    printf '# Written by CDNFoundry Fleet. Raised values only; see scripts/cdnfoundry_fleet/host-tuning.sh.\n' > "$cdnf_sysctl_file.next"
    cdnf_raise net.core.somaxconn 65535
    cdnf_raise net.ipv4.tcp_max_syn_backlog 65535
    cdnf_raise net.core.netdev_max_backlog 16384
    cdnf_raise net.core.rmem_max 16777216
    cdnf_raise net.core.wmem_max 16777216
    cdnf_raise net.core.rmem_default 1048576
    cdnf_raise net.ipv4.tcp_syncookies 1
    [ -n "${CDNF_PROC_SYS:-}" ] || { command -v modprobe >/dev/null 2>&1 && modprobe nf_conntrack >/dev/null 2>&1 || true; }
    cdnf_raise net.netfilter.nf_conntrack_max 524288
    cdnf_set_word net.core.default_qdisc fq
    [ -n "${CDNF_PROC_SYS:-}" ] || { command -v modprobe >/dev/null 2>&1 && modprobe tcp_bbr >/dev/null 2>&1 || true; }
    if grep -qw bbr "$cdnf_proc_sys/net/ipv4/tcp_available_congestion_control" 2>/dev/null; then
        cdnf_set_word net.ipv4.tcp_congestion_control bbr
    else
        cdnf_tuning_skipped="$cdnf_tuning_skipped net.ipv4.tcp_congestion_control"
    fi
    mv "$cdnf_sysctl_file.next" "$cdnf_sysctl_file"
    echo "Network settings applied:${cdnf_tuning_applied:- none}"
    [ -z "$cdnf_tuning_skipped" ] || echo "Network settings this kernel does not offer here:$cdnf_tuning_skipped"
else
    echo 'Network settings skipped: not running as root.'
fi
