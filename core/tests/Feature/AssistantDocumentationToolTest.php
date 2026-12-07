<?php

namespace Tests\Feature;

use App\Ai\AssistantDocumentation;
use App\Ai\AssistantScope;
use App\Ai\Tools\SearchAssistantDocumentation;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class AssistantDocumentationToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_rechecks_permissions_between_calls_and_rejects_model_supplied_identity(): void
    {
        $docs = Storage::fake('assistant-docs');
        $docs->put('reference/platform-settings.md', "# Platform settings\n\nCapacity budgets are managed here.\n");
        config(['assistant.documentation_path' => $docs->path(''), 'assistant.documentation_version' => '2.3.2-fixture']);
        $admin = User::factory()->admin()->create();
        $tool = new SearchAssistantDocumentation(app(AssistantDocumentation::class), AssistantScope::forPanelUser($admin));
        $request = new Request(['query' => 'capacity budgets']);

        $this->assertSame('/reference/platform-settings', json_decode($tool->handle($request), true)['results'][0]['page']);
        $admin->update(['type' => UserType::User]);
        $this->assertSame(['results' => []], json_decode($tool->handle($request), true));

        $this->expectException(ValidationException::class);
        $tool->handle(new Request(['query' => 'capacity budgets', 'actor_id' => $admin->id, 'role' => 'admin']));
    }
}
