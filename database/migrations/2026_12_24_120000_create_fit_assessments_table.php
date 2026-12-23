<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fit_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('helper_task_id')->nullable()->constrained()->nullOnDelete();
            // What was compared, to tell when it is out of date.
            $table->char('profile_version', 64);
            $table->char('advert_hash', 64);
            $table->unsignedInteger('prompt_version');
            $table->json('rules');
            // Empty until the AI answers.
            $table->timestamp('assessed_at')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('recommendation')->nullable();
            $table->json('result')->nullable();
            $table->json('facts')->nullable();
            $table->string('provider', 32)->nullable();
            $table->string('model', 100)->nullable();
            $table->timestamps();

            $table->index(['job_posting_id', 'assessed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fit_assessments');
    }
};
