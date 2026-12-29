<?php

namespace App\Http\Controllers;

use App\Support\PageOverflows;
use App\Support\SiteMetrics;
use Illuminate\Http\Request;

/** A page that scrolled sideways on a phone reports it here (step 14.881); as light as the visit beacon */
class OverflowBeaconController extends Controller
{
    public function __invoke(Request $request)
    {
        if ($line = PageOverflows::line($request)) {
            SiteMetrics::write([$line]);
        }

        return response()->noContent();
    }
}
