<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('question_key', 64);
            $table->string('kind', 16);
            // Encrypted, as answers may say anything about the person.
            $table->text('question');
            $table->mediumText('values');
            $table->timestamps();

            $table->unique(['user_id', 'question_key']);
        });

        Schema::create('linked_in_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('application_file_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('helper_task_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome', 32)->nullable();
            $table->mediumText('questions')->nullable();
            $table->mediumText('answers')->nullable();
            $table->mediumText('form')->nullable();
            $table->char('confirmed_hash', 64)->nullable();
            $table->timestamp('permitted_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });

        Schema::table('linked_in_accounts', function (Blueprint $table) {
            $table->boolean('send_without_review')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('linked_in_accounts', fn (Blueprint $table) => $table->dropColumn('send_without_review'));
        Schema::dropIfExists('linked_in_submissions');
        Schema::dropIfExists('saved_answers');
    }
};
