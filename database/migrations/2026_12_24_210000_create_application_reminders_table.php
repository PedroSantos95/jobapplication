<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->foreignId('event_id')->nullable()->constrained('application_events')->cascadeOnDelete();
            $table->date('remind_on')->nullable();
            $table->text('note')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            // One decision for each automatic one. Those of the person have no event.
            $table->unique(['application_id', 'kind', 'event_id']);
            $table->index(['user_id', 'kind', 'outcome', 'remind_on']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Empty until the person chooses.
            $table->unsignedTinyInteger('follow_up_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('follow_up_days');
        });

        Schema::dropIfExists('application_reminders');
    }
};
