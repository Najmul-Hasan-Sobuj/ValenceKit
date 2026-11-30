<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mcp_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->string('token_used')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->onDelete('set null');
            $table->foreignId('admin_id')
                ->nullable()
                ->constrained('admins')
                ->nullOnDelete();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('endpoint')->nullable();
            $table->string('tool_name')->nullable();
            $table->string('auth_method')->default('sanctum');
            $table->string('oauth_client_id')->nullable();
            $table->json('scopes')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->boolean('mcp_is_error')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->uuid('request_id')->nullable()->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mcp_usage_logs');
    }
};
