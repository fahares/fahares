<?php

namespace App\Http\Controllers;

use App\Models\Manuscript;
use App\Support\Num;
use App\Support\Vocab;
use Illuminate\Http\Request;

/**
 * Two to five manuscripts side by side (step 14.570, backlog item 189): a row per feature, the rows that differ
 * marked, and the incipit and explicit compared word by word with a base column, the first unless the reader picks another (step 14.596). The copies of the first one's
 * work can be added from a list. Open to every reader; `noindex`.
 */
class CompareController extends Controller
{
    public const MAX = 5;

    /** The features compared, by row: label => a function of the manuscript. */
    public static function rows(): array
    {
        return [
            __('اثر') => fn (Manuscript $m) => $m->work?->primary_title,
            __('کتابخانه') => fn (Manuscript $m) => implode('، ', array_filter([$m->libraryRecord?->tr('name') ?? (is_string($m->library) ? Vocab::term($m->library) : null), Vocab::term($m->city)])),
            __('شمارۀ نسخه') => fn (Manuscript $m) => $m->shelfmark ? Num::digits($m->shelfmark) : null,
            __('کاتب') => fn (Manuscript $m) => $m->scribe?->tr('name') ?? $m->scribe_name,
            __('تاریخ کتابت') => fn (Manuscript $m) => $m->copy_date_raw ? Num::digits($m->copy_date_raw) : ($m->copy_date_hijri_year ? Num::digits(__(':year ق', ['year' => $m->copy_date_hijri_year])) : null),
            __('جای کتابت') => fn (Manuscript $m) => $m->copy_place ?: Vocab::term($m->copy_city),
            __('خط') => fn (Manuscript $m) => Vocab::terms($m->script_names),
            __('اندازه') => fn (Manuscript $m) => $m->extentLabel(),
            __('سطر') => fn (Manuscript $m) => $m->lines ? Num::digits($m->lines) : null,
            __('قطع') => fn (Manuscript $m) => $m->dimensions ? Num::digits($m->dimensions) : null,
            __('کاغذ') => fn (Manuscript $m) => $m->paper,
            __('جلد') => fn (Manuscript $m) => $m->binding,
            __('ویژگی‌ها') => fn (Manuscript $m) => implode('، ', array_keys(array_filter(self::flags($m)))),
        ];
    }

    /** @return array<string, bool> */
    private static function flags(Manuscript $m): array
    {
        return [
            __('به خط مؤلف') => (bool) $m->is_autograph, __('حواشی به خط مؤلف') => (bool) $m->has_author_marginalia,
            __('مقابله با نسخۀ مؤلف') => (bool) $m->collated_with_author_copy, __('تذهیب') => (bool) $m->is_illuminated,
            __('نگاره') => (bool) $m->is_illustrated, __('تصحیح‌شده') => (bool) $m->is_corrected, __('محشّی') => (bool) $m->has_marginal_notes,
            __('جدول‌کشی') => (bool) $m->is_ruled, __('رکابه') => (bool) $m->has_catchwords, __('مقابله و بلاغ') => (bool) $m->is_collated,
            __('عکسی') => (bool) $m->is_facsimile,
        ];
    }

    public function show(Request $request)
    {
        $ids = collect(explode(',', (string) $request->query('ms')))->map(fn ($id) => (int) $id)->filter()->unique()->take(self::MAX)->values();
        $found = Manuscript::with(['work', 'libraryRecord', 'scribe'])->whereIn('id', $ids)->get()->keyBy('id');
        $copies = $ids->map(fn ($id) => $found[$id] ?? null)->filter()->values();

        $table = [];
        foreach (self::rows() as $label => $value) {
            $cells = $copies->map(fn ($m) => $value($m))->all();
            if (array_filter($cells, fn ($c) => filled($c))) {
                $table[] = ['label' => $label, 'cells' => $cells, 'differs' => count(array_unique(array_map(fn ($c) => (string) $c, $cells))) > 1];
            }
        }
        $texts = [
            __('آغاز') => $copies->map(fn ($m) => $m->incipit ? Num::digits($m->incipit) : null)->all(),
            __('انجام') => $copies->map(fn ($m) => $m->explicit ? Num::digits($m->explicit) : null)->all(),
        ];

        // the other copies of the first one's work, to add
        $first = $copies->first();
        $others = $first && $copies->count() < self::MAX ? Manuscript::with('libraryRecord')->where('work_id', $first->work_id)
            ->whereNotIn('id', $copies->pluck('id'))->orderBy('copy_date_hijri_year')->orderBy('id')->limit(300)
            ->get(['id', 'work_id', 'library_id', 'library', 'city', 'shelfmark', 'copy_date_raw', 'copy_date_hijri_year']) : collect();

        return view('compare', ['copies' => $copies, 'table' => array_values($table), 'texts' => $texts, 'others' => $others, 'max' => self::MAX]);
    }
}
