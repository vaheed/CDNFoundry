<?php

namespace App\Ai\Tools;

use App\Ai\AssistantDocumentation;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final readonly class SearchAssistantDocumentation implements Tool
{
    public function __construct(private AssistantDocumentation $documentation, private int $actorId) {}

    public function description(): string
    {
        return 'Search the CDNFoundry documentation shipped with this release for product guidance.';
    }

    public function handle(Request $request): string
    {
        $validated = Validator::validate(['arguments' => $request->all()], [
            'arguments' => ['required', 'array:query'],
            'arguments.query' => ['required', 'string', 'max:240'],
        ]);
        $actor = User::query()->find($this->actorId);
        $matches = $actor === null ? [] : $this->documentation->search($actor, $validated['arguments']['query']);

        return json_encode(['results' => $matches], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['query' => $schema->string()->max(240)->required()];
    }
}
