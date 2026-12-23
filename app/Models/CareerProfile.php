<?php

namespace App\Models;

use App\Enums\CareerFactKind;
use App\Enums\DraftLanguage;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

/**
 * What a person can say about themselves in an application, as a list of facts.
 *
 * @property int $id
 */
#[Fillable(['user_id'])]
class CareerProfile extends UserOwnedModel
{
    /**
     * The current person's profile. Everybody has one, empty at first.
     */
    public static function current(): self
    {
        return self::query()->firstOrCreate(['user_id' => app(CurrentUser::class)->id()]);
    }

    /**
     * @return HasMany<CareerFact, $this>
     */
    public function facts(): HasMany
    {
        return $this->hasMany(CareerFact::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Add a fact the person typed or accepted, at the end of its list.
     *
     * @param  array<string, mixed>  $data
     */
    public function addFact(CareerFactKind $kind, array $data, ?string $parentId = null): CareerFact
    {
        $fact = $this->facts()->make([
            'kind' => $kind,
            'parent_id' => $parentId,
            'data' => $data,
            'confirmed_at' => now(),
        ]);
        $fact->position = (int) $fact->siblings()->max('position') + 1;
        $fact->save();

        return $fact;
    }

    /**
     * The profile as given to AI tasks. This is the only place that builds it.
     *
     * Every fact carries its stable `id`. Unconfirmed facts are left out, and
     * so are the achievements of an unconfirmed experience.
     *
     * @return array<string, mixed>
     */
    public function confirmedData(): array
    {
        $facts = $this->facts()->whereNotNull('confirmed_at')->get();

        $all = fn (CareerFactKind $kind, ?string $parentId = null): array => $facts
            ->filter(fn (CareerFact $fact) => $fact->kind === $kind && $fact->parent_id === $parentId)
            ->map(fn (CareerFact $fact) => ['id' => $fact->id, ...$fact->data])
            ->values()
            ->all();

        return [
            'contact' => $all(CareerFactKind::Contact)[0] ?? null,
            'summary' => $all(CareerFactKind::Summary)[0] ?? null,
            'experiences' => array_map(
                fn (array $experience) => [
                    ...$experience,
                    'achievements' => $all(CareerFactKind::Achievement, $experience['id']),
                ],
                $all(CareerFactKind::Experience),
            ),
            'education' => $all(CareerFactKind::Education),
            'skills' => $all(CareerFactKind::Skill),
            'languages' => $all(CareerFactKind::Language),
            'certifications' => $all(CareerFactKind::Certification),
            'projects' => $all(CareerFactKind::Project),
            'links' => $all(CareerFactKind::Link),
            'preferences' => $all(CareerFactKind::Preferences)[0] ?? null,
        ];
    }

    /**
     * The same for documents in one language. In English the names the person
     * gave in English take the place of the originals, and an empty one leaves
     * the original. The English fields themselves are never part of it.
     *
     * @return array<string, mixed>
     */
    public function confirmedDataIn(DraftLanguage $language): array
    {
        $data = $this->confirmedData();

        foreach (['experiences' => 'role', 'education' => 'qualification', 'certifications' => 'name'] as $list => $field) {
            foreach ($data[$list] as &$fact) {
                if ($language === DraftLanguage::English) {
                    $fact[$field] = $fact["{$field}_en"] ?? $fact[$field];
                }

                unset($fact["{$field}_en"]);
            }

            unset($fact);
        }

        return $data;
    }

    /**
     * The confirmed facts as an AI task gets them. The contacts stay out,
     * except the location, and so do the preferences: they hold the expected
     * salary.
     *
     * @return array<string, mixed>
     */
    public function dataForAi(DraftLanguage $language = DraftLanguage::Portuguese): array
    {
        $data = $this->confirmedDataIn($language);

        return [
            ...Arr::except($data, ['contact', 'preferences']),
            'contact' => Arr::only($data['contact'] ?? [], ['id', 'location']),
        ];
    }

    /**
     * Changes when a confirmed fact or preference does. The name, the email,
     * the phone and the names in English do not count, nor does the order.
     */
    public function version(): string
    {
        return hash('sha256', json_encode(
            Arr::sortRecursive([...$this->dataForAi(), 'preferences' => $this->confirmedData()['preferences']]),
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * What the profile still needs before it can be used to tailor an
     * application. Only confirmed facts count. Empty means it is ready.
     *
     * @return list<'contact'|'summary'|'background'|'achievements'|'skills'>
     */
    public function missing(): array
    {
        $data = $this->confirmedData();
        $experiences = $data['experiences'];

        return array_keys(array_filter([
            'contact' => $data['contact'] === null,
            'summary' => $data['summary'] === null,
            'background' => $experiences === [] && $data['education'] === [] && $data['projects'] === [],
            'achievements' => $experiences !== [] && array_filter(array_column($experiences, 'achievements')) === [],
            'skills' => $data['skills'] === [],
        ]));
    }
}
