<?php

namespace App\Http\Controllers;

use App\Actions\DispatchCachePurge;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\AuditLog;
use App\Models\CachePurge;
use App\Models\Domain;
use App\Models\Operation;
use App\Support\CacheDecisionExplanation;
use App\Support\CachePolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CacheController extends Controller
{
    public function show(Domain $domain): JsonResponse
    {
        Gate::authorize('view', $domain);

        return response()->json(['data' => $this->state($domain)]);
    }

    /** A prediction from stored settings and rules. It contacts no edge or origin and changes nothing. */
    public function explain(Request $request, Domain $domain): JsonResponse
    {
        Gate::authorize('view', $domain);
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'method' => ['sometimes', 'string', Rule::in(CacheDecisionExplanation::METHODS)],
            'cookie_names' => ['sometimes', 'array', 'max:32'],
            'cookie_names.*' => ['string', 'regex:/^[A-Za-z0-9_.-]{1,63}$/'],
            'authorization' => ['sometimes', 'boolean'],
            'range' => ['sometimes', 'boolean'],
            'user_agent' => ['sometimes', 'string', 'max:256'],
            'country' => ['sometimes', 'string', 'size:2'],
            'response' => ['sometimes', 'array'],
            'response.status' => ['required_with:response', 'integer', 'between:100,599'],
            'response.cache_control' => ['sometimes', 'nullable', 'string', 'max:512'],
            'response.set_cookie' => ['sometimes', 'boolean'],
            'response.vary' => ['sometimes', 'nullable', 'string', 'max:512'],
            'response.content_length' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'response.expires_in_seconds' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        // A query string carries booleans as text.
        foreach (['authorization', 'range'] as $flag) {
            isset($data[$flag]) && $data[$flag] = filter_var($data[$flag], FILTER_VALIDATE_BOOL);
        }
        isset($data['response']['set_cookie']) && $data['response']['set_cookie'] = filter_var($data['response']['set_cookie'], FILTER_VALIDATE_BOOL);

        return response()->json(['data' => CacheDecisionExplanation::explain($domain, $data['method'] ?? 'GET', $data['url'], Arr::except($data, ['url', 'method', 'response']), $data['response'] ?? null)]);
    }

    public function update(Request $request, Domain $domain): JsonResponse
    {
        Gate::authorize('update', $domain);
        $input = [...CachePolicy::normalize($domain->cache_settings), ...$request->all()];
        if (array_key_exists('include_query_string', $input)) {
            $input['query_policy'] = $input['include_query_string'] ? 'include_all' : 'ignore_all';
            unset($input['include_query_string']);
        }
        $data = Validator::make($input, $this->rules())->validate();
        if (array_diff(array_keys($data['status_ttl_seconds']), array_keys(CachePolicy::DEFAULT_TTLS)) !== []) {
            throw ValidationException::withMessages(['status_ttl_seconds' => 'TTL policy may contain only approved HTTP status codes.']);
        }
        DB::transaction(function () use ($domain, $data, $request): void {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $locked->update(['cache_settings' => $data, 'revision' => $locked->revision + 1]);
            AuditLog::record($request->user(), 'cache.settings_updated', $locked, ['revision' => $locked->revision], $request->ip());
        });
        ReconcileEdgeDomain::dispatch($domain->id)->afterCommit();

        return $this->queued($request, $domain);
    }

    public function enableDevelopmentMode(Request $request, Domain $domain): JsonResponse
    {
        Gate::authorize('update', $domain);
        $data = $request->validate(['duration_minutes' => ['required', 'integer', 'between:1,1440']]);
        DB::transaction(function () use ($domain, $data, $request): void {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $locked->update(['cache_development_mode_until' => now()->addMinutes($data['duration_minutes']), 'revision' => $locked->revision + 1]);
            AuditLog::record($request->user(), 'cache.development_mode_enabled', $locked, ['expires_at' => $locked->cache_development_mode_until?->toIso8601String()], $request->ip());
        });
        ReconcileEdgeDomain::dispatch($domain->id)->afterCommit();

        return $this->queued($request, $domain);
    }

    public function disableDevelopmentMode(Request $request, Domain $domain): JsonResponse
    {
        Gate::authorize('update', $domain);
        DB::transaction(function () use ($domain, $request): void {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $locked->update(['cache_development_mode_until' => null, 'revision' => $locked->revision + 1]);
            AuditLog::record($request->user(), 'cache.development_mode_disabled', $locked, [], $request->ip());
        });
        ReconcileEdgeDomain::dispatch($domain->id)->afterCommit();

        return $this->queued($request, $domain);
    }

    public function purge(Request $request, Domain $domain): JsonResponse
    {
        Gate::authorize('update', $domain);
        $data = $request->validate(['type' => ['required', 'in:all,urls'], 'urls' => ['required_if:type,urls', 'prohibited_if:type,all', 'array', 'min:1', 'max:100'], 'urls.*' => ['string', 'max:2048', 'distinct']]);
        abort_if(strlen($request->getContent()) > 128 * 1024, 413, 'The purge payload exceeds 128 KiB.');
        $purge = DispatchCachePurge::execute($domain, $data['type'], $data['urls'] ?? [], $request->user(), $request->ip());

        return response()->json(['data' => $this->purgeData($purge), 'operation_id' => $purge->operation_id], 202);
    }

    public function purges(Domain $domain): JsonResponse
    {
        Gate::authorize('view', $domain);

        $page = CachePurge::query()->where('domain_id', $domain->id)->latest('created_at')->cursorPaginate(50);

        return response()->json(['data' => $page->getCollection()->map(fn (CachePurge $purge): array => $this->purgeData($purge))->all(), 'next_cursor' => $page->nextCursor()?->encode()]);
    }

    public function purgeStatus(Domain $domain, CachePurge $purge): JsonResponse
    {
        Gate::authorize('view', $domain);
        abort_unless($purge->domain_id === $domain->id, 404);

        return response()->json(['data' => $this->purgeData($purge)]);
    }

    public static function defaults(): array
    {
        return CachePolicy::defaults();
    }

    private function queued(Request $request, Domain $domain): JsonResponse
    {
        $operation = Operation::coalesceDomain('edge.domain_reconcile', $domain->id, $request->user()->id);

        return response()->json(['data' => [...$this->state($domain->refresh()), 'operation_id' => $operation->id, 'status' => $operation->status]], 202);
    }

    private function state(Domain $domain): array
    {
        return ['settings' => CachePolicy::normalize($domain->cache_settings), 'cache_epoch' => $domain->cache_epoch, 'development_mode_until' => $domain->cache_development_mode_until?->isFuture() ? $domain->cache_development_mode_until->toIso8601String() : null];
    }

    private function purgeData(CachePurge $purge): array
    {
        $tasks = $purge->tasks()->get(['edge_id', 'status', 'result', 'finished_at']);

        return [...$purge->only(['id', 'domain_id', 'type', 'cache_epoch', 'status', 'created_at']), 'operation_id' => $purge->operation_id, 'url_count' => count($purge->cache_keys ?? []), 'edges' => $tasks];
    }

    private function rules(): array
    {
        return CachePolicy::rules();
    }
}
