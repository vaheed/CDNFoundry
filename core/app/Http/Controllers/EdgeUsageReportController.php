<?php

namespace App\Http\Controllers;

use App\Support\UsageCounterLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Receives the sequenced counter reports a cell journals and its agent sends. Every report in the request is answered, so the agent
 * can drop it from its journal: a report that is accepted, a duplicate, and a report that can never be accepted are all final answers.
 * A report is never retried after a rejection, and the ledger shows the interval as a gap or a lost interval, never as zero.
 */
class EdgeUsageReportController extends Controller
{
    public const MAXIMUM_REPORTS = 24;

    public function store(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $request->validate(['reports' => ['required', 'array', 'min:1', 'max:'.self::MAXIMUM_REPORTS]]);
        $answers = [];
        foreach (array_values($request->input('reports')) as $report) {
            $answers[] = $this->one($edge, is_array($report) ? $report : []);
        }

        return response()->json(['data' => ['results' => $answers]]);
    }

    /** @param array<string, mixed> $report */
    private function one($edge, array $report): array
    {
        $identity = ['cell' => (string) ($report['cell'] ?? ''), 'generation' => (string) ($report['generation'] ?? ''), 'sequence' => (int) ($report['sequence'] ?? 0)];
        $valid = Validator::make($report, [
            'cell' => ['required', 'regex:/^cell-(0[1-9]|[12][0-9]|3[0-2])$/'],
            'generation' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'sequence' => ['required', 'integer', 'min:1'],
            'bucket_start' => ['required', 'integer', 'min:0'],
            'partial' => ['sometimes', 'boolean'], 'lost' => ['sometimes', 'boolean'],
            'domains' => ['sometimes', 'array', 'max:'.UsageCounterLedger::MAXIMUM_DOMAINS],
            'unattributed' => ['sometimes', 'array'],
        ]);
        if ($valid->fails() || ! $this->countsAreValid($report['domains'] ?? [], $report['unattributed'] ?? [])) {
            return [...$identity, 'result' => 'rejected', 'code' => 'usage_report_invalid'];
        }
        try {
            $outcome = UsageCounterLedger::ingest(
                $edge, 'cell', $report['cell'], $report['generation'], (int) $report['sequence'], (int) $report['bucket_start'],
                (bool) ($report['lost'] ?? false), (bool) ($report['partial'] ?? false), $report['domains'] ?? [], $report['unattributed'] ?? [],
            );
        } catch (InvalidArgumentException $exception) {
            Log::warning('usage report rejected', ['edge_id' => $edge->id, 'cell' => $identity['cell'], 'code' => $exception->getMessage()]);

            return [...$identity, 'result' => 'rejected', 'code' => $exception->getMessage()];
        }

        return [...$identity, 'result' => $outcome['status']];
    }

    /** @param array<mixed> $domains @param array<mixed> $unattributed */
    private function countsAreValid(array $domains, array $unattributed): bool
    {
        $short = array_values(UsageCounterLedger::MEASURES);
        foreach ($domains as $key => $values) {
            if (! ctype_digit((string) $key) || ! is_array($values)) {
                return false;
            }
            foreach ($values as $name => $value) {
                if (! in_array($name, $short, true) || ! is_int($value) || $value < 0 || $value > 9007199254740991) {
                    return false;
                }
            }
        }
        foreach ($unattributed as $name => $value) {
            if (! in_array($name, $short, true) || ! is_int($value) || $value < 0 || $value > 9007199254740991) {
                return false;
            }
        }

        return true;
    }
}
