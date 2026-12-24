<?php

use App\Models\JobPosting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            // Worked out from the other columns by the model.
            $table->mediumText('search_text')->nullable();
            $table->text('search_place')->nullable();
            $table->decimal('yearly_salary', 14, 2)->nullable();
            $table->char('match_key', 32)->nullable()->index();
            // The ID of one of the jobs that are the same. Empty for a job alone.
            $table->unsignedBigInteger('group_id')->nullable()->index();
            // All that the list reads without filters. The date comes early so
            // a search in the text goes through the table in order.
            $table->index(['closed_at', 'created_at', 'expires_at', 'user_id', 'job_feed_id', 'group_id'], 'job_postings_list_index');
        });

        // The next import groups the jobs that are already here.
        DB::table('job_postings')->orderBy('id')->chunkById(200, function ($jobs): void {
            foreach ($jobs as $job) {
                DB::table('job_postings')->where('id', $job->id)->update(JobPosting::derived((array) $job));
            }
        });

        Schema::create('job_separations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();

            $table->unique(['user_id', 'job_posting_id']);
        });

        Schema::create('saved_job_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->json('filters');
            // Jobs with a higher ID came after the last visit.
            $table->unsignedBigInteger('last_seen_job_id');
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_job_searches');
        Schema::dropIfExists('job_separations');

        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropIndex('job_postings_list_index');
            $table->dropIndex(['match_key']);
            $table->dropIndex(['group_id']);
        });
        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropColumn(['search_text', 'search_place', 'yearly_salary', 'match_key', 'group_id']);
        });
    }
};
