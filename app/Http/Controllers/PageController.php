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

    /**
     * «سپاس‌گزاری» (step 14.499): the page's introduction, then the visible acknowledgments by category; one in
     * several categories is shown under each (step 14.501).
     */
    public function thanks()
    {
        $page = Page::where('slug', 'thanks')->firstOrFail();
        $all = Acknowledgment::visible()->ordered()->get();
        $groups = collect(Acknowledgment::CATEGORIES)
            ->map(fn ($label, $key) => ['label' => $label, 'items' => $all->filter(fn ($a) => $a->inCategory($key))])
            ->filter(fn ($group) => $group['items']->isNotEmpty());

        return view('pages.thanks', compact('page', 'groups'));
    }
}
