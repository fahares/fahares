<?php

namespace App\Review;

use App\Models\Person;
use App\Models\PersonReview;
use App\Services\PersonReviewQueue;
use App\Support\Num;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The two queues of the panel's «بازبینی اشخاص» (backlog item 78) as «تصحیح جمعی» asks them: their items are
 * PersonReview rows of one type, still undecided, narrowed by the century of the people in them. The reviewer decides
 * in the panel's queue, where PersonReviewController settles the opinions.
 */
abstract class PersonQueue extends ReviewQueue
{
    /** PersonReview::type of the queue's items. */
    abstract protected function type(): string;

    public function open(): Builder
    {
        return PersonReview::query()->where('person_reviews.type', $this->type())->whereIn('person_reviews.status', ['open', 'deferred']);
    }

    public function filterOptions(): array
    {
        // the counts are cached; the words around them are the page's language's, so they are put in after the cache
        $centuries = Cache::remember("collective-review.{$this->key()}.centuries", 600, function () {
            $groups = $this->open()->pluck('person_ids');
            // every century of each person's life (step 14.271)
            $century = Person::whereIn('id', $groups->flatten()->unique()->values())->whereNotNull('century_hijri')->get(['id', 'century_hijri', 'century_from'])
                ->mapWithKeys(fn (Person $p) => [$p->id => $p->lifeCenturies()]);
            $centuries = [];
            foreach ($groups as $ids) {
                foreach (collect((array) $ids)->flatMap(fn ($id) => $century[$id] ?? [])->unique() as $c) {
                    $centuries[(int) $c] = ($centuries[(int) $c] ?? 0) + 1;
                }
            }
            ksort($centuries);

            return $centuries;
        });

        return ['century' => ['label' => __('سده'), 'options' => collect($centuries)
            ->mapWithKeys(fn ($n, $c) => [$c => __('سدۀ :c (:n)', ['c' => Num::digits((string) $c), 'n' => Num::num($n)])])->all()]];
    }

    public function filter(Builder $query, array $filters): Builder
    {
        if (! ($century = $filters['century'] ?? null)) {
            return $query;
        }

        return $query->whereExists(fn ($q) => Person::whereInCentury($q->from('people'), (int) $century)
            ->whereRaw('JSON_CONTAINS(person_reviews.person_ids, CAST(people.id AS CHAR))'));
    }

    /** The groups the finder is surest of first, then in the panel's order. */
    public function order(Builder $query): Builder
    {
        return $query->orderByRaw("person_reviews.tier = 'likely' DESC")->orderBy('person_reviews.id');
    }

    /** The people of the item, with what a researcher needs to judge them, in the item's order. */
    protected function profiles(PersonReview $item, bool $allCopies): array
    {
        return app(PersonReviewQueue::class)->profiles(array_map('intval', (array) $item->person_ids), $allCopies);
    }

    public function record(Model $item): Model
    {
        return Person::find($item->person_ids[0] ?? 0)
            ?? throw ValidationException::withMessages(['answer' => __('این شخص دیگر وجود ندارد.')]);
    }

    public function reviewUrl(int $itemId): ?string
    {
        return route('admin.person-reviews.index', ['type' => $this->type()]) . '#person-review-' . $itemId;
    }

    /** A sorted list of ids from the form, kept to those of the item. */
    protected function chosen(array $input, string $name, array $allowed): array
    {
        $ids = array_values(array_unique(array_intersect(array_map('intval', (array) ($input[$name] ?? [])), array_map('intval', $allowed))));
        sort($ids);

        return $ids;
    }
}
