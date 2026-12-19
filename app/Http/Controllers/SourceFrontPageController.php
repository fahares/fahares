<?php

namespace App\Http\Controllers;

use App\Models\Source;
use App\Models\SourceVolume;
use App\Support\FrontPage;

/**
 * A page of a volume's front matter (step 14.759): /sources/{code}/{volume}/front/{position}, read on into the
 * volume's printed page 1. noindex, like the printed pages.
 */
class SourceFrontPageController extends Controller
{
    public function show(string $code, int $volume, int $position)
    {
        $source = Source::where('code', $code)->firstOrFail();
        $sourceVolume = SourceVolume::where('source_id', $source->id)->where('volume_number', $volume)->first();
        $front = $sourceVolume ? FrontPage::find($source, $sourceVolume, $position) : null;
        abort_if(! $front, 404);

        return view('source-pages.front', ['front' => $front]);
    }
}
