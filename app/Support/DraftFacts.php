<?php

namespace App\Support;

use App\Enums\CareerFactKind;
use App\Exceptions\InvalidHelperTaskResult;

/**
 * The facts given to the AI for one draft, by ID. Asking for one that was not
 * given refuses the whole result.
 *
 * @phpstan-type Fact array{kind: string, parent_id: string|null, data: array<string, mixed>}
 */
class DraftFacts
{
    private const array LISTS = [
        'education' => CareerFactKind::Education,
        'skills' => CareerFactKind::Skill,
        'languages' => CareerFactKind::Language,
        'certifications' => CareerFactKind::Certification,
        'projects' => CareerFactKind::Project,
        'links' => CareerFactKind::Link,
    ];

    /** @var array<string, Fact> */
    private array $facts = [];

    /**
     * @param  array<string, mixed>  $contact
     * @param  array<string, mixed>  $profile  As in the input of the task
     */
    public function __construct(array $contact, array $profile)
    {
        $this->put(CareerFactKind::Contact, $contact);
        $this->put(CareerFactKind::Summary, $profile['summary']);

        foreach ($profile['experiences'] as $experience) {
            $achievements = $experience['achievements'];
            unset($experience['achievements']);
            $this->put(CareerFactKind::Experience, $experience);

            foreach ($achievements as $achievement) {
                $this->put(CareerFactKind::Achievement, $achievement, $experience['id']);
            }
        }

        foreach (self::LISTS as $name => $kind) {
            foreach ($profile[$name] as $fact) {
                $this->put($kind, $fact);
            }
        }
    }

    /**
     * @return array<string, Fact>
     */
    public function all(): array
    {
        return $this->facts;
    }

    /**
     * @return Fact
     */
    public function get(string $id): array
    {
        return $this->facts[$id] ?? throw new InvalidHelperTaskResult('The result names a fact that was not given.');
    }

    /**
     * The fields of a fact as the person wrote them, with its ID.
     *
     * @return array<string, mixed>
     */
    public function copy(string $id, CareerFactKind $kind): array
    {
        $fact = $this->get($id);

        if ($fact['kind'] !== $kind->value) {
            throw new InvalidHelperTaskResult('The result uses a fact as something it is not.');
        }

        return ['fact_id' => $id, ...$fact['data']];
    }

    /**
     * Every fact of a kind, in the order of the profile.
     *
     * @return list<array<string, mixed>>
     */
    public function copyAll(CareerFactKind $kind): array
    {
        $ids = array_keys(array_filter($this->facts, fn (array $fact) => $fact['kind'] === $kind->value));

        return array_map(fn (string $id) => $this->copy($id, $kind), $ids);
    }

    /**
     * @param  array<string, mixed>  $fact
     */
    private function put(CareerFactKind $kind, array $fact, ?string $parentId = null): void
    {
        $id = $fact['id'];
        unset($fact['id']);
        $this->facts[$id] = ['kind' => $kind->value, 'parent_id' => $parentId, 'data' => $fact];
    }
}
