<?php

namespace App\Filament\Admin\Pages;

use App\Ai\AssistantBudget;
use App\Ai\ManageAssistantSettings;
use App\Models\AssistantSetting;
use App\Models\Operation;
use App\Models\User;
use App\Support\FilamentHelp;
use App\Support\Impersonation;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/** @property-read Schema $form */
class AssistantSettings extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-sparkle';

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
            'endpoint_url', 'endpoint_address', 'model', 'enabled', 'admin_enabled', 'domain_enabled', 'external_sharing',
            'timeout_seconds', 'daily_requests', 'daily_user_requests', 'daily_tokens',
        ]));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('OpenAI-compatible endpoint'))->compact()->columns(2)->schema([
                TextInput::make('endpoint_url')->label(FilamentHelp::label(__('Endpoint URL'), __('Base URL of an OpenAI-compatible API, up to and including its version path.')))->url()->maxLength(255)
                    ->placeholder('https://inference.example.com/v1')->columnSpanFull(),
                TextInput::make('endpoint_address')->label(__('Private IP address'))->maxLength(45)->placeholder('10.0.0.20')
                    ->helperText(__('Leave blank for a public endpoint.')),
                TextInput::make('model')->label(FilamentHelp::label(__('Model'), __('Model name exactly as the endpoint lists it.')))->maxLength(128)->placeholder('qwen3-8b-instruct'),
                TextInput::make('credential')->label(__('API key'))->password()->autocomplete('new-password')->maxLength(4096)
                    ->helperText(__('Leave blank to keep the key for the current endpoint.'))->columnSpanFull(),
                Toggle::make('external_sharing')->label(FilamentHelp::label(__('Allow the public endpoint to process assistant context'), __('A public endpoint receives the questions and the platform figures used to answer them.')))->columnSpanFull(),
            ]),
            Section::make(__('Access'))->compact()->schema([
                Toggle::make('enabled')->label(FilamentHelp::label(__('Enable assistant'), __('Turns the assistant on or off for everyone.'))),
                Toggle::make('admin_enabled')->label(FilamentHelp::label(__('Allow administrators'), __('Administrators can ask about the platform and any domain.'))),
                Toggle::make('domain_enabled')->label(FilamentHelp::label(__('Allow domain users'), __('Domain users can ask only about their assigned domains.'))),
            ]),
            Section::make(__('Limits'))->compact()->columns(2)->schema([
                TextInput::make('timeout_seconds')->label(FilamentHelp::label(__('Request timeout (seconds)'), __('How long one reply may take, from 3 to 30 seconds.')))->placeholder('15')->required()->integer()->minValue(3)->maxValue(30),
                TextInput::make('daily_requests')->label(FilamentHelp::label(__('Daily requests'), __('Most replies for the whole platform in one UTC day.')))->placeholder('100')->required()->integer()->minValue(1)->maxValue(10000),
                TextInput::make('daily_user_requests')->label(FilamentHelp::label(__('Daily requests per user'), __('Most replies one person can ask for in one UTC day. It cannot exceed the platform limit.')))->placeholder('10')->required()->integer()->minValue(1),
                TextInput::make('daily_tokens')->label(FilamentHelp::label(__('Daily token budget'), __('Most model tokens reserved for the whole platform in one UTC day.')))->placeholder('100000')->required()->integer()->minValue(1024)->maxValue(10000000),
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

    /** @return array{requests: int, tokens_reserved: int, failures: int, request_limit: int, token_limit: int, latency_ms: int|null, reply_duration_ms: int|null}|null */
    protected function usageSummary(): ?array
    {
        abort_unless(self::canAccess(), 403);
        if (config('assistant.panel_conversations') !== true) {
            return null;
        }

        $setting = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $test = $setting->last_test_operation_id === null ? null : Operation::query()->find($setting->last_test_operation_id);
        $latency = $test?->result['latency_ms'] ?? null;
        $lastReply = Operation::query()->where('type', AssistantBudget::REPLY)
            ->where('created_at', '>=', now('UTC')->startOfDay())
            ->where('status', 'succeeded')->whereNotNull('finished_at')
            ->orderByDesc('finished_at')->orderByDesc('id')->first(['created_at', 'finished_at']);

        return AssistantBudget::usageToday() + [
            'request_limit' => $setting->daily_requests,
            'token_limit' => $setting->daily_tokens,
            'latency_ms' => is_int($latency) ? $latency : null,
            'reply_duration_ms' => $lastReply?->created_at !== null && $lastReply->finished_at !== null
                ? max(0, (int) $lastReply->created_at->diffInMilliseconds($lastReply->finished_at)) : null,
        ];
    }

    protected function getViewData(): array
    {
        return ['usage' => $this->usageSummary()];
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
