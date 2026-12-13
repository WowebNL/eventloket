<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Request-level log for outgoing calls to integrations outside ZGW
     * (metadata only, never bodies or query strings). ZGW traffic keeps its own
     * log in zgw_request_logs.
     *
     * path is null when the integration carries a secret in its URL path (an
     * incoming webhook of a chat service), so only the host is kept.
     * status_code is null when no response was received at all, which
     * connection_failed then marks.
     */
    public function up(): void
    {
        Schema::create('integration_request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('integration', 100);
            $table->string('method', 10);
            $table->string('host');
            $table->text('path')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->boolean('failed')->default(false);
            $table->boolean('connection_failed')->default(false);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('municipality_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->index();

            $table->index(['integration', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_request_logs');
    }
};
