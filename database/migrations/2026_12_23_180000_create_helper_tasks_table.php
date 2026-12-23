<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('helpers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->char('token_hash', 64)->unique();
            $table->timestamps();
        });

        Schema::create('helper_tasks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->unsignedInteger('version');
            $table->string('capability');
            $table->string('executor');
            $table->string('state');
            $table->longText('input')->nullable();
            $table->longText('result')->nullable();
            $table->string('error_code')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts');
            $table->foreignId('helper_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('submission_started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('helper_tasks');
        Schema::dropIfExists('helpers');
    }
};
