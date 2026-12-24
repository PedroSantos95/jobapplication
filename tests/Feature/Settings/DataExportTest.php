<?php

namespace Tests\Feature\Settings;

use App\Actions\DeleteAccount;
use App\Actions\ExportPersonalData;
use App\Models\CareerImport;
use App\Models\DataExport;
use App\Models\User;
use App\Support\PersonalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\PersonalRecords;
use Tests\TestCase;
use ZipArchive;

class DataExportTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $rui;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2027-01-15 12:00:00');
        [$this->ana, $this->rui] = $this->createTwoUsers();
        $feed = PersonalRecords::sharedJobs();
        PersonalRecords::fill($this->ana, $feed, 'ana');
        PersonalRecords::fill($this->rui, $feed, 'rui');
        $this->actingAs($this->ana);
    }

    public function test_the_export_has_every_record_of_the_person_and_of_nobody_else(): void
    {
        [$data, $files] = $this->export();

        foreach (PersonalData::RECORDS as $model => [, $leftOut]) {
            $table = (new $model)->getTable();
            // It is about itself: the last one was replaced.
            $rows = DB::table($table)->where('user_id', $this->ana->id)->orderBy('id')->get();
            $this->assertNotEmpty($rows, "The fixture has nothing in {$table}.");
            $this->assertSame($rows->pluck('id')->all(), array_column($data[$table], 'id'), $table);

            $expected = array_diff(Schema::getColumnListing($table), ['user_id', ...$leftOut]);

            foreach ($data[$table] as $row) {
                $this->assertSame([], array_diff($expected, array_keys($row)), $table);
            }
        }

        foreach (PersonalData::TABLES as $table => [$person]) {
            $this->assertCount(DB::table($table)->where($person, $this->ana->id)->count(), $data[$table], $table);
        }

        $this->assertSame($this->ana->email, $data['users']['email']);
        $this->assertSame(9, $data['users']['follow_up_days']);
        // Encrypted in the database, and readable here.
        $this->assertSame('Pergunta ana', $data['saved_answers'][0]['question']);
        $this->assertSame(['Resposta guardada ana'], $data['saved_answers'][0]['values']);
        $this->assertSame('Role ana', $data['career_facts'][0]['data']['role_en']);
        $this->assertSame('Pedido ana', $data['helper_tasks'][0]['input']['prompt']);
        $this->assertSame('Empresa Partilhada', $data['followed_companies'][0]['company']['name']);
        $this->assertSame(['Vaga partilhada 1'], array_column($data['shared_jobs'], 'title'));

        $all = implode("\n", [...$files, ...array_keys($files)]);
        $this->assertStringNotContainsStringIgnoringCase('rui', $all);
        $this->assertStringNotContainsString($this->rui->email, $all);
    }

    public function test_the_export_has_the_original_documents(): void
    {
        [$data, $files] = $this->export();

        $this->assertSame('%PDF cv ana', $files[$data['career_imports'][0]['document']]);
        $this->assertSame('%PDF final ana', $files[$data['application_files'][0]['document']]);
        $this->assertArrayHasKey('LEIA-ME.txt', $files);
        $this->assertCount(4, $files);
    }

    public function test_the_export_never_has_a_secret(): void
    {
        [, $files] = $this->export();
        $all = implode("\n", $files);

        $this->assertStringNotContainsString('segredo-', $all);
        $user = $this->ana->refresh();

        foreach ([$user->password, $user->remember_token, ...DB::table('gmail_connections')->pluck('refresh_token')] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $all);
        }
    }

    public function test_the_page_follows_the_export_from_the_request_to_the_file(): void
    {
        DataExport::query()->sole()->delete();
        $this->page(null);

        $this->post(route('data-exports.store'))->assertRedirect(route('data-exports.show'));
        $this->page('preparing');
        $first = DataExport::query()->sole()->id;
        $this->get(route('data-exports.download', $first))->assertNotFound();

        // Asking twice does not start another one.
        $this->post(route('data-exports.store'));
        $this->assertSame($first, DataExport::query()->sole()->id);

        $this->artisan('personal-data:export')->assertSuccessful();
        $this->page('ready')->assertInertia(fn (Assert $page) => $page->where('export.expires_at', '2027-01-22T12:00:00.000000Z')->missing('export.file_path'));
        $this->get(route('data-exports.download', $first))
            ->assertOk()->assertDownload('dados-2027-01-15.zip')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');

        // A new one takes the place of the last, with its file.
        $old = (string) DataExport::query()->sole()->file_path;
        $this->post(route('data-exports.store'));
        Storage::disk('local')->assertMissing($old);
        $this->get(route('data-exports.download', $first))->assertNotFound();
    }

    public function test_only_its_owner_downloads_it(): void
    {
        $link = route('data-exports.download', DataExport::query()->sole());
        $this->get($link)->assertOk();

        $this->actingAs($this->rui)->get($link)->assertNotFound();
        $this->post(route('logout'));
        $this->get($link)->assertRedirect(route('login'));
    }

    public function test_after_seven_days_the_file_is_gone(): void
    {
        $this->export();
        $export = DataExport::query()->sole();
        $path = (string) $export->file_path;

        $this->travel(7 * 24 * 60 - 1)->minutes();
        $this->artisan('personal-data:export');
        $this->get(route('data-exports.download', $export))->assertOk();

        // Even before the schedule runs again.
        $this->travel(1)->minutes();
        $this->get(route('data-exports.download', $export))->assertNotFound();
        $this->page(null);
        Storage::disk('local')->assertExists($path);

        $this->artisan('personal-data:export');
        Storage::disk('local')->assertMissing($path);
        $this->assertModelMissing($export);
    }

    public function test_it_stops_after_three_failures_and_says_so(): void
    {
        Exceptions::fake();
        $this->post(route('data-exports.store'));
        $this->actingAs($this->rui)->post(route('data-exports.store'));
        Storage::disk('local')->delete(CareerImport::folder($this->ana->id).'/ana.pdf');

        foreach ([1, 2] as $attempt) {
            $this->artisan('personal-data:export')->assertSuccessful();
            $this->actingAs($this->ana);
            $this->page('preparing');
        }

        $this->artisan('personal-data:export');
        $this->artisan('personal-data:export');
        $this->page('failed');
        Exceptions::assertReportedCount(3);
        // The trouble of one person does not stop the others.
        $this->actingAs($this->rui);
        $this->page('ready');

        $this->actingAs($this->ana)->post(route('data-exports.store'));
        $this->page('preparing');
    }

    public function test_an_account_deleted_meanwhile_gets_no_export(): void
    {
        $this->post(route('data-exports.store'));
        // Its own lock is held, so the rest waits.
        ExportPersonalData::lock($this->ana->id)->get(fn () => $this->assertFalse(app(DeleteAccount::class)->handle($this->ana)));

        $this->artisan('personal-data:export');

        $this->assertSame(0, DB::table('data_exports')->where('user_id', $this->ana->id)->count());
    }

    public function test_a_person_without_anything_gets_an_export_too(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => null]));
        [$data, $files] = $this->export();

        $this->assertSame([], $data['applications']);
        $this->assertCount(2, $files);
    }

    /**
     * @return array{array<string, mixed>, array<string, string>}
     */
    private function export(): array
    {
        $this->post(route('data-exports.store'))->assertRedirect();
        $this->artisan('personal-data:export')->assertSuccessful();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(DataExport::disk()->path((string) DataExport::query()->sole()->file_path)));
        $files = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }

        $zip->close();

        return [json_decode($files['dados.json'], true, flags: JSON_THROW_ON_ERROR), $files];
    }

    private function page(?string $state): TestResponse
    {
        return $this->get(route('data-exports.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/Data')->where('keep_days', 7)
            ->where('export', fn ($export) => ($export['state'] ?? null) === $state));
    }
}
