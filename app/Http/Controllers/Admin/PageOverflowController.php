<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\PageOverflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** «اسکرول افقی» (step 14.881): the elements that made a page scroll sideways on a phone, see PageOverflows */
class PageOverflowController extends Controller
{
    public function index(Request $request)
    {
        $mended = $request->query('show') === 'mended';
        $rows = DB::table('page_overflows')
            ->when($mended, fn ($q) => $q->whereNotNull('mended_at')->orderByDesc('mended_at'), fn ($q) => $q->whereNull('mended_at')->orderByDesc('hits'))
            ->orderByDesc('id')->paginate(50)->withQueryString();

        return view('admin.page_overflows.index', [
            'rows' => $rows,
            'mended' => $mended,
            'counts' => ['open' => DB::table('page_overflows')->whereNull('mended_at')->count(),
                'mended' => DB::table('page_overflows')->whereNotNull('mended_at')->count()],
            'keepDays' => PageOverflows::KEEP_DAYS,
        ]);
    }

    /** Marks a problem as mended; a later report opens it again by itself */
    public function mend(int $overflow)
    {
        DB::table('page_overflows')->where('id', $overflow)->update(['mended_at' => now('UTC')]);

        return back()->with('success', 'برطرف‌شده علامت خورد. اگر دوباره دیده شود، خودش به فهرست باز برمی‌گردد.');
    }
}
