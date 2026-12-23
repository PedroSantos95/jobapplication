<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_drafts', function (Blueprint $table) {
            $table->unsignedInteger('edited_from')->nullable();
            $table->string('request', 300)->nullable();
        });

        Schema::create('application_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('application_draft_id')->constrained()->cascadeOnDelete();
            $table->char('content_hash', 64);
            $table->timestamp('approved_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_approvals');

        Schema::table('application_drafts', function (Blueprint $table) {
            $table->dropColumn(['edited_from', 'request']);
        });
    }
};
