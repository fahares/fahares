<?php

namespace App\Http\Controllers;

use App\Models\Acknowledgment;
use App\Models\Page;

class PageController extends Controller
{
    public function about()
    {
        $page = Page::where('slug', 'about')->firstOrFail();

        return view('pages.show', compact('page'));
    }

    /** «سپاس‌گزاری» (step 14.499): the page's introduction, then the visible acknowledgments by category. */
    public function thanks()
    {
        $page = Page::where('slug', 'thanks')->firstOrFail();
        $byCategory = Acknowledgment::visible()->ordered()->get()->groupBy('category');
        $groups = collect(Acknowledgment::CATEGORIES)
            ->filter(fn ($label, $key) => $byCategory->has($key))
            ->map(fn ($label, $key) => ['label' => $label, 'items' => $byCategory[$key]]);

        return view('pages.thanks', compact('page', 'groups'));
    }
}
