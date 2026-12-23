<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('linked_in_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connected_helper_id')->nullable()->constrained('helpers')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_reason')->nullable();
            $table->unsignedInteger('searches_per_day')->default(10);
            $table->unsignedInteger('applications_per_day')->default(5);
            $table->date('usage_day')->nullable();
            $table->unsignedInteger('searches_used')->default(0);
            $table->unsignedInteger('applications_used')->default(0);
            $table->unsignedBigInteger('turn')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('linked_in_accounts');
    }
};
