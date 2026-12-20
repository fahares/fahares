<?php

namespace App\Http\Controllers;

use App\Support\BotTrap;
use Illuminate\Http\Request;

/** The page of the bot trap (App\Support\BotTrap, step 14.789): notes the hit and answers like a plain, empty page */
class BotTrapController extends Controller
{
    public function show(Request $request, int $shelf)
    {
        BotTrap::caught($request);

        return response('<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex, nofollow"><title>' . $shelf . '</title></head><body></body></html>', 200, ['X-Robots-Tag' => 'noindex, nofollow']);
    }
}
