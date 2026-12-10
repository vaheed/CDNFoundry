<?php

namespace App\Console\Commands;

use App\Support\LogFilters;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

class GenerateOpenApi extends Command
{
    protected $signature = 'cdnf:api:openapi {--check : Fail when the committed contract is stale}';

    protected $description = 'Generate the control-plane OpenAPI route contract';

    public function handle(): int
    {
        $paths = [];
        $catalog = [];
        collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
            ->sortBy(fn (Route $route): string => $route->uri().'|'.implode(',', $route->methods()))
            ->each(function (Route $route) use (&$catalog, &$paths): void {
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
                    if ($idempotent) {
                        $parameters[] = ['$ref' => '#/components/parameters/IdempotencyKey'];
                    }
                    if ($method === 'get' && $this->usesCursorPagination($path, $action)) {
                        $parameters[] = ['$ref' => '#/components/parameters/Cursor'];
                    }
                    if ($method === 'get' && preg_match('#^(/admin|/domains/\{domain\})/logs/#', $path) === 1) {
                        $parameters[] = ['$ref' => '#/components/parameters/LogFilters'];
                    }
                    $responses = ['200' => ['$ref' => '#/components/responses/Success']];
                    if ($mutation) {
                        $responses += [
                            '201' => ['$ref' => '#/components/responses/Created'],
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
                    $paths[$path][$method] = array_filter([
                        'operationId' => $operationId,
                        'tags' => [str_starts_with($path, '/admin/') ? 'Administrator' : 'Account'],
                        'security' => $authenticated ? [['bearerAuth' => []]] : null,
                        'parameters' => $parameters === [] ? null : $parameters,
                        'requestBody' => $mutation && $method !== 'delete' ? [
                            'required' => false,
                            'content' => ['application/json' => ['schema' => ['type' => 'object', 'maxProperties' => 100, 'additionalProperties' => true]]],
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
                    ];
                }
            });
        ksort($paths);

        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'CDNFoundry Control Plane API', 'version' => config('release.version')],
            'servers' => [['url' => '/api']],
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
            $lines[] = '| Method | Path | Bearer auth | Idempotency key | Operation ID |';
            $lines[] = '| --- | --- | --- | --- | --- |';
            foreach (array_filter($catalog, fn (array $endpoint): bool => $endpoint['group'] === $group) as $endpoint) {
                $lines[] = sprintf(
                    '| `%s` | `%s` | %s | %s | `%s` |',
                    $endpoint['method'],
                    $endpoint['path'],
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
