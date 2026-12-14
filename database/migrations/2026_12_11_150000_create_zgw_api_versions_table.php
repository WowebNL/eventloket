<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The last API version a ZGW API reported, per ZGW connection and API,
     * read from the API-version header of its responses. One row per pair,
     * overwritten when a newer observation comes in.
     */
    public function up(): void
    {
        Schema::create('zgw_api_versions', function (Blueprint $table) {
            $table->id();
            $table->string('connection');
            $table->string('api', 32);
            $table->string('version', 32);
            $table->timestamp('observed_at');

            $table->unique(['connection', 'api']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zgw_api_versions');
    }
};
