<?php

namespace Tests\Feature;

use App\Concerns\KeepsFile;
use App\Enums\PersonalDataGroup;
use App\Models\User;
use App\Models\UserOwnedModel;
use App\Support\PersonalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Fails when something new about a person is missing from PersonalData, which
 * would leave it out of the export and behind after a deletion. The answer is
 * to add it there, not to add an exception here.
 */
class PersonalDataTest extends TestCase
{
    use RefreshDatabase;

    /** Tables with nothing about a person, and why. */
    private const array NOT_PERSONAL = [
        'app_settings' => 'of the installation',
        'cache' => 'expires, and is deleted every hour',
        'cache_locks' => 'names a person only by an ID, for minutes',
        'failed_jobs' => 'the app queues nothing',
        'job_batches' => 'the app queues nothing',
        'job_feeds' => 'shared by everybody',
        'jobs' => 'the app queues nothing',
        'migrations' => 'of the installation',
        'password_reset_tokens' => 'by email: DeleteAccount deletes it, and it only has a hash',
        'users' => 'the account itself: ACCOUNT_LEFT_OUT',
    ];

    /** Columns that sound like a secret and are not. */
    private const array NOT_SECRET = ['helper_tasks.error_code', 'app_setting_changes.key'];

    /** Places in the code that use the disk for nothing of a person, and why. */
    private const array NOT_PERSONAL_FILES = [
        'Concerns/KeepsFile.php' => 'the one way to keep a file of a person',
        'Support/DocumentPdf.php' => 'the fonts of the PDF library',
    ];

    public function test_every_table_is_in_the_list_or_has_a_reason_not_to_be(): void
    {
        $listed = [...array_map(fn (string $model) => (new $model)->getTable(), array_keys(PersonalData::RECORDS)), ...array_keys(PersonalData::TABLES)];
        $tables = array_column(Schema::getTables(), 'name');

        $this->assertEqualsCanonicalizing($tables, [...$listed, ...array_keys(self::NOT_PERSONAL)]);
    }

    public function test_every_model_that_belongs_to_a_person_is_in_the_list(): void
    {
        $owned = array_values(array_filter($this->classes(), fn (string $class) => is_subclass_of($class, UserOwnedModel::class) && ! (new ReflectionClass($class))->isAbstract()));

        $this->assertNotEmpty($owned);
        $this->assertEqualsCanonicalizing($owned, array_keys(PersonalData::RECORDS));
    }

    public function test_every_column_that_points_to_a_person_is_known(): void
    {
        $known = array_map(fn (array $entry) => $entry[0], PersonalData::TABLES);

        foreach (array_keys(PersonalData::RECORDS) as $model) {
            $known[(new $model)->getTable()] = 'user_id';
        }

        foreach (array_column(Schema::getTables(), 'name') as $table) {
            $columns = array_filter(Schema::getForeignKeys($table), fn (array $key) => $key['foreign_table'] === 'users');
            $columns = array_merge(...array_column($columns, 'columns'));

            // By name too: `sessions` has no foreign key.
            foreach (Schema::getColumnListing($table) as $column) {
                if (preg_match('/(^|_)(user_id|person_id|email|by)$/', $column) === 1 && $table !== 'users' && $table !== 'password_reset_tokens') {
                    $columns[] = $column;
                }
            }

            foreach ($columns as $column) {
                $this->assertSame($known[$table] ?? null, $column, "{$table}.{$column} points to a person.");
            }
        }
    }

    public function test_the_export_leaves_out_every_column_with_a_secret(): void
    {
        $leftOut = ['users' => PersonalData::ACCOUNT_LEFT_OUT, ...array_map(fn (array $entry) => $entry[1], PersonalData::TABLES)];

        foreach (PersonalData::RECORDS as $model => [, $columns]) {
            $leftOut[(new $model)->getTable()] = $columns;
        }

        foreach ($leftOut as $table => $columns) {
            $all = Schema::getColumnListing($table);
            $this->assertSame([], array_diff($columns, $all), "{$table} does not have these columns.");

            foreach (preg_grep('/token|secret|password|hash|credential|code|key(?!words)|payload|google_id|file_path/', $all) ?: [] as $column) {
                if (! in_array("{$table}.{$column}", self::NOT_SECRET, true)) {
                    $this->assertContains($column, $columns, "{$table}.{$column} would be in the export.");
                }
            }
        }
    }

    public function test_every_place_with_files_is_in_the_list(): void
    {
        $keepers = array_values(array_filter($this->classes(), fn (string $class) => in_array(KeepsFile::class, class_uses($class) ?: [], true)));
        $this->assertEqualsCanonicalizing($keepers, PersonalData::FILES);

        $folders = array_map(fn (string $class) => $class::FOLDER, PersonalData::FILES);
        $this->assertSame($folders, array_unique($folders));

        // Only through it does a file of a person reach a disk.
        $writers = array_filter(File::allFiles(app_path()), fn (SplFileInfo $file) => preg_match(
            '/\bStorage::|storage_path\(|storagePath\(|file_put_contents\(|\bfopen\(|\btempnam\(|\bFile::(?!get\()|->(store|storeAs|storePublicly|move)\(\s*[\'"]/',
            $file->getContents(),
        ) === 1);
        $writers = array_map(fn (SplFileInfo $file) => str_replace('\\', '/', $file->getRelativePathname()), $writers);

        $this->assertEqualsCanonicalizing(array_keys(self::NOT_PERSONAL_FILES), array_values($writers));
    }

    public function test_the_person_reads_about_every_group(): void
    {
        $used = array_map(fn (array $entry) => $entry[0], array_values(PersonalData::RECORDS));

        foreach (PersonalDataGroup::cases() as $group) {
            $this->assertTrue($group === PersonalDataGroup::Account || in_array($group, $used, true), $group->value);
            $this->assertTrue(Lang::has("personal_data.{$group->value}.title"), $group->value);
            $this->assertTrue(Lang::has("personal_data.{$group->value}.description"), $group->value);
        }

        $this->assertTrue(Lang::has('personal_data.switched_off.title'));
    }

    public function test_an_account_cannot_be_deleted_in_any_other_way(): void
    {
        $user = User::factory()->create();

        $this->assertThrows(fn () => $user->delete(), \LogicException::class);
        $this->assertModelExists($user);
    }

    /**
     * @return list<class-string>
     */
    private function classes(): array
    {
        return array_values(array_filter(
            array_map(fn (SplFileInfo $file) => 'App\\'.str_replace(['/', '\\', '.php'], ['\\', '\\', ''], $file->getRelativePathname()), File::allFiles(app_path())),
            class_exists(...),
        ));
    }
}
