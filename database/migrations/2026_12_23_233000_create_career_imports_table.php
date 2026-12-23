<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('career_imports', function (Blueprint $table) {
            $table->id();
            // One at a time.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('helper_task_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('career_proposals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('career_import_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('parent_id')->nullable();
            $table->foreignUlid('parent_fact_id')->nullable()->constrained('career_facts')->cascadeOnDelete();
            $table->string('kind');
            $table->json('data');
            $table->text('quote')->nullable();
            $table->boolean('edited')->default(false);
            $table->unsignedInteger('position');
            $table->timestamps();

            $table->foreign('parent_id')->references('id')->on('career_proposals')->cascadeOnDelete();
            $table->index(['career_import_id', 'kind', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('career_proposals');
        Schema::dropIfExists('career_imports');
    }
};
