<?php

namespace App\Http\Controllers;

use App\Models\Cataloger;
use App\Review\CollectiveReview;
use App\Suggestions\Contributions;
use App\Models\HomeItem;
use App\Models\Library;
use App\Models\Subject;
use App\Support\SiteStats;

class HomeController extends Controller
{
    public function index()
    {
        $stats = SiteStats::all();

        // Direct indexed queries (< 1ms execution time)
        $topSubjects = Subject::orderByDesc('works_count')->take(8)->get();
        $topLibraries = Library::orderByDesc('manuscripts_count')->take(8)->get();

        $hero = HomeItem::section('hero')->active()->forLocale()->first();
        // The slides are the Jarideh's posts: out of the home page while the Jarideh is off (config app.posts_public, step 14.411)
        $slides = config('app.posts_public') ? HomeItem::section('slides')->active()->forLocale()->get() : collect();
        $treasures = HomeItem::section('treasures')->active()->forLocale()->get();
        $homeCatalogers = Cataloger::whereNotNull('home_order')->orderBy('home_order')->get();

        // One example of each way of searching, drawn afresh on each visit
        $suggestedSearches = collect($this->getSuggestedSearchesPool())->map(fn ($group) => collect($group)->random())->values()->all();

        $contributions = $this->contributions();

        return view('home', compact('stats', 'topSubjects', 'topLibraries', 'hero', 'slides', 'treasures', 'homeCatalogers', 'suggestedSearches', 'contributions'));
    }

    /**
     * The strip under the search sheet (backlog item 80): the approved corrections in short, the latest of them, and
     * how much «تصحیح جمعی» still waits for.
     */
    private function contributions(): array
    {
        return \Illuminate\Support\Facades\Cache::remember('home.contributions.' . app()->getLocale(), 600, function () {
            $all = Contributions::publicQuery();
            $latest = (clone $all)->with(['user', 'suggestable'])->orderByDesc('reviewed_at')->orderByDesc('id')->first();
            $summary = $latest ? Contributions::summary($latest) : null;

            return [
                'total' => (clone $all)->count(),
                'researchers' => (clone $all)->whereNotNull('user_id')->distinct()->count('user_id'),
                'latest' => $summary ? ['action' => $summary['action'], 'record' => $summary['record']] : null,
                'waiting' => collect(CollectiveReview::counts())->sum('waiting'),
            ];
        });
    }

    /**
     * The examples under the home search box (backlog item 83): each group teaches one thing the box understands, an
     * exact phrase, a word left out, either of two, a shelfmark, a catalogue page, and one of each group is shown.
     * Each was checked on the live site to find records.
     */
    private function getSuggestedSearchesPool(): array
    {
        $ex = fn (string $q, string $type, string $hint) => ['label' => $q, 'hint' => $hint, 'url' => route('search', ['q' => $q, 'type' => $type, 'ex' => 1], false)];

        return [
            'phrase' => [
                $ex('"' . __('شرح لمعه') . '"', 'works', __('عبارت دقیق: واژه‌ها کنار هم و به همین ترتیب')),
                $ex('"' . __('نهج البلاغه') . '"', 'works', __('عبارت دقیق: واژه‌ها کنار هم و به همین ترتیب')),
                $ex('"' . __('کشف الغمه') . '"', 'works', __('عبارت دقیق: واژه‌ها کنار هم و به همین ترتیب')),
            ],
            'exclude' => [
                $ex(__('دیوان -حافظ'), 'works', __('بی این واژه: دیوان‌ها جز دیوان حافظ')),
                $ex(__('اربعین -حدیث'), 'works', __('بی این واژه: «-» پیش از واژه‌ای که نباید باشد')),
                $ex(__('رساله -فقه'), 'works', __('بی این واژه: «-» پیش از واژه‌ای که نباید باشد')),
            ],
            'either' => [
                $ex(__('کافی | شافی'), 'works', __('این یا آن: هر کدام از دو عبارت')),
                $ex(__('گلستان | بوستان'), 'works', __('این یا آن: هر کدام از دو عبارت')),
                $ex('"' . __('شیخ بهایی') . '"' . ' | ' . __('میرداماد'), 'authors', __('این یا آن: هر کدام از دو نام')),
            ],
            'combined' => [
                $ex('"' . __('شرح لمعه') . '"' . ' -' . __('حاشیه'), 'works', __('عبارت دقیق و بی واژۀ «حاشیه»، با هم')),
            ],
            'shelfmark' => [
                $ex(__('مجلس ۱۱۸۹'), 'manuscripts', __('شمارۀ نسخه: نام کتابخانه و شماره')),
            ],
            'catalogue' => [
                $ex(__('مرعشی ج ۳۳ ص ۲۹۴'), 'manuscripts', __('صفحۀ فهرست: نسخه‌ای که فهرست مرعشی در این صفحه معرفی کرده')),
                $ex(__('ذریعه ج ۳ ص ۴۰۲'), 'works', __('صفحۀ الذریعه: مدخل‌های این صفحه')),
            ],
        ];
    }
}
