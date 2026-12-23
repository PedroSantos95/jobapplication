<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserOwnedModel;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use ReflectionClass;
use Tests\Fixtures\OwnedNote;
use Tests\Fixtures\OwnedNotePolicy;
use Tests\TestCase;

class UserIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $own;

    private User $other;

    private OwnedNote $ownNote;

    private OwnedNote $otherNote;

    protected function setUp(): void
    {
        parent::setUp();

        OwnedNote::createTable();
        Gate::policy(OwnedNote::class, OwnedNotePolicy::class);

        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::get('notes', fn () => OwnedNote::query()->pluck('body'));
            Route::get('notes/{note}', fn (OwnedNote $note) => $note->body);
            Route::patch('notes/{note}', function (Request $request, OwnedNote $note) {
                $note->update(['body' => $request->string('body')->value()]);

                return response()->noContent();
            });
            Route::delete('notes/{note}', function (OwnedNote $note) {
                $note->delete();

                return response()->noContent();
            });
        });

        [$this->own, $this->other] = $this->createTwoUsers();
        $this->ownNote = OwnedNote::create(['user_id' => $this->own->id, 'body' => 'own']);
        $this->otherNote = OwnedNote::create(['user_id' => $this->other->id, 'body' => 'other']);
    }

    public function test_a_user_reads_and_writes_their_own_records(): void
    {
        $this->actingAs($this->own);

        $this->get("notes/{$this->ownNote->id}")->assertOk()->assertSee('own');
        $this->patch("notes/{$this->ownNote->id}", ['body' => 'changed'])->assertNoContent();
        $this->assertDatabaseHas('owned_notes', ['id' => $this->ownNote->id, 'body' => 'changed']);
        $this->delete("notes/{$this->ownNote->id}")->assertNoContent();
        $this->assertDatabaseMissing('owned_notes', ['id' => $this->ownNote->id]);
    }

    public function test_another_user_record_is_not_found_on_reads_and_writes(): void
    {
        $this->actingAs($this->own);

        $this->get("notes/{$this->otherNote->id}")->assertNotFound();
        $this->patch("notes/{$this->otherNote->id}", ['body' => 'taken'])->assertNotFound();
        $this->delete("notes/{$this->otherNote->id}")->assertNotFound();

        $this->assertDatabaseHas('owned_notes', ['id' => $this->otherNote->id, 'body' => 'other']);
    }

    public function test_lists_only_hold_the_records_of_the_signed_in_user(): void
    {
        $this->actingAs($this->own)->get('notes')->assertExactJson(['own']);
        $this->actingAs($this->other)->get('notes')->assertExactJson(['other']);
    }

    public function test_nothing_is_visible_without_a_user(): void
    {
        $this->assertSame(0, OwnedNote::query()->count());
    }

    public function test_code_without_a_person_can_name_the_user(): void
    {
        $current = app(CurrentUser::class);

        $bodies = $current->run($this->other, fn () => OwnedNote::query()->pluck('body')->all());

        $this->assertSame(['other'], $bodies);
        $this->assertNull($current->id());
    }

    public function test_new_records_belong_to_the_signed_in_user(): void
    {
        $this->actingAs($this->own);

        $this->assertSame($this->own->id, OwnedNote::create(['body' => 'new'])->user_id);
    }

    public function test_a_record_cannot_be_created_for_another_user(): void
    {
        $this->actingAs($this->own);

        $this->expectException(LogicException::class);
        OwnedNote::create(['user_id' => $this->other->id, 'body' => 'planted']);
    }

    public function test_a_record_cannot_be_created_without_a_user(): void
    {
        $this->expectException(LogicException::class);
        OwnedNote::create(['body' => 'orphan']);
    }

    public function test_a_record_cannot_move_to_another_user(): void
    {
        $this->actingAs($this->own);

        $this->expectException(LogicException::class);
        $this->ownNote->update(['user_id' => $this->other->id]);
    }

    public function test_the_base_policy_allows_the_owner_and_hides_the_record_from_others(): void
    {
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue(Gate::forUser($this->own)->allows($ability, $this->ownNote));
            $this->assertSame(404, Gate::forUser($this->other)->inspect($ability, $this->ownNote)->status());
        }
    }

    public function test_every_model_with_a_user_uses_the_shared_scope(): void
    {
        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            if (Schema::hasColumn((new $class)->getTable(), 'user_id')) {
                $this->assertTrue(is_subclass_of($class, UserOwnedModel::class), "{$class} must extend UserOwnedModel.");
            }
        }

        $this->assertTrue(is_subclass_of(OwnedNote::class, UserOwnedModel::class));
    }
}
