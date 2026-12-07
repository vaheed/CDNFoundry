<?php

namespace App\Filament\Admin\Pages;

use App\Ai\AssistantBudget;
use App\Ai\AssistantProviderEndpoint;
use App\Ai\ManageAssistantSettings;
use App\Models\AssistantSetting;
use App\Models\Operation;
use App\Models\User;
use App\Support\Impersonation;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** @property-read Schema $form */
class AssistantSettings extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-sliders-horizontal';

    protected static string|\UnitEnum|null $navigationGroup = 'Governance';

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Assistant settings';

    protected string $view = 'filament.admin.pages.assistant-settings';

    public array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isAdmin() && ! $user->isDisabled() && Impersonation::impersonatorId() === null;
    }

    public function mount(): void
    {
        $this->form->fill(AssistantSetting::query()->findOrFail(AssistantSetting::ID)->only([
            'model', 'enabled', 'admin_enabled', 'domain_enabled', 'external_sharing',
            'timeout_seconds', 'daily_requests', 'daily_user_requests', 'daily_tokens',
        ]));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('OpenAI-compatible endpoint'))->description($this->endpointDescription())->compact()->columns(2)->schema([
                TextInput::make('model')->label(__('Model'))->maxLength(128),
                TextInput::make('credential')->label(__('API key'))->password()->autocomplete('new-password')->maxLength(4096)
                    ->helperText(__('Leave blank to keep the key for the current endpoint.'))->columnSpanFull(),
                Toggle::make('external_sharing')->label(__('Allow the public endpoint to process assistant context'))
                    ->visible(fn (): bool => ! config('assistant.endpoint_address'))->dehydratedWhenHidden()->columnSpanFull(),
            ]),
            Section::make(__('Access'))->compact()->schema([
                Toggle::make('enabled')->label(__('Enable assistant')),
                Toggle::make('admin_enabled')->label(__('Allow administrators')),
                Toggle::make('domain_enabled')->label(__('Allow domain users')),
            ]),
            Section::make(__('Limits'))->compact()->columns(2)->schema([
                TextInput::make('timeout_seconds')->label(__('Request timeout (seconds)'))->required()->integer()->minValue(3)->maxValue(30),
                TextInput::make('daily_requests')->label(__('Daily requests'))->required()->integer()->minValue(1)->maxValue(10000),
                TextInput::make('daily_user_requests')->label(__('Daily requests per user'))->required()->integer()->minValue(1)->maxValue(10000),
                TextInput::make('daily_tokens')->label(__('Daily token budget'))->required()->integer()->minValue(1024)->maxValue(10000000),
            ]),
        ]);
    }

    public function save(ManageAssistantSettings $settings): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            $settings->save($actor, $this->form->getState());
        } catch (ValidationException $exception) {
            $this->showValidation($exception);

            return;
        } finally {
            $this->data['credential'] = null;
        }

        $this->mount();
        Notification::make()->success()->title(__('Assistant settings saved'))->send();
    }

    public function testConnection(ManageAssistantSettings $settings): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        $this->resetValidation();
        try {
            $settings->queueConnectionTest($actor);
        } catch (ValidationException $exception) {
            $this->showValidation($exception);
        }
    }

    public function connectionStatus(): ?string
    {
        abort_unless(self::canAccess(), 403);
        $operationId = AssistantSetting::query()->findOrFail(AssistantSetting::ID)->last_test_operation_id;

        return $operationId === null ? null : Operation::query()->whereKey($operationId)->value('status');
    }

    /** @return array{requests: int, tokens_reserved: int, failures: int, request_limit: int, token_limit: int, latency_ms: int|null}|null */
    protected function usageSummary(): ?array
    {
        abort_unless(self::canAccess(), 403);
        if (config('assistant.panel_conversations') !== true) {
            return null;
        }

        $setting = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $test = $setting->last_test_operation_id === null ? null : Operation::query()->find($setting->last_test_operation_id);
        $latency = $test?->result['latency_ms'] ?? null;

        return AssistantBudget::usageToday() + [
            'request_limit' => $setting->daily_requests,
            'token_limit' => $setting->daily_tokens,
            'latency_ms' => is_int($latency) ? $latency : null,
        ];
    }

    protected function getViewData(): array
    {
        return ['usage' => $this->usageSummary()];
    }

    private function endpointDescription(): string
    {
        try {
            return AssistantProviderEndpoint::configured()->url;
        } catch (RuntimeException) {
            return __('Set ASSISTANT_ENDPOINT_URL on the control plane.');
        }
    }

    private function showValidation(ValidationException $exception): void
    {
        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $this->addError(str_starts_with($field, 'data.') ? $field : "data.$field", $message);
            }
        }
    }
}
