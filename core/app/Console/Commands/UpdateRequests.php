<?php

namespace App\Console\Commands;

use App\Models\UpdateRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** The database side of `cdnfoundry-fleet updates`. Fleet runs it on the control node over SSH. */
class UpdateRequests extends Command
{
    protected $signature = 'cdnf:updates
        {action : list|report}
        {id? : Update request}
        {--status= : deploying|succeeded|failed|rejected|rolled_back}
        {--release= : Release Fleet deployed}
        {--manifest= : SHA-256 of the signed release manifest}
        {--detail= : Short outcome}
        {--ruleset= : Rule engine and rule set commits of a deployed edge image, as JSON}';

    protected $description = 'Read update requests and record what Fleet did (used by cdnfoundry-fleet)';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'list' => $this->list(),
            'report' => $this->report(),
            default => $this->fail('Unknown action.'),
        };
    }

    private function list(): int
    {
        $this->line((string) json_encode(UpdateRequest::query()->whereIn('status', UpdateRequest::OPEN)->orderBy('created_at')
            ->get(['id', 'component', 'status', 'note', 'release', 'created_at'])->toArray()));

        return self::SUCCESS;
    }

    private function report(): int
    {
        $input = ['id' => $this->argument('id'), 'status' => $this->option('status'), 'release' => $this->option('release'),
            'manifest_sha256' => $this->option('manifest'), 'detail' => $this->option('detail'),
            'ruleset' => $this->option('ruleset') === null ? null : json_decode((string) $this->option('ruleset'), true, 2)];
        if ($this->option('ruleset') !== null && $input['ruleset'] === null) {
            $this->error('The ruleset is not valid JSON.');

            return self::FAILURE;
        }
        $validator = Validator::make($input, [
            'id' => ['required', 'uuid'],
            // Cancelling belongs to the administrator who asked, so Fleet cannot report it.
            'status' => ['required', Rule::in(['deploying', 'succeeded', 'failed', 'rejected', 'rolled_back'])],
            'release' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._+-]+$/'],
            'manifest_sha256' => ['nullable', 'regex:/^[a-f0-9]{64}$/'],
            'detail' => ['nullable', 'string', 'max:500'],
            'ruleset' => ['nullable', 'array:crs,modsecurity'],
            'ruleset.crs' => ['required_with:ruleset', 'regex:/^[a-f0-9]{40}$/'],
            'ruleset.modsecurity' => ['required_with:ruleset', 'regex:/^[a-f0-9]{40}$/'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }
        $update = UpdateRequest::query()->find($input['id']);
        if ($update === null || ! $update->transition($input['status'], ['release' => $input['release'], 'manifest_sha256' => $input['manifest_sha256'], 'detail' => $input['detail'], 'ruleset' => $input['ruleset']], null)) {
            $this->error($update === null ? 'No such update request.' : "A {$update->status} request cannot become {$input['status']}.");

            return self::FAILURE;
        }
        $this->line($update->status);

        return self::SUCCESS;
    }
}
