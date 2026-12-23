<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * On a database of its own, because SQLite can only rebuild a table that
 * others point to outside a transaction.
 */
class JobFeedMigrationTest extends TestCase
{
    public function test_going_back_takes_only_the_companies_away(): void
    {
        config(['database.connections.apart' => [...config('database.connections.sqlite'), 'database' => ':memory:']]);
        DB::setDefaultConnection('apart');
        $this->artisan('migrate', ['--database' => 'apart'])->assertSuccessful();
        $migration = require database_path('migrations/2026_12_24_190000_follow_companies.php');
        $user = DB::table('users')->insertGetId(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'x']);

        foreach (['itjobs' => '', 'lever' => 'exemplo'] as $source => $board) {
            $feed = DB::table('job_feeds')->insertGetId(['source' => $source, 'board' => $board, 'board_key' => $board]);
            DB::table('job_postings')->insert(['job_feed_id' => $feed, 'external_id' => '1', 'source' => $source, 'title' => 'T', 'company' => 'E', 'description' => 'D']);
        }

        DB::table('followed_companies')->insert(['user_id' => $user, 'job_feed_id' => $feed]);

        $migration->down();
        $this->assertSame(['itjobs'], DB::table('job_feeds')->pluck('source')->all());
        $this->assertSame(['itjobs'], DB::table('job_postings')->pluck('source')->all());

        $migration->up();
        $this->assertDatabaseHas('job_feeds', ['source' => 'itjobs', 'board_key' => '']);
        $this->assertSame([], DB::select('pragma foreign_key_check'));
    }

    public function test_jobs_archives_and_what_points_to_them_survive_both_ways(): void
    {
        config(['database.connections.apart' => [...config('database.connections.sqlite'), 'database' => ':memory:']]);
        DB::setDefaultConnection('apart');
        $this->artisan('migrate', ['--database' => 'apart'])->assertSuccessful();
        $migration = require database_path('migrations/2026_12_24_170000_share_jobs_from_feeds.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('job_archives'));

        $now = '2027-01-15 12:00:00';
        $user = DB::table('users')->insertGetId(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'x']);
        $job = fn (?string $archivedAt) => DB::table('job_postings')->insertGetId([
            'user_id' => $user, 'source' => 'text', 'title' => 'T', 'company' => 'E', 'description' => 'D', 'archived_at' => $archivedAt, 'created_at' => $now,
        ]);
        [$archived, $active] = [$job($now), $job(null)];
        DB::table('fit_assessments')->insert(['user_id' => $user, 'job_posting_id' => $archived, 'profile_version' => 'x', 'advert_hash' => 'x', 'prompt_version' => 1, 'rules' => '[]']);
        DB::table('applications')->insert(['user_id' => $user, 'job_posting_id' => $active, 'state' => 'draft', 'language' => 'pt', 'job_title' => 'T', 'job_company' => 'E', 'job_description' => 'D']);

        $migration->up();

        $this->assertDatabaseCount('job_postings', 2);
        $this->assertDatabaseHas('job_postings', ['id' => $active, 'user_id' => $user, 'job_feed_id' => null, 'created_at' => $now]);
        $this->assertSame([[$user, $archived, $now]], DB::table('job_archives')->get()->map(fn (object $row) => [$row->user_id, $row->job_posting_id, $row->archived_at])->all());
        $this->assertDatabaseHas('fit_assessments', ['job_posting_id' => $archived]);
        $this->assertDatabaseHas('applications', ['job_posting_id' => $active]);
        $this->assertSame([], DB::select('pragma foreign_key_check'));

        $feed = DB::table('job_feeds')->insertGetId(['source' => 'itjobs']);
        DB::table('job_postings')->insert(['job_feed_id' => $feed, 'external_id' => '1', 'source' => 'itjobs', 'title' => 'T', 'company' => 'E', 'description' => 'D']);
        $migration->down();

        $this->assertDatabaseCount('job_postings', 2);
        $this->assertDatabaseHas('job_postings', ['id' => $archived, 'archived_at' => $now]);
        $this->assertDatabaseHas('job_postings', ['id' => $active, 'archived_at' => null]);
        $this->assertDatabaseHas('fit_assessments', ['job_posting_id' => $archived]);
        $this->assertDatabaseHas('applications', ['job_posting_id' => $active]);
    }
}
