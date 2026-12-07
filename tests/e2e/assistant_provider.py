#!/usr/bin/env python3
"""Verify the SDK against a disposable HTTPS chat-completions server."""

import argparse
import http.server
import ipaddress
import json
import os
from pathlib import Path
import ssl
import subprocess
import sys
import tempfile
import threading


ROOT = Path(__file__).resolve().parents[2]
HOST = 'inference.assistant.test'
PRIVATE_NETWORKS = tuple(map(ipaddress.ip_network, ('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16')))
PROBE = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$endpoint = App\Ai\AssistantProviderEndpoint::fromUrl($argv[1], $argv[2]);
$setting = new App\Models\AssistantSetting;
$setting->credential = 'fixture-key';
$provider = new App\Ai\AssistantProvider($setting, $endpoint, $app->make(Illuminate\Contracts\Events\Dispatcher::class));
try {
    $result = $provider->textGateway()->generateTextStep(
        $provider, 'fixture-model', 'Connection test', [new Laravel\Ai\Messages\Message('user', 'Reply with ready')],
        [], null, new Laravel\Ai\Gateway\TextGenerationOptions(maxTokens: 32), 5, new Laravel\Ai\Gateway\StepContext,
    );
    exit($result->text === 'ready' ? 0 : 2);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).PHP_EOL);
    exit(3);
}
"""


class Fixture(http.server.BaseHTTPRequestHandler):
    seen = []

    def log_message(self, *_args):
        pass

    def do_POST(self):
        self.seen.append(self.path)
        if self.path == '/redirect/chat/completions':
            self.send_response(307)
            self.send_header('Location', '/v1/chat/completions')
            self.end_headers()
            return

        payload = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        queue = self.path == '/queue/chat/completions'
        if (self.path not in ('/v1/chat/completions', '/oversize/chat/completions', '/queue/chat/completions')
                or self.headers.get('Authorization') != 'Bearer fixture-key'
                or payload.get('model') != 'fixture-model'
                or (not queue and payload.get('max_tokens') != 32)):
            self.send_error(400)
            return

        answer = 'ready'
        if queue and payload['messages'][-1]['content'] != 'Reply with exactly: ready':
            text = payload['messages'][-1]['content']
            if 'previous_answers' in text or payload.get('tools'):
                self.send_error(400)
                return
            context = json.loads(text)
            if 'signal' in context:
                if context != {'topic': 'traffic', 'signal': 'upstream availability'} or payload.get('max_tokens') != 16:
                    self.send_error(400)
                    return
                self.seen.append('bounded_classification')
                self.respond('in_scope')
                return
            evidence = context['evidence']
            if context.get('diagnostic_signal') and context['diagnostic_signal'] != 'upstream availability':
                self.send_error(400)
                return
            if 'origin_health' in evidence:
                if (evidence.get('reason') != 'analytics_unavailable'
                        or evidence['origin_health']['proxied_records_by_health'] != {'unknown': 1}
                        or 'assistant-origin.example.test' in text or '192.0.2.1' in text or 'Why is this domain' in text
                        or 'Check upstream availability?' in text):
                    self.send_error(400)
                    return
                answer = 'Traffic is unavailable. The origin health sample has one record with unknown health.'
            elif 'first_check' in evidence:
                if (evidence['first_check'].get('area') != 'dns' or evidence['first_check'].get('status') != 'outage'
                        or 'groups' in evidence or 'Which service should I investigate first?' in text):
                    self.send_error(400)
                    return
                answer = 'Check DNS primary first. The published health snapshot reports a DNS outage.'
            else:
                if 'DNS-01' not in text or 'How does CDNFoundry use DNS-01' in text:
                    self.send_error(400)
                    return
                answer = 'CDNFoundry uses DNS-01 to validate a managed certificate.'
        self.respond(answer)

    def respond(self, answer):
        response = json.dumps({
            'id': 'fixture-response',
            'model': 'fixture-model',
            'choices': [{'message': {'role': 'assistant', 'content': answer}, 'finish_reason': 'stop'}],
            'usage': {'prompt_tokens': 20, 'completion_tokens': 1},
        }).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(524288 if self.path.startswith('/oversize/') else len(response)))
        self.end_headers()
        self.wfile.write(response)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--queue', action='store_true', help='also run the Laravel queue against this disposable HTTPS provider')
    args = parser.parse_args()
    interfaces = json.loads(subprocess.check_output(['ip', '-j', '-4', 'address', 'show', 'scope', 'global'], timeout=5))
    addresses = (item['local'] for interface in interfaces for item in interface['addr_info'])
    address = next((ip for ip in addresses if any(ipaddress.ip_address(ip) in subnet for subnet in PRIVATE_NETWORKS)), None)
    if address is None:
        raise RuntimeError('The fixture requires a local RFC1918 IPv4 address')
    with tempfile.TemporaryDirectory(prefix='cdnf-assistant-tls-') as directory:
        cert = Path(directory) / 'fixture.pem'
        key = Path(directory) / 'fixture.key'
        subprocess.run([
            'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
            '-subj', f'/CN={HOST}', '-addext', f'subjectAltName=DNS:{HOST}',
            '-keyout', str(key), '-out', str(cert),
        ], check=True, capture_output=True, timeout=15)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        context.load_cert_chain(cert, key)
        with http.server.ThreadingHTTPServer((address, 0), Fixture) as server:
            server.socket = context.wrap_socket(server.socket, server_side=True)
            runner = threading.Thread(target=server.serve_forever, daemon=True)
            runner.start()
            try:
                cases = (
                    ('trusted TLS', HOST, '/v1', True, 0),
                    ('redirect', HOST, '/redirect', True, 3),
                    ('oversized response', HOST, '/oversize', True, 3),
                    ('wrong hostname', 'wrong.assistant.test', '/v1', True, 3),
                    ('untrusted certificate', HOST, '/v1', False, 3),
                )
                for name, hostname, path, trust_fixture, expected in cases:
                    options = ['-d', f'curl.cainfo={cert}'] if trust_fixture else []
                    result = subprocess.run(
                        ['php', *options, '-r', PROBE, '--', f'https://{hostname}:{server.server_port}{path}', address],
                        cwd=ROOT / 'core', text=True, capture_output=True, timeout=12,
                        env={**os.environ,
                             'APP_ENV': 'testing', 'DB_CONNECTION': 'sqlite', 'DB_DATABASE': ':memory:'},
                    )
                    if result.returncode != expected:
                        raise RuntimeError(f'{name} exited {result.returncode}: {result.stderr[:220]}')
                if Fixture.seen != ['/v1/chat/completions', '/redirect/chat/completions', '/oversize/chat/completions']:
                    raise RuntimeError('Unexpected requests reached the inference fixture')
                if args.queue:
                    for scenario in ('--conversation', '--traffic', '--classify-traffic', '--platform-health'):
                        subprocess.run([
                            sys.executable, str(ROOT / 'tests/e2e/assistant_live_provider.py'),
                            '--endpoint', f'https://{HOST}:{server.server_port}/queue', '--private-address', address,
                            '--model', 'fixture-model', '--ca-file', str(cert), scenario,
                        ], check=True, timeout=180, env={**os.environ, 'CDNF_ASSISTANT_TEST_API_KEY': 'fixture-key'})
                    if Fixture.seen.count('bounded_classification') != 1:
                        raise RuntimeError('Expected exactly one classifier request through the queue')
            finally:
                server.shutdown()
                runner.join()
    print(f'assistant_provider=passed cases={len(cases)}')


if __name__ == '__main__':
    main()
