<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_feeds', function (Blueprint $table) {
            $table->id();
            $table->string('source')->unique();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('problem')->nullable();
            $table->json('counts')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('job_archives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->timestamp('archived_at');

            $table->unique(['user_id', 'job_posting_id']);
        });

        // Every job so far belongs to one person and stays theirs.
        DB::table('job_archives')->insertUsing(
            ['user_id', 'job_posting_id', 'archived_at'],
            DB::table('job_postings')->select(['user_id', 'id', 'archived_at'])->whereNotNull('archived_at'),
        );

        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'archived_at', 'created_at']);
            $table->dropColumn('archived_at');
        });

        Schema::table('job_postings', function (Blueprint $table) {
            // Empty in a shared job.
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('job_feed_id')->nullable()->constrained();
            $table->timestamp('closed_at')->nullable();

            $table->unique(['job_feed_id', 'external_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * The shared jobs are deleted, because without this nobody could own them.
     * Applications keep their own copy of the advert.
     */
    public function down(): void
    {
        DB::table('job_postings')->whereNull('user_id')->delete();

        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropUnique(['job_feed_id', 'external_id']);
            $table->dropConstrainedForeignId('job_feed_id');
            $table->dropColumn('closed_at');
        });

        Schema::table('job_postings', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
            $table->timestamp('archived_at')->nullable();
            $table->index(['user_id', 'archived_at', 'created_at']);
        });

        DB::table('job_archives')->orderBy('id')->each(fn (object $archive) => DB::table('job_postings')
            ->where('id', $archive->job_posting_id)
            ->update(['archived_at' => $archive->archived_at]));

        Schema::dropIfExists('job_archives');
        Schema::dropIfExists('job_feeds');
    }
};
