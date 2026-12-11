from pathlib import Path
import os
import subprocess

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / 'scripts/cdnfoundry_fleet/host-tuning.sh'
BOOTSTRAP = ROOT / 'scripts/cdnfoundry_fleet/host-bootstrap.sh'


def fake_proc(tmp_path: Path, values: dict[str, str]) -> Path:
    proc = tmp_path / 'proc-sys'
    for key, value in values.items():
        path = proc / key.replace('.', '/')
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(value + '\n')
    return proc


def run(tmp_path: Path, proc: Path) -> tuple[subprocess.CompletedProcess, Path]:
    settings = tmp_path / 'sysctl.d/90-cdnfoundry-network.conf'
    result = subprocess.run(['sh', str(SCRIPT)], capture_output=True, text=True,
                            env={**os.environ, 'CDNF_PROC_SYS': str(proc), 'CDNF_SYSCTL_FILE': str(settings)})
    return result, settings


def test_raises_low_values_and_persists_them(tmp_path):
    proc = fake_proc(tmp_path, {
        'net.core.somaxconn': '4096', 'net.ipv4.tcp_max_syn_backlog': '512', 'net.core.netdev_max_backlog': '1000',
        'net.core.rmem_max': '212992', 'net.core.wmem_max': '212992', 'net.core.rmem_default': '212992',
        'net.ipv4.tcp_syncookies': '0', 'net.netfilter.nf_conntrack_max': '262144', 'net.core.default_qdisc': 'fq_codel',
        'net.ipv4.tcp_congestion_control': 'cubic', 'net.ipv4.tcp_available_congestion_control': 'reno cubic bbr',
    })
    result, settings = run(tmp_path, proc)
    assert result.returncode == 0, result.stderr
    read = lambda key: (proc / key.replace('.', '/')).read_text().strip()
    assert read('net.core.somaxconn') == '65535'
    assert read('net.core.rmem_default') == '1048576'
    assert read('net.ipv4.tcp_syncookies') == '1'
    assert read('net.netfilter.nf_conntrack_max') == '524288'
    assert read('net.core.default_qdisc') == 'fq'
    assert read('net.ipv4.tcp_congestion_control') == 'bbr'
    persisted = settings.read_text()
    assert 'net.core.somaxconn = 65535' in persisted and 'net.ipv4.tcp_congestion_control = bbr' in persisted
    assert not settings.with_name(settings.name + '.next').exists()


def test_never_lowers_a_value_an_operator_raised(tmp_path):
    proc = fake_proc(tmp_path, {'net.core.somaxconn': '262144', 'net.core.rmem_max': '67108864'})
    result, settings = run(tmp_path, proc)
    assert result.returncode == 0, result.stderr
    assert (proc / 'net/core/somaxconn').read_text().strip() == '262144'
    assert 'net.core.rmem_max = 67108864' in settings.read_text()


def test_missing_settings_are_reported_not_fatal(tmp_path):
    proc = fake_proc(tmp_path, {'net.core.somaxconn': '4096', 'net.ipv4.tcp_available_congestion_control': 'reno cubic'})
    result, settings = run(tmp_path, proc)
    assert result.returncode == 0, result.stderr
    assert 'net.netfilter.nf_conntrack_max' in result.stdout and 'net.ipv4.tcp_congestion_control' in result.stdout
    assert 'tcp_congestion_control' not in settings.read_text()


def test_the_bootstrap_still_runs_after_the_tuning(tmp_path):
    # Fleet sends both scripts as one: the tuning must never end the shell.
    combined = tmp_path / 'prerequisites.sh'
    combined.write_text(SCRIPT.read_text() + BOOTSTRAP.read_text())
    release = tmp_path / 'os-release'
    release.write_text('ID=ubuntu\nVERSION_ID=24.04\n')
    proc = fake_proc(tmp_path, {'net.core.somaxconn': '4096'})
    result = subprocess.run(['sh', str(combined), '--plan'], capture_output=True, text=True, env={
        **os.environ, 'CDNF_PROC_SYS': str(proc), 'CDNF_SYSCTL_FILE': str(tmp_path / 'sysctl.conf'), 'CDNF_OS_RELEASE': str(release)})
    assert result.returncode == 0, result.stderr
    assert 'Network settings applied' in result.stdout and 'apt-get' in result.stdout
