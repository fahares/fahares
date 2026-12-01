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
     * «سپاس‌گزاری» (step 14.499): the page's introduction, then the visible acknowledgments in the panel's order,
     * each once, with its categories as labels (step 14.503; 14.501 repeated one under each of its categories).
     */
    public function thanks()
    {
        $page = Page::where('slug', 'thanks')->firstOrFail();
        $items = Acknowledgment::visible()->ordered()->get();

        return view('pages.thanks', compact('page', 'items'));
    }
}
