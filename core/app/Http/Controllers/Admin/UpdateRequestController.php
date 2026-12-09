<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UpdateRequest;
use App\Support\InstalledSecurityVersions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UpdateRequestController extends Controller
{
    public function index(): JsonResponse
    {
        $installed = InstalledSecurityVersions::summary();

        return response()->json([
            'data' => UpdateRequest::query()->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(100),
            'installed' => $installed,
            'upstream' => InstalledSecurityVersions::upstream($installed),
            'compatibility' => InstalledSecurityVersions::compatibility($installed),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'component' => ['required', Rule::in(array_keys(UpdateRequest::COMPONENTS))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $update = UpdateRequest::open($data['component'], $data['note'] ?? null, $request->user(), $request->ip());
        if ($update === null) {
            return response()->json([
                'message' => 'This component already has an unfinished update request.', 'code' => 'update_already_open', 'details' => (object) [],
            ], 409);
        }

        return response()->json(['data' => $update->refresh()], 201);
    }

    public function cancel(Request $request, UpdateRequest $update): JsonResponse
    {
        if (! $update->transition('cancelled', [], $request->user(), $request->ip())) {
            return response()->json([
                'message' => 'Only a waiting or failed request can be cancelled.', 'code' => 'update_not_cancellable', 'details' => (object) [],
            ], 409);
        }

        return response()->json(['data' => $update]);
    }
}
