<?php

namespace App\Console\Commands;

use App\Http\Controllers\SearchController;
use App\Models\AuditLog;
use App\Models\Follow;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SavedSearch;
use App\Models\User;
use App\Models\Work;
use App\Notifications\Notice;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What is new for the desks (step 14.569): each saved search with alerts on is run again, and the results the site
 * gained since its last run are kept on it; each followed work, person or library gets the counts of its new
 * manuscripts, new works and others' edits since then. A user with anything new gets one notice, `desk.follows`.
 * Run each morning; a first run counts from the moment the search was saved or the record followed.
 */
class CheckDeskFollowsCommand extends Command
{
    protected $signature = 'desk:check-follows {--user= : Only this user\'s searches and follows} {--quiet-notice : Keep what is new, send no notice}';

    protected $description = 'Finds the new results of saved searches and the news of followed records, and tells their users';

    /** The most results of one saved search read for new ones. */
    private const SEARCH_LIMIT = 5000;

    public function handle(): int
    {
        $now = now();
        $lines = [];

        $searches = SavedSearch::where('notify', true)->when($this->option('user'), fn ($q, $id) => $q->where('user_id', $id))->orderBy('id')->get();
        foreach ($searches as $search) {
            $new = $this->newResults($search, $search->checked_at ?? $search->created_at);
            if ($new) {
                $search->addNew($new);
                $lines[$search->user_id][] = fn () => $search->title . ': ' . trans_choice(':count نتیجۀ تازه', count($new), ['count' => \App\Support\Num::num(count($new))]);
            }
            $search->checked_at = $now;
            $search->save();
        }

        $follows = Follow::with('followable')->when($this->option('user'), fn ($q, $id) => $q->where('user_id', $id))->orderBy('id')->get();
        foreach ($follows as $follow) {
            $counts = $follow->followable ? $this->news($follow, $follow->checked_at ?? $follow->created_at) : [];
            if (array_filter($counts)) {
                $follow->addNews($counts);
                $lines[$follow->user_id][] = fn () => \App\Models\Bookmark::describe($follow->followable)['title'] . ': ' . (new Follow(['news' => $counts]))->newsLine();
            }
            $follow->checked_at = $now;
            $follow->save();
        }

        if (! $this->option('quiet-notice')) {
            foreach (User::whereIn('id', array_keys($lines))->get() as $user) {
                $mine = $lines[$user->id];
                $user->notify($user->inLanguage(function () use ($mine) {
                    // each line is built here, in the member's language
                    $shown = array_map(fn ($line) => $line(), array_slice($mine, 0, 10));
                    if (count($mine) > 10) {
                        $shown[] = trans_choice('و :count مورد دیگر', count($mine) - 10, ['count' => \App\Support\Num::num(count($mine) - 10)]);
                    }

                    return new Notice('desk.follows', __('تازه‌های جست‌وجوها و دنبال‌شده‌های شما'), $shown, route('desk', ['tab' => 'follows']), __('دیدن در میز کار'));
                }));
            }
        }
        $this->info(sprintf('%d saved searches and %d follows checked; %d users have news.', $searches->count(), $follows->count(), count($lines)));

        return self::SUCCESS;
    }

    /**
     * The ids of the search's results added to the site since then, among its first SEARCH_LIMIT results.
     *
     * @return int[]
     */
    private function newResults(SavedSearch $search, CarbonInterface $since): array
    {
        $request = Request::create('/search', 'GET', $search->params + ['type' => $search->type]);
        $request->setUserResolver(fn () => $search->user);
        try {
            $ids = app(SearchController::class)->exportIds($request, self::SEARCH_LIMIT)['ids'] ?? [];
        } catch (\Throwable $e) {
            $this->warn("Search {$search->id} failed: " . $e->getMessage());

            return [];
        }
        $model = $search->model();
        $new = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $new = array_merge($new, $model::whereIn('id', $chunk)->where('created_at', '>', $since)->orderByDesc('id')->pluck('id')->all());
        }

        return $new;
    }

    /** @return array{manuscripts?: int, works?: int, edits?: int} */
    private function news(Follow $follow, CarbonInterface $since): array
    {
        $record = $follow->followable;
        $id = $record->getKey();
        $edits = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $id)->where('created_at', '>', $since)
            ->where('action', '!=', 'create')->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $follow->user_id))->count();

        return match (true) {
            $record instanceof Work => [
                'manuscripts' => Manuscript::where('work_id', $id)->where('created_at', '>', $since)->count(),
                'edits' => $edits,
            ],
            $record instanceof Person => [
                'works' => Work::where('author_id', $id)->where('created_at', '>', $since)->count(),
                // the person's part in a manuscript, the scribe's included, is in manuscript_people
                'manuscripts' => Manuscript::where('created_at', '>', $since)
                    ->whereIn('id', DB::table('manuscript_people')->select('manuscript_id')->where('person_id', $id))->count(),
                'edits' => $edits,
            ],
            $record instanceof Library => [
                'manuscripts' => Manuscript::where('library_id', $id)->where('created_at', '>', $since)->count(),
                'edits' => $edits,
            ],
            default => [],
        };
    }
}
