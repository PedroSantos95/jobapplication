<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_feeds', function (Blueprint $table) {
            // Empty text and not null, because a unique key lets nulls repeat.
            $table->string('board')->default('');
            $table->string('board_key')->default('');
            $table->string('name')->nullable();

            $table->dropUnique(['source']);
            $table->unique(['source', 'board_key']);
        });

        Schema::create('followed_companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_feed_id')->constrained();
            $table->timestamps();

            $table->unique(['user_id', 'job_feed_id']);
            $table->index('job_feed_id');
        });
    }

    /**
     * The jobs of companies are deleted, because without this nothing keeps
     * them up to date. Applications keep their own copy of the advert.
     */
    public function down(): void
    {
        Schema::dropIfExists('followed_companies');

        $feeds = DB::table('job_feeds')->where('board_key', '!=', '');
        DB::table('job_postings')->whereIn('job_feed_id', (clone $feeds)->select('id'))->delete();
        $feeds->delete();

        Schema::table('job_feeds', function (Blueprint $table) {
            $table->dropUnique(['source', 'board_key']);
            $table->unique('source');
        });
        Schema::table('job_feeds', function (Blueprint $table) {
            $table->dropColumn(['board', 'board_key', 'name']);
        });
    }
};
