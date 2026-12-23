<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('linked_in_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('keywords');
            $table->string('location')->nullable();
            $table->boolean('remote')->default(false);
            $table->string('posted_within')->nullable();
            $table->foreignUlid('helper_task_id')->nullable()->constrained()->nullOnDelete();
            $table->json('outcomes');
            $table->boolean('has_more')->default(false);
            $table->timestamp('ran_at')->nullable();
            $table->timestamps();
        });

        Schema::table('job_postings', function (Blueprint $table) {
            // Null when the page did not say.
            $table->boolean('easy_apply')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('job_postings', fn (Blueprint $table) => $table->dropColumn('easy_apply'));
        Schema::dropIfExists('linked_in_searches');
    }
};
