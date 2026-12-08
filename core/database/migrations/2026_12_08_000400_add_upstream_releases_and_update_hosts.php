<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The newest release of each upstream project as Fleet last saw it. Rebuilt by every check; nothing depends on it to serve.
        Schema::create('upstream_releases', function (Blueprint $table): void {
            $table->string('name', 16)->primary();
            $table->string('version', 20);
            $table->string('reference', 80)->nullable();
            $table->string('source_url', 200);
            $table->timestamp('released_at');
            $table->timestamp('checked_at');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE upstream_releases ADD CONSTRAINT upstream_releases_name CHECK (name IN ('crs', 'modsecurity', 'clamav'))");
        }
        // The image Fleet deployed for a request and how each host ended up.
        Schema::table('update_requests', function (Blueprint $table): void {
            $table->string('image', 200)->nullable();
            $table->json('hosts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('update_requests', function (Blueprint $table): void {
            $table->dropColumn(['image', 'hosts']);
        });
        Schema::dropIfExists('upstream_releases');
    }
};
