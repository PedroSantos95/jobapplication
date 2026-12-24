<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Made by the page, so the same request twice makes one batch.
            $table->uuid('request_key');
            $table->timestamps();

            $table->unique(['user_id', 'request_key']);
        });

        Schema::create('application_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->nullable()->constrained()->nullOnDelete();
            $table->string('job_title');
            $table->string('job_company');
            $table->string('left_out', 32)->nullable();
            $table->timestamp('later_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('ai_provider', 32);
            $table->timestamp('resumes_at');
            $table->boolean('is_guess');

            $table->unique(['user_id', 'ai_provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_pauses');
        Schema::dropIfExists('application_batch_items');
        Schema::dropIfExists('application_batches');
    }
};
