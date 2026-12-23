<?php

namespace App\Support;

use App\Concerns\CareerFactValidationRules;
use App\Enums\CareerFactKind;
use App\Models\CareerFact;
use App\Models\CareerProposal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * A proposed fact next to the profile as it is now: what it would change and
 * what it still lacks. The page and the decision both use this, so nothing
 * happens that was not shown.
 */
class ProposalReview
{
    use CareerFactValidationRules;

    /** The fact of the profile about the same thing, if any. */
    public readonly ?CareerFact $current;

    /**
     * What the profile gets. A field the CV does not have keeps the current
     * value, unless the person edited the proposal.
     *
     * @var array<string, mixed>
     */
    public readonly array $data;

    /** Whether the profile already says exactly this. */
    public readonly bool $same;

    /**
     * The fields that are missing or that the profile does not take.
     *
     * @var list<string>
     */
    public readonly array $problems;

    /** Whether the experience it belongs to has to be decided first. */
    public readonly bool $waits;

    /**
     * @param  Collection<int, CareerFact>  $facts  The profile
     */
    public function __construct(public readonly CareerProposal $proposal, Collection $facts)
    {
        $this->waits = $proposal->parent_id !== null;
        $this->current = $this->waits ? null : $this->match($facts);
        // A field that was added to the app after the proposal keeps its value.
        $data = $proposal->data + ($this->current->data ?? []);
        $this->data = $this->current === null || $proposal->edited
            ? $data
            : $this->merge($this->current->data, $data);
        $this->same = $this->current !== null && $this->filled($this->current->data) == $this->filled($this->data);

        $errors = Validator::make($this->data, $this->careerFactRules($proposal->kind, $this->data))->errors()->keys();
        $this->problems = array_values(array_unique(array_map(fn (string $key) => Str::before($key, '.'), $errors)));
    }

    /**
     * Whether a whole section can be accepted without asking about this one.
     * What the CV does not say needs its own decision: the AI may have made it up.
     */
    public function isSimple(): bool
    {
        if ($this->waits || $this->problems !== []) {
            return false;
        }

        return $this->current === null
            ? $this->proposal->quote !== null || $this->proposal->edited
            : $this->same;
    }

    /**
     * @param  Collection<int, CareerFact>  $facts
     */
    private function match(Collection $facts): ?CareerFact
    {
        $wanted = $this->subject($this->proposal->data);

        if ($wanted === '' && ! $this->proposal->kind->isSingle()) {
            return null;
        }

        return $facts
            ->filter(fn (CareerFact $fact) => $fact->kind === $this->proposal->kind
                && $fact->parent_id === $this->proposal->parent_fact_id
                && $this->subject($fact->data) === $wanted)
            // The same role at the same company can appear twice.
            ->sortByDesc(fn (CareerFact $fact) => ($this->filled($fact->data) == $this->filled($this->proposal->data) ? 2 : 0)
                + (($fact->data['start'] ?? null) === ($this->proposal->data['start'] ?? null) ? 1 : 0))
            ->first();
    }

    /**
     * What a fact is about, to find the same one in the profile.
     *
     * @param  array<string, mixed>  $data
     */
    private function subject(array $data): string
    {
        $fields = match ($this->proposal->kind) {
            CareerFactKind::Contact, CareerFactKind::Summary, CareerFactKind::Preferences => [],
            CareerFactKind::Experience => ['role', 'employer'],
            CareerFactKind::Education => ['qualification', 'institution'],
            CareerFactKind::Achievement => ['text'],
            CareerFactKind::Link => ['url'],
            default => ['name'],
        };
        $parts = array_map(fn (string $field) => implode(' ', CvQuotes::words(
            // A link is the same with and without these.
            (string) preg_replace('~^https?://(www\.)?~i', '', (string) ($data[$field] ?? '')),
        )), $fields);

        return in_array('', $parts, true) ? '' : implode('|', $parts);
    }

    /**
     * Facts saved before a field was added to the app do not have it at all.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function filled(array $data): array
    {
        return array_filter($data, fn (mixed $value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $proposed
     * @return array<string, mixed>
     */
    private function merge(array $current, array $proposed): array
    {
        // No end after a start means that it still goes on.
        $keepsEnd = ($proposed['start'] ?? null) === null;

        foreach ($proposed as $field => $value) {
            if (($value === null || $value === []) && ($field !== 'end' || $keepsEnd)) {
                $proposed[$field] = $current[$field] ?? $value;
            }
        }

        return $proposed;
    }
}
