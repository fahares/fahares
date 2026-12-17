<?php

namespace App\Jobs;

use App\Http\Controllers\SearchController;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceItem;
use App\Models\User;
use App\Models\Work;
use App\Notifications\Notice;
use App\Support\Num;
use App\Support\MemoryLimit;
use App\Support\SearchExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * A search export larger than a request can build (backlog item 83, phase 4): the ids of up to QUEUED_LIMIT results
 * in their order, then the records 500 at a time, written row by row to a file on the uploads volume; the user is
 * sent its signed link, good for KEEP_DAYS days.
 */
class ExportSearchResults implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Seconds; 50 000 manuscripts take a few minutes */
    public int $timeout = 900;

    public int $tries = 1;

    private const MODELS = SearchController::MODELS;

    /**
     * $params are a search's, or a page list's with «list» (App\Support\PageList, backlog item 202); $limit is the rows
     * the user's daily quota left when it was queued (App\Support\ExportQuota), null in jobs queued before it.
     */
    public function __construct(public int $userId, public array $params, public string $format, public ?int $limit = null) {}

    public function handle(): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }
        MemoryLimit::raiseTo('256M');
        // A worker runs many exports: the ids of the field words are looked up afresh for each
        \App\Support\FieldTerms::flush();

        $limit = min(SearchExport::QUEUED_LIMIT, $this->limit ?? SearchExport::QUEUED_LIMIT);
        if (isset($this->params['list'])) {
            $list = \App\Support\PageList::resolve($this->params);
            if (! $list) {
                return;
            }
            ['type' => $type, 'ids' => $ids] = ['type' => $list['type'], 'ids' => ($list['ids'])($limit)];
            $query = '';
            $records = \App\Support\PageList::records($type, $ids);
        } else {
            $request = Request::create('/search', 'GET', $this->params);
            $request->setUserResolver(fn () => $user);
            ['type' => $type, 'query' => $query, 'ids' => $ids] = app(SearchController::class)->exportIds($request, $limit);
            $records = $this->records($type, $ids);
        }

        // An unguessable name: the link is the only way to the file
        $file = bin2hex(random_bytes(16)) . '.' . $this->format;
        Storage::disk('public')->makeDirectory(SearchExport::DIRECTORY);
        SearchExport::write($records, $type, $this->format, Storage::disk('public')->path(SearchExport::DIRECTORY . '/' . $file));

        $link = URL::temporarySignedRoute('search.export.file', now()->addDays(SearchExport::KEEP_DAYS), ['file' => $file]);
        $user->notify($user->inLanguage(fn () => new Notice('search.export_ready', __('خروجی جست‌وجو آماده است'),
            [$query !== ''
                ? trans_choice('خروجی جست‌وجوی «:query» با :count ردیف ساخته شد.', count($ids), ['query' => $query, 'count' => Num::num(count($ids))])
                : trans_choice('خروجی فهرست با :count ردیف ساخته شد.', count($ids), ['count' => Num::num(count($ids))]),
                trans_choice('این پیوند تا :count روز کار می‌کند.', SearchExport::KEEP_DAYS, ['count' => Num::num(SearchExport::KEEP_DAYS)])],
            $link, __('دانلود فایل'))));
    }

    /** The records in the order of the ids, read 500 at a time so a large file does not hold them all */
    private function records(string $type, array $ids): \Generator
    {
        $model = self::MODELS[$type];
        foreach (array_chunk($ids, 500) as $chunk) {
            $query = $model::query()->whereKey($chunk);
            $query->with(SearchController::WITH[$type]);
            $records = $query->get()->keyBy('id');
            foreach ($chunk as $id) {
                if ($record = $records->get($id)) {
                    yield $record;
                }
            }
        }
    }
}
