"""Adversarial fixtures for the policy itself, without modifying real builds."""
import importlib.util
from pathlib import Path
import unittest
import tempfile
import json
from types import SimpleNamespace
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('supply_policy', Path(__file__).resolve().parents[2] / 'scripts/supply-chain-policy.py')
policy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(policy)
PIN = 'alpine:3@sha256:' + 'a' * 64


class ImageReferenceTests(unittest.TestCase):
    def test_release_inventory_includes_managed_role_images(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'deploy/production').mkdir(parents=True)
            (root / 'compose.prod.yml').write_text('services:\n  core:\n    image: "${CDNF_CORE_IMAGE:?required}"\n  db:\n    image: '+PIN+'\n')
            (root / 'deploy/production/logs.yml').write_text('services:\n  collector:\n    image: "${CDNF_VECTOR_IMAGE:?required}"\n')
            self.assertEqual(['ghcr.io/cdnfoundry/cdnfoundry-core:ci', 'ghcr.io/cdnfoundry/cdnfoundry-vector:ci'],
                             policy.production_release_images(root, 'ci'))
            with self.assertRaises(ValueError):
                policy.production_release_images(root, 'dev-latest')

    def test_missing_local_release_image_fails_without_pulling_and_continues_inventory(self):
        references = ['ghcr.io/cdnfoundry/cdnfoundry-core:ci', 'ghcr.io/cdnfoundry/cdnfoundry-vector:ci']
        commands = []

        def execute(command, **kwargs):
            commands.append(command)
            return SimpleNamespace(returncode=1 if command[-1] == references[0] else 0)

        with tempfile.TemporaryDirectory() as directory, \
                patch.object(policy, 'production_release_images', return_value=references), \
                patch.object(policy.subprocess, 'run', side_effect=execute):
            with self.assertRaises(SystemExit):
                policy.scan_release_images(Path(directory), 'ci')
            summary = json.loads((Path(directory) / 'summary.json').read_text())
            self.assertEqual(['failed', 'passed'], [row['status'] for row in summary['results']])
        self.assertFalse(any(command[:2] == ['docker', 'pull'] for command in commands))
        self.assertTrue(any(command[-1] == references[1] for command in commands))

    def test_compose_images_require_a_digest_or_the_checked_runtime_variable(self):
        for reference in ('alpine:latest', 'postgres:18', '${ARBITRARY_IMAGE}', '${CDNF_CORE_IMAGE:-mutable}'):
            with self.subTest(reference=reference), self.assertRaises(ValueError):
                policy.validate_compose_images({'services': {'probe': {'image': reference}}})
        for reference in (PIN, '${CDNF_CORE_IMAGE:?required}'):
            policy.validate_compose_images({'services': {'probe': {'image': reference}}})

    def test_a_component_default_image_must_itself_be_pinned(self):
        pinned = 'clamav/clamav@sha256:' + 'a' * 64
        policy.validate_compose_images({'services': {'scanner': {'image': f'${{CDNF_UPLOAD_SCANNER_IMAGE:-{pinned}}}'}}})
        for reference in ['${CDNF_UPLOAD_SCANNER_IMAGE:-clamav/clamav:1.4}', f'${{CDNF_CORE_IMAGE:-{pinned}}}']:
            with self.assertRaises(ValueError):
                policy.validate_compose_images({'services': {'scanner': {'image': reference}}})

    def test_git_checkout_requires_a_full_commit(self):
        clone = 'RUN git clone https://example.test/source.git /tmp/source && git -C /tmp/source checkout "${COMMIT}"'
        for value in ('main', 'v1.0', 'abcdef', '${UNKNOWN}', ''):
            with self.subTest(value=value), self.assertRaises(ValueError):
                policy.validate_git_dependencies('ARG COMMIT='+value+'\n'+clone)
        policy.validate_git_dependencies('ARG COMMIT='+'a'*40+'\n'+clone)
        policy.validate_git_dependencies(clone.replace('"${COMMIT}"', 'a'*40))
        with self.assertRaises(ValueError):
            policy.validate_git_dependencies('RUN git clone https://example.test/source.git /tmp/source')

    def test_rejects_mutable_and_unresolved_inputs(self):
        for source in (
            'FROM alpine:latest', 'FROM\talpine:latest', 'from alpine:3', '  FROM alpine:3',
            'FROM --platform=$BUILDPLATFORM alpine:3 AS base',
            'FROM --platform linux/amd64 alpine:3',
            'FROM \\\n alpine:3', 'ARG BASE=alpine:3\nFROM ${BASE}',
            'ARG BASE\nFROM $BASE', 'ARG BASE=alpine:3\nFROM $BASE',
            'FROM later\nFROM '+PIN+' AS later',
            'FROM scratch\nCOPY --from=alpine:3 /x /x',
            'FROM scratch\nCOPY --from alpine:3 /x /x',
            'FROM scratch\nRUN --mount=type=bind,from=alpine:3 echo hi',
            'ARG UNTRUSTED=alpine:3\nFROM ${UNTRUSTED}',
            'FROM scratch\nCOPY --from=3 /x /x',
        ):
            with self.subTest(source=source), self.assertRaises(ValueError):
                policy.validate_image_references(source)

    def test_accepts_pinned_inputs_and_previous_stages(self):
        for source in (
            'FROM '+PIN, 'FROM --platform=$BUILDPLATFORM '+PIN+' AS builder',
            'ARG BASE='+PIN+'\nFROM ${BASE}',
            'FROM '+PIN+' AS builder\nFROM builder AS final\nCOPY --from=0 /x /x',
            'FROM scratch\nCOPY --from='+PIN+' /x /x',
            '# FROM mutable:comment\nFROM scratch',
        ):
            with self.subTest(source=source):
                policy.validate_image_references(source)

    def test_only_explicit_ingress_core_boundary_allows_local_default(self):
        source = 'ARG CORE_IMAGE=cdnfoundry/core:ci\nFROM ${CORE_IMAGE} AS core'
        with self.assertRaises(ValueError):
            policy.validate_image_references(source)
        policy.validate_image_references(source, internal_core=True)
        with self.assertRaises(ValueError):
            policy.validate_image_references(source.replace('cdnfoundry/core:ci', 'attacker/core:ci'), internal_core=True)

    def test_only_verified_local_docs_can_be_copied(self):
        source = 'FROM scratch\nCOPY --from=assistant-docs /guides /guides'
        with self.assertRaises(ValueError):
            policy.validate_image_references(source)
        policy.validate_image_references(source, local_assistant_docs=True)
        for invalid in (
            'FROM assistant-docs',
            'FROM scratch\nADD --from=assistant-docs /guide /guide',
            'FROM scratch\nRUN --mount=type=bind,from=assistant-docs ls',
            'ARG DOCS=assistant-docs\nFROM scratch\nCOPY --from=${DOCS} /guides /guides',
        ):
            with self.subTest(source=invalid), self.assertRaises(ValueError):
                policy.validate_image_references(invalid, local_assistant_docs=True)

    def test_release_plan_must_bind_the_checkout_docs_directory(self):
        for source in ('./docs', 'docker-image://publisher/docs:latest', '../different/docs', None):
            core = {'context': 'core', 'dockerfile': 'Dockerfile', 'target': 'production', 'contexts': {'assistant-docs': source}}
            plan = {'target': {'core': core}}
            with self.subTest(source=source):
                if source == './docs':
                    policy.validate_assistant_docs_context(plan)
                else:
                    with self.assertRaises(ValueError):
                        policy.validate_assistant_docs_context(plan)


if __name__ == '__main__':
    unittest.main()
