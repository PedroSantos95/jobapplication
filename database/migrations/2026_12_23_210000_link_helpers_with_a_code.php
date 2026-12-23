<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('helpers', function (Blueprint $table) {
            $table->string('version', 32)->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });

        Schema::create('helper_link_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('helper_link_codes');

        Schema::table('helpers', function (Blueprint $table) {
            $table->dropColumn(['version', 'last_seen_at']);
        });
    }
};
