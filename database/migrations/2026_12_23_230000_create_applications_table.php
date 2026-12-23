<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('helper_tasks', function (Blueprint $table) {
            $table->string('ai_provider', 32)->nullable();
            $table->string('ai_model', 100)->nullable();
        });

        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('helper_task_id')->nullable()->constrained()->nullOnDelete();
            $table->string('state');
            $table->char('language', 2);
            $table->string('job_title');
            $table->string('job_company');
            $table->string('job_url', 2048)->nullable();
            $table->text('job_description');
            $table->timestamps();

            $table->unique(['user_id', 'job_posting_id']);
        });

        Schema::create('application_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->char('language', 2);
            $table->json('content');
            $table->json('facts');
            $table->unsignedInteger('prompt_version');
            $table->string('provider', 32)->nullable();
            $table->string('model', 100)->nullable();
            $table->timestamps();

            $table->unique(['application_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_drafts');
        Schema::dropIfExists('applications');

        Schema::table('helper_tasks', function (Blueprint $table) {
            $table->dropColumn(['ai_provider', 'ai_model']);
        });
    }
};
