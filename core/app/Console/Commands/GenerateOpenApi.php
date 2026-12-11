<?php

namespace App\Console\Commands;

use App\Support\LogFilters;
use App\Support\OpenApiDescriber;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

class GenerateOpenApi extends Command
{
    protected $signature = 'cdnf:api:openapi {--check : Fail when the committed contract is stale}';

    protected $description = 'Generate the control-plane OpenAPI route contract';

    /** Words written in capitals in summaries and tags. */
    private const ACRONYMS = ['dns' => 'DNS', 'tls' => 'TLS', 'waf' => 'WAF', 'ip' => 'IP', 'ips' => 'IPs', 'api' => 'API', 'jwt' => 'JWT', 'url' => 'URL', 'asn' => 'ASN',
        'ns' => 'NS', 'ipv4' => 'IPv4', 'ipv6' => 'IPv6', 'mmdb' => 'MMDB', 'cdn' => 'CDN', 'ttl' => 'TTL', 'csv' => 'CSV', 'ndjson' => 'NDJSON', 'acme' => 'ACME',
        'ai' => 'AI', 'clamav' => 'ClamAV', 'pdns' => 'PowerDNS', 'tsig' => 'TSIG', 'id' => 'ID', 'ha' => 'HA', 'p95' => 'P95'];

    /** Summaries the path and method names cannot express, by method and path. */
    private const SUMMARIES = [
        'GET /domains/{domain}/logs/dns' => 'List DNS query logs', 'PUT /domains/{domain}/request-rules/presets/{preset}' => 'Apply a request rule preset',
        'DELETE /domains/{domain}/request-rules/presets/{preset}' => 'Remove a request rule preset',
        'GET /admin/analytics/volume/cells' => 'Get traffic volume by cell', 'GET /admin/analytics/volume/countries' => 'Get traffic volume by country',
        'GET /admin/analytics/volume/domains' => 'Get traffic volume by domain', 'GET /admin/analytics/volume/edges' => 'Get traffic volume by edge',
        'GET /domains/{domain}/analytics/volume/cells' => 'Get traffic volume by cell', 'GET /domains/{domain}/analytics/volume/countries' => 'Get traffic volume by country',
        'GET /domains/{domain}/analytics/volume/edges' => 'Get traffic volume by edge',
        'GET /admin/fleet/rollouts' => 'List Fleet rollouts', 'POST /admin/fleet/rollouts' => 'Start a Fleet rollout', 'GET /admin/fleet/rollouts/{rollout}' => 'Get a Fleet rollout',
        'POST /admin/fleet/rollouts/{rollout}/resume' => 'Resume a Fleet rollout',
        'GET /admin/system/settings/dns' => 'Get the platform DNS settings', 'PATCH /admin/system/settings/dns' => 'Update the platform DNS settings',
        'POST /admin/system/settings/dns/validate' => 'Validate the platform DNS settings',
        'GET /admin/updates' => 'List security update requests', 'POST /admin/updates' => 'Request a security update', 'POST /admin/updates/{update}/cancel' => 'Cancel a security update request',
        'POST /auth/login' => 'Sign in and get a token', 'POST /auth/logout' => 'Sign out and revoke the current token',
        'GET /me' => 'Get your account', 'PATCH /me' => 'Update your account', 'PUT /me/password' => 'Change your password',
        'GET /me/tokens' => 'List your API tokens', 'POST /me/tokens' => 'Create an API token', 'DELETE /me/tokens/{token}' => 'Revoke an API token',
        'GET /health' => 'Check that the API is up', 'GET /ready' => 'Check that the API is ready', 'GET /nameservers' => 'Get the platform nameservers',
        'GET /admin/jobs/failed' => 'List failed jobs', 'DELETE /admin/jobs/failed/{job}' => 'Delete a failed job', 'POST /admin/jobs/failed/{job}/retry' => 'Retry a failed job',
        'POST /admin/domains/{domain}/force-verify' => 'Mark domain nameservers verified', 'POST /admin/domains/{domain}/return-to-normal' => 'Return domain to its normal pool',
        'POST /domains/{domain}/verify-nameservers' => 'Check domain nameservers now', 'POST /domains/{domain}/dns/records/bulk' => 'Change DNS records in bulk',
        'POST /domains/{domain}/cache/development-mode' => 'Turn on development mode', 'DELETE /domains/{domain}/cache/development-mode' => 'Turn off development mode',
        'POST /admin/edge-pools/{pool}/maintenance' => 'Start pool maintenance', 'DELETE /admin/edge-pools/{pool}/maintenance' => 'End pool maintenance',
        'POST /admin/edges/{edge}/rotate-identity' => 'Rotate edge identity', 'POST /admin/reconcile/{scope}' => 'Reconcile a runtime scope',
        'GET /admin/system/components' => 'Get component health', 'GET /admin/system/health' => 'Get platform health', 'GET /admin/system/status' => 'Get platform status',
        'GET /admin/users/{user}/domains' => 'List user domains', 'POST /admin/fleet/releases' => 'Record a Fleet release', 'GET /admin/fleet/releases' => 'List Fleet releases',
        'POST /admin/logs/requests/exports' => 'Export platform request logs', 'POST /domains/{domain}/logs/requests/exports' => 'Export request logs',
        'GET /log-exports/{operation}/download' => 'Download a log export', 'GET /domains/{domain}/security/ddos' => 'Get DDoS settings',
        'PATCH /domains/{domain}/security/ddos' => 'Update DDoS settings', 'GET /domains/{domain}/security/ddos/events' => 'List DDoS events',
        'GET /domains/{domain}/security/ddos/status' => 'Get DDoS status', 'GET /domains/{domain}/security/false-positive-candidates' => 'List possible false positives',
        'POST /domains/{domain}/security/rules/estimate' => 'Estimate a security rule', 'POST /domains/{domain}/security/rules/preview' => 'Preview a security rule',
        'POST /domains/{domain}/security/rules/import' => 'Import security rules', 'GET /domains/{domain}/security/client-keys' => 'List client key fields',
        'POST /domains/{domain}/dns/records/{record}/origin/test' => 'Test the record origin', 'GET /domains/{domain}/dns/records/{record}/origin/health' => 'Get origin health',
        'GET /domains/{domain}/dns/records/{record}/origin' => 'Get record origin', 'POST /domains/{domain}/dns/records/{record}/geo/preview' => 'Preview Geo-DNS answers',
        'GET /domains/{domain}/dns/records/{record}/geo' => 'Get Geo-DNS answers', 'PUT /domains/{domain}/dns/records/{record}/geo' => 'Replace Geo-DNS answers',
        'GET /domains/{domain}/security/platform-rulesets' => 'List platform rulesets for the domain',
        'POST /admin/edge-pools/{pool}/edges/{edge}/endpoint' => 'Add an edge endpoint to a pool',
        'GET /admin/usage/export' => 'Export platform usage', 'GET /domains/{domain}/usage/export' => 'Export domain usage',
        'GET /admin/reports/{report}/download' => 'Download a report', 'GET /domains/{domain}/dns/export' => 'Export DNS records as a zone file',
        'POST /domains/{domain}/dns/import' => 'Import DNS records from a zone file', 'POST /domains/{domain}/rollback' => 'Roll back domain to a revision',
        'POST /admin/fleet/rollouts/{rollout}/rollback' => 'Roll back a Fleet rollout', 'GET /domains/{domain}/cache/explain' => 'Explain how a URL is cached',
        'GET /domains/{domain}/cache/purges' => 'List cache purges', 'GET /domains/{domain}/security/events' => 'List security events',
        'GET /domains/{domain}/analytics/security/asns' => 'Get security ASNs', 'GET /domains/{domain}/analytics/top-urls' => 'Get top URLs analytics',
    ];

    /** Account tags by the first path segment after /domains/{domain} or the first segment of the path. */
    private const ACCOUNT_TAGS = [
        'auth' => 'Authentication', 'me' => 'Authentication', 'health' => 'Service status', 'ready' => 'Service status', 'nameservers' => 'Service status',
        'domains' => 'Domains', 'activate' => 'Domains', 'deploy' => 'Domains', 'deployment' => 'Domains', 'disable' => 'Domains', 'status' => 'Domains',
        'delivery-status' => 'Domains', 'revisions' => 'Domains', 'rollback' => 'Domains', 'verify-nameservers' => 'Domains', 'proxy' => 'Domains',
        'dns' => 'DNS', 'analytics' => 'Analytics', 'usage' => 'Analytics', 'logs' => 'Logs', 'log-exports' => 'Logs', 'log-push' => 'Logs',
        'cache' => 'Cache', 'tls' => 'TLS', 'request-rules' => 'Request rules', 'security' => 'Security', 'waf' => 'Security', 'safe-upload' => 'Security',
        'reputation-sharing' => 'Security', 'incident' => 'Security', 'notification-channels' => 'Notifications', 'operations' => 'Operations',
    ];

    /** Administrator tags by the first segment after /admin; names differ from the account tags so each is unique. */
    private const TAG_DESCRIPTIONS = [
        'Authentication' => 'Sign in, manage your account, and create or revoke API tokens.',
        'Service status' => 'Check that the API is up and read the platform nameservers.',
        'Domains' => 'Create, activate, deploy and roll back the domains assigned to you.',
        'DNS' => 'Records, Geo-DNS answers, origins, zone files and DNS deployments.',
        'Analytics' => 'Traffic, cache, response time and DNS analytics for a domain.',
        'Logs' => 'Request, error and DNS logs, exports, and log push destinations.',
        'Cache' => 'Cache settings, development mode, URL lookups and purges.',
        'TLS' => 'Managed and uploaded certificates and their status.',
        'Request rules' => 'Redirects, rewrites, header changes and cache rules, with presets.',
        'Security' => 'Firewall, WAF, rate limits, challenges, upload scanning and incident controls.',
        'Notifications' => 'Where your alerts are sent.',
        'Operations' => 'Follow the asynchronous work a change started.',
        'Platform analytics' => 'Traffic and usage across every domain, edge and cell.',
        'Platform logs' => 'Request, error, security and edge logs across the platform.',
        'Audit log' => 'Who changed what, and when.',
        'DNS clusters' => 'DNS clusters, their tests and their deployments.',
        'All domains' => 'Placement, isolation, quarantine and users of any domain.',
        'Edges' => 'Edges, their cells, deployments and routing.',
        'Edge pools' => 'Pools of edges and cells that serve domains.',
        'Users' => 'Accounts, their type, and the domains they can reach.',
        'Platform operations' => 'Operations and failed jobs across the platform.',
        'Backups' => 'Create, inspect and restore control plane backups.',
        'System' => 'Platform health and system settings.',
        'Fleet' => 'Release records and rollouts that Fleet runs.',
        'Security updates' => 'Requests for Fleet to apply a security update.',
        'Platform rulesets' => 'Rulesets that apply to every domain.',
        'Platform security' => 'Challenge keys and client reputation.',
        'Platform notifications' => 'Where platform alerts are sent.',
    ];

    private const ADMIN_TAGS = [
        'analytics' => 'Platform analytics', 'usage' => 'Platform analytics', 'reports' => 'Platform analytics', 'logs' => 'Platform logs', 'audit-logs' => 'Audit log',
        'dns' => 'DNS clusters', 'domains' => 'All domains', 'reconcile' => 'All domains', 'edges' => 'Edges', 'edge-cells' => 'Edges', 'edge-deployments' => 'Edges',
        'edge-routing' => 'Edges', 'edge-pools' => 'Edge pools', 'users' => 'Users', 'operations' => 'Platform operations', 'jobs' => 'Platform operations',
        'backups' => 'Backups', 'system' => 'System', 'fleet' => 'Fleet', 'updates' => 'Security updates', 'platform-rulesets' => 'Platform rulesets',
        'challenge-keys' => 'Platform security', 'client-reputation' => 'Platform security', 'notification-channels' => 'Platform notifications',
    ];

    public function handle(): int
    {
        $paths = [];
        $catalog = [];
        $describer = new OpenApiDescriber;
        collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
            ->sortBy(fn (Route $route): string => $route->uri().'|'.implode(',', $route->methods()))
            ->each(function (Route $route) use (&$catalog, &$paths, $describer): void {
                $path = '/'.substr($route->uri(), 4);
                foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                    $method = strtolower($method);
                    $action = $route->getActionName();
                    $operationId = str($path)
                        ->trim('/')
                        ->replace(['{', '}'], '')
                        ->replace('/', '.')
                        ->prepend($method.'.')
                        ->value();
                    $authenticated = in_array('auth:sanctum', $route->gatherMiddleware(), true);
                    $mutation = in_array($method, ['post', 'put', 'patch', 'delete'], true);
                    $idempotent = in_array('idempotent', $route->gatherMiddleware(), true);
                    $parameters = $this->pathParameters($path);
                    $rules = $describer->rules($route);
                    if ($method === 'get') {
                        foreach ($rules as $field => $list) {
                            if (! str_contains($field, '.') && ! in_array($field, ['cursor', 'filters'], true)) {
                                $parameters[] = array_filter(['name' => $field, 'in' => 'query', 'required' => $describer->isRequired($list), 'schema' => $describer->fieldSchema($list) ?: (object) []], fn ($value): bool => $value !== false);
                            }
                        }
                    }
                    if ($idempotent) {
                        $parameters[] = ['$ref' => '#/components/parameters/IdempotencyKey'];
                    }
                    if ($method === 'get' && $this->usesCursorPagination($path, $action)) {
                        $parameters[] = ['$ref' => '#/components/parameters/Cursor'];
                    }
                    if ($method === 'get' && preg_match('#^(/admin|/domains/\{domain\})/logs/#', $path) === 1) {
                        $parameters[] = ['$ref' => '#/components/parameters/LogFilters'];
                    }
                    $fields = $describer->responseFields($route);
                    $success = $fields === null ? ['$ref' => '#/components/responses/Success'] : $this->resourceResponse('Successful response.', $fields);
                    $responses = ['200' => $success];
                    if ($mutation) {
                        $responses += [
                            '201' => $fields === null ? ['$ref' => '#/components/responses/Created'] : $this->resourceResponse('A desired-state resource was created.', $fields),
                            '202' => ['$ref' => '#/components/responses/Accepted'],
                            '204' => ['description' => 'The mutation completed with no response body.'],
                        ];
                    }
                    if ($authenticated) {
                        $responses += [
                            '401' => ['$ref' => '#/components/responses/StableError'],
                            '403' => ['$ref' => '#/components/responses/StableError'],
                        ];
                    }
                    if ($mutation) {
                        $responses += [
                            '409' => ['$ref' => '#/components/responses/StableError'],
                            '422' => ['$ref' => '#/components/responses/ValidationError'],
                        ];
                    }
                    $body = $describer->schemaFromRules($rules);
                    $summary = $this->summary($method, $path, $action);
                    $paths[$path][$method] = array_filter([
                        'operationId' => $operationId,
                        'summary' => $summary,
                        'description' => $describer->description($route),
                        'tags' => [$this->tag($path)],
                        'security' => $authenticated ? [['bearerAuth' => []]] : null,
                        'parameters' => $parameters === [] ? null : $parameters,
                        'requestBody' => $mutation && $method !== 'delete' ? [
                            'required' => isset($body['required']),
                            'content' => ['application/json' => ['schema' => isset($body['properties'])
                                ? $body + ['additionalProperties' => true]
                                : ['type' => 'object', 'maxProperties' => 100, 'additionalProperties' => true]]],
                        ] : null,
                        'responses' => $responses,
                    ], fn ($value): bool => $value !== null);
                    $catalog[] = [
                        'group' => str_starts_with($path, '/admin/') ? 'Administrator' : ($authenticated ? 'Account' : 'Public'),
                        'method' => strtoupper($method),
                        'path' => $path,
                        'authenticated' => $authenticated,
                        'idempotent' => $idempotent,
                        'operation_id' => $operationId,
                        'summary' => $summary,
                    ];
                }
            });
        ksort($paths);

        $document = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'CDNFoundry Control Plane API',
                'version' => config('release.version'),
                'description' => implode("\n\n", [
                    'The control-plane API of a CDNFoundry installation. Every domain and platform task in the panels is available here, under the same policies.',
                    'Authenticate with a bearer token created on the **API tokens** page of either panel. A domain user\'s token reaches only the domains assigned to that account; an administrator\'s token also reaches the `/admin` endpoints.',
                    'Mutations accept an `Idempotency-Key` header. Work that changes DNS, edges, certificates, or the cache answers `202 Accepted` with an operation to follow. Lists use cursor pagination. Errors carry a stable `code`.',
                    'Request fields come from the validation rules in the code and response fields from its API resources. A field that is computed at run time is not listed; the conventions page explains the shared rules.',
                ]),
                'license' => ['name' => 'Apache-2.0', 'identifier' => 'Apache-2.0'],
            ],
            'externalDocs' => ['description' => 'API conventions', 'url' => 'https://cdnfoundry.github.io/CDNFoundry/reference/api/'],
            'servers' => [[
                'url' => 'https://{controlHost}/api',
                'description' => 'Your control plane',
                'variables' => ['controlHost' => ['default' => 'control.example.com', 'description' => 'The host name of your control plane.']],
            ]],
            'tags' => $this->tagList(),
            'x-tagGroups' => [
                ['name' => 'Account', 'tags' => array_values(array_unique(self::ACCOUNT_TAGS))],
                ['name' => 'Administrator', 'tags' => array_values(array_unique(self::ADMIN_TAGS))],
            ],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']],
                'parameters' => [
                    'IdempotencyKey' => [
                        'name' => 'Idempotency-Key', 'in' => 'header', 'required' => false,
                        'description' => 'UUID used to safely replay a mutation with the same method, path, and body.',
                        'schema' => ['type' => 'string', 'format' => 'uuid'],
                    ],
                    'LogFilters' => [
                        'name' => 'filters', 'in' => 'query', 'required' => false, 'style' => 'deepObject', 'explode' => true,
                        'description' => 'Typed log filters, all of which must match, as filters[0][field], filters[0][operator] and filters[0][value]. Fields depend on the log stream and the account type.',
                        'schema' => [
                            'type' => 'array', 'maxItems' => LogFilters::MAX_FILTERS,
                            'items' => [
                                'type' => 'object', 'required' => ['field', 'operator', 'value'], 'additionalProperties' => false,
                                'properties' => [
                                    'field' => ['type' => 'string', 'enum' => array_values(array_unique([...array_keys(LogFilters::fields('requests', true)), ...array_keys(LogFilters::fields('dns', true))]))],
                                    'operator' => ['type' => 'string', 'enum' => array_keys(LogFilters::OPERATORS)],
                                    'value' => ['type' => 'string', 'maxLength' => LogFilters::MAX_VALUE],
                                ],
                            ],
                        ],
                    ],
                    'Cursor' => [
                        'name' => 'cursor', 'in' => 'query', 'required' => false,
                        'description' => 'Opaque cursor returned by the preceding page.', 'schema' => ['type' => 'string', 'maxLength' => 2048],
                    ],
                ],
                'responses' => [
                    'Success' => [
                        'description' => 'Successful response.',
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/DataEnvelope']]],
                    ],
                    'Created' => [
                        'description' => 'A desired-state resource was created.',
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/DataEnvelope']]],
                    ],
                    'Accepted' => [
                        'description' => 'Asynchronous work was accepted.',
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/DataEnvelope']]],
                    ],
                    'StableError' => [
                        'description' => 'A stable machine-readable API error.',
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/StableError']]],
                    ],
                    'ValidationError' => [
                        'description' => 'The provided data is invalid.',
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ValidationError']]],
                    ],
                ],
                'schemas' => [
                    'DataEnvelope' => [
                        'type' => 'object', 'required' => ['data'],
                        'properties' => [
                            'data' => true,
                            'meta' => ['type' => 'object', 'additionalProperties' => true],
                            'links' => ['type' => 'object', 'additionalProperties' => true],
                        ],
                        'additionalProperties' => false,
                    ],
                    'StableError' => [
                        'type' => 'object', 'required' => ['message', 'code', 'details'],
                        'properties' => [
                            'message' => ['type' => 'string'], 'code' => ['type' => 'string'],
                            'details' => ['type' => 'object', 'additionalProperties' => true],
                        ],
                        'additionalProperties' => false,
                    ],
                    'ValidationError' => [
                        'type' => 'object',
                        'required' => ['message', 'code', 'errors'],
                        'properties' => [
                            'message' => ['type' => 'string'],
                            'code' => ['type' => 'string', 'const' => 'validation_failed'],
                            'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
        ];

        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
        $jsonPath = base_path('../docs/public/openapi.json');
        $markdownPath = base_path('../docs/reference/api/endpoints.md');
        $markdown = $this->endpointMarkdown($catalog);
        if ($this->option('check')) {
            if (! is_file($jsonPath) || file_get_contents($jsonPath) !== $json) {
                $this->error('docs/public/openapi.json is stale. Run php artisan cdnf:api:openapi.');

                return self::FAILURE;
            }
            if (! is_file($markdownPath) || file_get_contents($markdownPath) !== $markdown) {
                $this->error('docs/reference/api/endpoints.md is stale. Run php artisan cdnf:api:openapi.');

                return self::FAILURE;
            }

            $this->info('OpenAPI contract and endpoint catalog are current.');

            return self::SUCCESS;
        }

        file_put_contents($jsonPath, $json);
        file_put_contents($markdownPath, $markdown);
        $this->info('Generated docs/public/openapi.json and docs/reference/api/endpoints.md.');

        return self::SUCCESS;
    }

    private function endpointMarkdown(array $catalog): string
    {
        $lines = [
            '---',
            'title: API endpoint catalog',
            'description: Route-derived catalog of every CDNFoundry account and administrator API endpoint.',
            '---',
            '',
            '# API endpoint catalog',
            '',
            '::: info Read the response semantics',
            'Mutation endpoints may return an operation receipt before runtime activation.',
            "Use the endpoint's status and revision resources to distinguish accepted,",
            'active, failed, and last-valid state.',
            ':::',
            '',
            '<!-- Generated by php artisan cdnf:api:openapi. Do not edit by hand. -->',
            '',
            'All paths below are relative to `/api`. The catalog is generated from the Laravel route',
            'registry, and CI fails if it differs from the implementation. See [API conventions](index.md)',
            'for authentication, pagination, response, and retry behaviour.',
            '',
        ];

        foreach (['Public', 'Account', 'Administrator'] as $group) {
            $lines[] = "## {$group} endpoints";
            $lines[] = '';
            $lines[] = '| Method | Path | Summary | Bearer auth | Idempotency key | Operation ID |';
            $lines[] = '| --- | --- | --- | --- | --- | --- |';
            foreach (array_filter($catalog, fn (array $endpoint): bool => $endpoint['group'] === $group) as $endpoint) {
                $lines[] = sprintf(
                    '| `%s` | `%s` | %s | %s | %s | `%s` |',
                    $endpoint['method'],
                    $endpoint['path'],
                    str_replace('|', '\\|', $endpoint['summary']),
                    $endpoint['authenticated'] ? 'Required' : 'No',
                    $endpoint['idempotent'] ? 'Supported' : 'No',
                    $endpoint['operation_id'],
                );
            }
            $lines[] = '';
        }

        $lines[] = 'Download the machine-readable';
        $lines[] = '[OpenAPI 3.1 contract on dev](https://raw.githubusercontent.com/CDNFoundry/CDNFoundry/dev/docs/public/openapi.json).';
        $lines[] = '';

        return implode(PHP_EOL, $lines);
    }

    /**
     * @param  array{properties: array<string, array<string, mixed>>, list: bool}  $fields
     * @return array<string, mixed>
     */
    private function resourceResponse(string $description, array $fields): array
    {
        $item = ['type' => 'object', 'properties' => array_map(fn (array $schema): array|object => $schema === [] ? (object) [] : $schema, $fields['properties'])];

        return [
            'description' => $description,
            'content' => ['application/json' => ['schema' => [
                'type' => 'object', 'required' => ['data'],
                'properties' => [
                    'data' => $fields['list'] ? ['type' => 'array', 'items' => $item] : $item,
                    'meta' => ['type' => 'object', 'additionalProperties' => true],
                    'links' => ['type' => 'object', 'additionalProperties' => true],
                ],
            ]]],
        ];
    }

    /** @return list<array{name: string, description: string}> */
    private function tagList(): array
    {
        $tags = [];
        foreach ([self::ACCOUNT_TAGS, self::ADMIN_TAGS] as $index => $map) {
            foreach (array_unique($map) as $tag) {
                $tags[] = ['name' => $tag, 'description' => self::TAG_DESCRIPTIONS[$tag] ?? ''];
            }
        }

        return $tags;
    }

    private function tag(string $path): string
    {
        $segments = array_values(array_filter(explode('/', trim($path, '/')), fn (string $segment): bool => $segment !== ''));
        if (($segments[0] ?? '') === 'admin') {
            return self::ADMIN_TAGS[$segments[1] ?? ''] ?? 'System';
        }
        if (($segments[0] ?? '') === 'domains' && isset($segments[2])) {
            return self::ACCOUNT_TAGS[$segments[2]] ?? 'Domains';
        }

        return self::ACCOUNT_TAGS[$segments[0] ?? ''] ?? 'Domains';
    }

    /** A short summary from the HTTP method, the controller method, and the path. */
    private function summary(string $method, string $path, string $action): string
    {
        $name = str_contains($action, '@') ? Str::afterLast($action, '@') : '__invoke';
        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        if (($segments[0] ?? '') === 'admin') {
            array_shift($segments);
        }
        $verb = null;
        $last = end($segments) ?: '';
        $squash = fn (string $value): string => str_replace(['-', '_'], '', strtolower($value));
        if (isset(self::SUMMARIES[strtoupper($method).' '.$path])) {
            return self::SUMMARIES[strtoupper($method).' '.$path];
        }
        if ($method !== 'get' && ! in_array($name, ['index', 'show', 'store', 'update', 'destroy', '__invoke'], true) && $last !== '' && ! str_starts_with($last, '{')
            && (str_starts_with($squash($name), $squash($last)) || str_starts_with($squash($last), $squash($name)))) {
            $verb = $this->words(Str::snake($name));
            array_pop($segments);
        } elseif ($name === '__invoke' && $method !== 'get' && count($segments) >= 2 && ! str_starts_with($last, '{') && str_starts_with($segments[count($segments) - 2], '{')) {
            $verb = $this->words($last);
            array_pop($segments);
        }
        $item = str_starts_with((string) end($segments), '{') || str_starts_with($name, 'store');
        $phrase = $this->phrase($segments, $item);
        if ($verb !== null) {
            return Str::ucfirst(trim($this->withoutRepeat($verb, $phrase)));
        }
        $verb = match ($name) {
            'index' => $item ? 'Get' : 'List',
            'show' => 'Get',
            'store' => 'Create',
            'update' => 'Update',
            'destroy' => 'Delete',
            default => match ($method) {
                'get' => 'Get',
                'post' => $name === '__invoke' ? 'Run' : Str::ucfirst((string) preg_replace('/^store\b/', 'create', $this->words(Str::snake($name)))).'|',
                'put', 'patch' => 'Update',
                default => 'Delete',
            },
        };

        return str_ends_with($verb, '|') ? Str::ucfirst(trim($this->withoutRepeat(rtrim($verb, '|'), $phrase))) : Str::ucfirst(trim($verb.' '.$phrase));
    }

    /** "Drain cell" and "edge cell" read as "Drain edge cell": a verb phrase keeps only its verb when the object repeats its noun. */
    private function withoutRepeat(string $verb, string $phrase): string
    {
        $words = explode(' ', $verb);
        if (count($words) > 1 && in_array(strtolower(Str::singular((string) end($words))), array_map(fn (string $word): string => strtolower(Str::singular($word)), explode(' ', $phrase)), true)) {
            return $words[0].' '.$phrase;
        }

        return $verb.' '.$phrase;
    }

    /**
     * The object of a summary: the last path segment, with the segment before it as its owner or qualifier.
     *
     * @param  list<string>  $segments
     */
    private function phrase(array $segments, bool $item): string
    {
        $static = [];
        foreach ($segments as $index => $segment) {
            if (! str_starts_with($segment, '{')) {
                $static[] = ['name' => $segment, 'owner' => str_starts_with($segments[$index + 1] ?? '', '{')];
            }
        }
        $last = array_pop($static);
        if ($last === null) {
            return '';
        }
        $noun = $this->words($item ? Str::singular($last['name']) : $last['name']);
        $previous = array_pop($static);
        if ($previous === null) {
            return $noun;
        }
        if ($previous['owner']) {
            return $this->words(Str::singular($previous['name'])).' '.$noun;
        }
        if ($previous['name'] === 'logs') {
            return $this->words(Str::singular($last['name'])).' logs';
        }
        if (in_array($previous['name'], ['analytics', 'usage', 'volume', 'reports'], true)) {
            return $noun.' '.$this->words($previous['name']);
        }

        return $this->words($previous['name']).' '.$noun;
    }

    private function words(string $value): string
    {
        return collect(preg_split('/[-_ ]+/', strtolower($value)) ?: [])
            ->map(fn (string $word): string => self::ACRONYMS[$word] ?? $word)
            ->implode(' ');
    }

    private function pathParameters(string $path): array
    {
        preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $path, $matches);

        return collect($matches[1])->map(function (string $name): array {
            $schema = match ($name) {
                'operation', 'edge', 'purge', 'backup', 'job' => ['type' => 'string', 'format' => 'uuid'],
                'checksum' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'group' => ['type' => 'string', 'enum' => array_keys(config('platform.groups', []))],
                'scope' => ['type' => 'string', 'enum' => ['dns', 'edges', 'tls', 'purges', 'usage']],
                default => ['type' => 'integer', 'minimum' => 1],
            };

            return ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => $schema];
        })->all();
    }

    private function usesCursorPagination(string $path, string $action): bool
    {
        if (str_contains($action, '@index') || str_ends_with($action, '__invoke')) {
            return ! in_array($path, ['/nameservers'], true);
        }

        return collect(['deployments', 'failures', 'cells', 'revisions', 'tokens', 'domains', 'purges'])
            ->contains(fn (string $method): bool => str_ends_with($action, '@'.$method));
    }
}
