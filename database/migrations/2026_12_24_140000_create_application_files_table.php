<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_draft_id')->constrained()->cascadeOnDelete();
            $table->string('document', 16);
            $table->char('content_hash', 64);
            $table->string('template', 32);
            $table->string('name');
            $table->mediumText('body');
            $table->timestamp('created_at');

            $table->unique(['application_draft_id', 'document', 'content_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_files');
    }
};
