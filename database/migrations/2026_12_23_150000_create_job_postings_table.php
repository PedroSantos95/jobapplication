<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->string('external_id')->nullable();
            $table->string('url', 2048)->nullable();
            $table->string('normalized_url', 2048)->nullable();
            $table->string('title');
            $table->string('company');
            $table->string('location')->nullable();
            $table->char('country', 2)->nullable();
            $table->string('work_mode')->nullable();
            $table->string('contract_type')->nullable();
            $table->decimal('salary_min', 12, 2)->nullable();
            $table->decimal('salary_max', 12, 2)->nullable();
            $table->char('salary_currency', 3)->nullable();
            $table->string('salary_period')->nullable();
            $table->char('language', 2)->nullable();
            $table->text('description');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'source', 'external_id']);
            $table->unique(['user_id', 'normalized_url']);
            $table->index(['user_id', 'archived_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_postings');
    }
};
