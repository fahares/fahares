<?php

namespace App\Http\Controllers;

use App\Jobs\ExportSearchResults;
use App\Support\ExportQuota;
use App\Support\MemoryLimit;
use App\Support\PageList;
use App\Support\SearchExport;
use Illuminate\Http\Request;

/**
 * The export of a page's own list (backlog item 202, the second kind): a source's linked list and a cataloger's
 * copies (App\Support\PageList), with the same limits, queue and daily quota as a search's export.
 */
class ListExportController extends Controller
{
    private const PARAMS = ['list', 'source', 'type', 'volume', 'library', 'q', 'cataloger'];

    public function export(Request $request)
    {
        $list = PageList::resolve($request->only(self::PARAMS)) ?? abort(404);
        $remaining = ExportQuota::remaining($request->user(), $request->ip());
        if ($remaining === 0) {
            return ExportQuota::refuse($request->user());
        }
        MemoryLimit::raiseTo('192M');
        $ids = ($list['ids'])(min($request->user() ? SearchExport::MEMBER_LIMIT : SearchExport::GUEST_LIMIT, $remaining));
        ExportQuota::take($request->user(), $request->ip(), count($ids));
        $name = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', 'فهارس-' . $list['name']), '-');

        return SearchExport::download(PageList::records($list['type'], $ids), $list['type'], $request->input('format') === 'csv' ? 'csv' : 'xlsx', $name);
    }

    public function queue(Request $request)
    {
        $params = array_filter($request->only(self::PARAMS), fn ($v) => $v !== null && $v !== '');
        PageList::resolve($params) ?? abort(404);
        $rows = min(max(1, (int) $request->input('total', SearchExport::QUEUED_LIMIT)), SearchExport::QUEUED_LIMIT, ExportQuota::remaining($request->user(), $request->ip()));
        if ($rows === 0) {
            return ExportQuota::refuse($request->user());
        }
        ExportQuota::take($request->user(), $request->ip(), $rows);
        ExportSearchResults::dispatch($request->user()->id, $params, $request->input('format') === 'csv' ? 'csv' : 'xlsx', $rows);

        return back()->with('success', __('ساخت فایل کامل آغاز شد. وقتی آماده شد، پیوند دانلودش را در اعلان‌ها و ایمیل‌تان می‌فرستیم.'));
    }
}
