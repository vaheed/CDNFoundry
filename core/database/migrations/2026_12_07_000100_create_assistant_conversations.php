<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained('domains')->cascadeOnDelete();
            $table->boolean('administrator');
            $table->timestampsTz();
            $table->index(['actor_id', 'updated_at']);
        });

        Schema::create('assistant_turns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('assistant_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('operation_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->uuid('request_id');
            $table->unsignedBigInteger('provider_revision');
            $table->string('topic', 24);
            $table->string('status', 16)->default('pending');
            $table->text('question');
            $table->text('answer')->nullable();
            $table->string('error', 48)->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->unique(['assistant_conversation_id', 'request_id']);
            $table->index(['assistant_conversation_id', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index('created_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE assistant_turns ADD CONSTRAINT assistant_turns_state_valid CHECK (
                provider_revision >= 1 AND topic IN ('documentation','domain','traffic','platform')
                AND status IN ('pending','running','succeeded','failed','cancelled')
                AND (status = 'succeeded') = (answer IS NOT NULL)
                AND (status IN ('succeeded','failed','cancelled')) = (finished_at IS NOT NULL)
            )");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_turns');
        Schema::dropIfExists('assistant_conversations');
    }
};
