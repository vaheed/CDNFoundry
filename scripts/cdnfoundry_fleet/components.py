"""The security components that are updated on their own: what upstream has published, and whether an image may replace the running one.

Both halves treat what they read as untrusted. Upstream is asked only at the fixed addresses below, answers are bounded and must
match a strict shape, and no address from an answer is ever followed or shown. A candidate image is inspected on a host with no
network before any container that serves traffic is changed.
"""
from __future__ import annotations

import json
import re
import shlex
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Callable

from . import manifest as mf
from .common import ValidationError
from .release import COMPONENT_IMAGES, _tls_context

REPOSITORIES = {"crs": "coreruleset/coreruleset", "modsecurity": "owasp-modsecurity/ModSecurity", "clamav": "Cisco-Talos/clamav"}
MAXIMUM_ANSWER_BYTES = 1_048_576
TAG = re.compile(r"^(?:v|clamav-)?(\d{1,4}\.\d{1,4}\.\d{1,4})$")
COMMIT = re.compile(r"^[0-9a-f]{40}$")
MOMENT = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")


def fetch(url: str, *, headers: dict[str, str] | None = None, method: str = "GET") -> tuple[bytes, dict[str, str]]:
    """One bounded, verified HTTPS request. A redirect to another host is refused."""
    request = urllib.request.Request(url, method=method, headers={"User-Agent": "cdnfoundry-fleet", **(headers or {})})
    try:
        with urllib.request.urlopen(request, timeout=20, context=_tls_context()) as response:
            if response.geturl().split("/")[:3] != url.split("/")[:3]:
                raise ValidationError(f"{url} redirected to another host")
            body = response.read(MAXIMUM_ANSWER_BYTES + 1)
            answered = {name.lower(): value for name, value in response.headers.items()}
    except (urllib.error.URLError, OSError) as exc:
        raise ValidationError(f"Could not read {url}: {exc}") from exc
    if len(body) > MAXIMUM_ANSWER_BYTES:
        raise ValidationError(f"{url} answered with more than {MAXIMUM_ANSWER_BYTES} bytes")
    return body, answered


def _object(body: bytes, url: str) -> dict[str, Any]:
    try:
        value = json.loads(body)
    except ValueError as exc:
        raise ValidationError(f"{url} did not answer with JSON") from exc
    if not isinstance(value, dict):
        raise ValidationError(f"{url} answered with an unexpected document")
    return value


def _scanner_digest(version: str, get: Callable[..., tuple[bytes, dict[str, str]]]) -> str | None:
    """The digest of the ClamAV project's published image for a version, or None while there is none."""
    token_url = "https://auth.docker.io/token?service=registry.docker.io&scope=repository:clamav/clamav:pull"
    try:
        token = str(_object(get(token_url)[0], token_url)["token"])
        _body, headers = get(f"https://registry-1.docker.io/v2/clamav/clamav/manifests/{version}", method="HEAD",
                             headers={"Authorization": f"Bearer {token}", "Accept": "application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json"})
    except (ValidationError, KeyError):
        return None
    digest = headers.get("docker-content-digest", "")
    return digest if mf.DIGEST.match(digest) else None


def upstream_releases(get: Callable[..., tuple[bytes, dict[str, str]]] = fetch) -> list[dict[str, Any]]:
    """The newest release of each upstream project: its version, what an update is built or pulled from, and its release page."""
    found = []
    for name, repository in REPOSITORIES.items():
        url = f"https://api.github.com/repos/{repository}/releases/latest"
        release = _object(get(url)[0], url)
        tag, published = str(release.get("tag_name", "")), str(release.get("published_at", ""))
        version = TAG.match(tag)
        if version is None or MOMENT.match(published) is None:
            raise ValidationError(f"{url} named a release this version of Fleet does not understand")
        if name == "clamav":
            reference = _scanner_digest(version.group(1), get)
        else:
            commit_url = f"https://api.github.com/repos/{repository}/commits/{tag}"
            reference = str(_object(get(commit_url)[0], commit_url).get("sha", ""))
            if COMMIT.match(reference) is None:
                raise ValidationError(f"{commit_url} returned no commit")
        found.append({"name": name, "version": version.group(1), "reference": reference, "released_at": published,
                      "source_url": f"https://github.com/{repository}/releases/tag/{tag}"})
    return found


# -- before a candidate image replaces the running one ----------------------------------------------------------------

# A throwaway certificate stands in for the edge's own, so the cell's real configuration can be parsed with the new engine and rules.
CONFIG_TEST = ('printf "[req]\\ndistinguished_name=d\\n[d]\\n" > /tmp/preflight.cnf && '
               '/usr/local/openresty/openssl3/bin/openssl req -x509 -config /tmp/preflight.cnf -newkey rsa:2048 -nodes -subj /CN=preflight -days 1 '
               '-keyout /run/edge/tls.key -out /run/edge/tls.crt 2>/dev/null && '
               '/usr/local/bin/cdnfoundry-edge-entrypoint /usr/local/openresty/bin/openresty -t 2>&1')
WAF_FACTS = ('grep -rhoE "OWASP_CRS/[0-9]+\\.[0-9]+\\.[0-9]+" /etc/cdnfoundry/crs/rules | head -n 1; '
             'ls /usr/lib/libmodsecurity.so.3.*; grep -rhoE "id:[0-9]+" /etc/cdnfoundry/crs/rules')


def catalogue_rules(repo_root: Path) -> set[int]:
    """The rule ids a domain can tune or exclude. A rule set without one of them would silently drop that setting."""
    catalogue = json.loads((repo_root / "core" / "resources" / "contracts" / "crs-rules.json").read_text(encoding="utf-8"))
    return {int(rule) for rule in re.findall(r'"id": (\d+)', json.dumps(catalogue))}


def image_of(manifest: dict[str, Any]) -> str:
    return manifest["env_images"][COMPONENT_IMAGES[manifest["component"]]]


def _version(text: str, pattern: str) -> tuple[int, ...] | None:
    found = re.search(pattern, text)
    return tuple(int(part) for part in found.group(1).split(".")) if found else None


def preflight(run: Callable[[str], Any], manifest: dict[str, Any], rules: set[int]) -> tuple[bool, str]:
    """Check the candidate image of a component update on a host. `run` executes one command there."""
    component, image, replaced = manifest["component"], shlex.quote(image_of(manifest)), shlex.quote(manifest["replaces"])
    sandbox = "docker run --rm --network none"

    def inside(reference: str, entrypoint: str, arguments: str = "") -> Any:
        return run(f"{sandbox} --entrypoint {entrypoint} {reference} {arguments}".strip())

    if component == "upload_scanner":
        new, old = inside(image, "clamscan", "--version"), inside(replaced, "clamscan", "--version")
        new_version, old_version = _version(new.stdout, r"ClamAV (\d+\.\d+\.\d+)"), _version(old.stdout, r"ClamAV (\d+\.\d+\.\d+)")
        if not new.ok or new_version is None:
            return False, "The new image does not run a ClamAV engine"
        if old_version is not None and new_version < old_version:
            return False, "The new image holds an older ClamAV than the running one; use rollback to go back"
        return True, f"ClamAV {'.'.join(map(str, new_version))}"

    labels = run("docker image inspect --format " + shlex.quote('{{index .Config.Labels "org.opencontainers.image.version"}} {{index .Config.Labels "org.opencontainers.image.revision"}}') + f" {image}")
    release = str(manifest["release"]).lstrip("v")
    if not labels.ok or release not in {value.lstrip("v") for value in labels.stdout.split()}:
        return False, f"The new image was not built from release {manifest['release']}, so it would change more than the WAF"
    facts, before = inside(image, "sh", "-c " + shlex.quote(WAF_FACTS)), inside(replaced, "sh", "-c " + shlex.quote(WAF_FACTS))
    if not facts.ok:
        return False, "The new image holds no rule set or no rule engine"
    for label, pattern in (("rule set", r"OWASP_CRS/(\d+\.\d+\.\d+)"), ("rule engine", r"libmodsecurity\.so\.(\d+\.\d+\.\d+)")):
        new_version, old_version = _version(facts.stdout, pattern), _version(before.stdout, pattern)
        if new_version is None:
            return False, f"The new image does not say which {label} it holds"
        if old_version is not None and new_version < old_version:
            return False, f"The new image holds an older {label} than the running one; use rollback to go back"
    missing = sorted(rules - {int(rule) for rule in re.findall(r"^id:(\d+)$", facts.stdout, re.M)})
    if missing:
        return False, f"The new rule set drops rules a domain can tune: {', '.join(map(str, missing[:5]))}"
    tested = run(f"{sandbox} --add-host vector:127.0.0.1 --tmpfs /run/edge --entrypoint sh {image} -c {shlex.quote(CONFIG_TEST)}")
    if not tested.ok:
        return False, "The cell configuration does not load with the new engine and rules: " + (tested.stdout or tested.stderr).strip()[-200:]
    return True, "rules, engine and configuration checked"
