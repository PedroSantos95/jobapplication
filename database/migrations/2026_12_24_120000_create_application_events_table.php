<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('from_state')->nullable();
            $table->string('to_state');
            $table->string('source', 16);
            $table->foreignId('corrects_id')->nullable()->constrained('application_events')->cascadeOnDelete();
            $table->string('sent_via', 16)->nullable();
            $table->timestamp('interview_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
        });

        // Applications from before the history start it with what is known.
        DB::table('applications')->orderBy('id')->each(function (object $application): void {
            $event = [
                'user_id' => $application->user_id, 'application_id' => $application->id,
                'kind' => 'change', 'source' => 'user', 'recorded_at' => now(),
            ];
            DB::table('application_events')->insert([
                ...$event, 'from_state' => null, 'to_state' => 'draft', 'occurred_at' => $application->created_at,
            ]);

            if ($application->state !== 'draft') {
                DB::table('application_events')->insert([
                    ...$event, 'from_state' => 'draft', 'to_state' => $application->state, 'occurred_at' => $application->updated_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_events');
    }
};
