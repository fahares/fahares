<?php

namespace App\Http\Controllers;

use App\Support\PageViews;
use Illuminate\Http\Request;

/**
 * Visit stats (step 14.473): the browser that ran a counted page sends its tag back here (app.js), and only then
 * is the view noted. Without a session, cookies or a CSRF token, so the beacon costs no database write.
 */
class VisitBeaconController extends Controller
{
    public function __invoke(Request $request)
    {
        PageViews::recordBeacon($request);

        return response()->noContent();
    }
}
