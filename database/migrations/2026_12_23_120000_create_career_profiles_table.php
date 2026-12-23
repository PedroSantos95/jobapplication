<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('career_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('career_facts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('career_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('parent_id')->nullable();
            $table->string('kind');
            $table->json('data');
            $table->unsignedInteger('position');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->foreign('parent_id')->references('id')->on('career_facts')->cascadeOnDelete();
            $table->index(['career_profile_id', 'kind', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('career_facts');
        Schema::dropIfExists('career_profiles');
    }
};
