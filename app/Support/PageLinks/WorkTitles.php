<?php

namespace App\Support\PageLinks;

use Illuminate\Support\Facades\DB;

/** The titles a work has on the site, for comparing with a printed heading: each work's read once. */
class WorkTitles
{
    /** @var array<int, list<string>> the titles of each work looked at */
    private array $titles = [];

    /** Whether one of the work's titles is the heading's, or one of its names around «=» («آتشکده = فرهنگ ادویه»). */
    public function agrees(int $work, string $heading): bool
    {
        if (! $work) {
            return false;
        }
        $this->titles[$work] ??= (function () use ($work) {
            $w = DB::table('works')->where('id', $work)->first(['primary_title', 'clean_title', 'alternative_titles']);
            $titles = $w ? [$w->primary_title, $w->clean_title] : [];
            foreach ((array) json_decode((string) ($w->alternative_titles ?? ''), true) as $alt) {
                $titles[] = is_array($alt) ? ($alt['title'] ?? null) : $alt;
            }

            return array_values(array_unique(array_filter($titles, fn ($t) => is_string($t) && trim($t) !== '')));
        })();
        foreach (preg_split('/\s+=\s+/u', $heading) as $name) {
            foreach ($this->titles[$work] as $title) {
                if (Titles::agree($title, $name)) {
                    return true;
                }
            }
        }

        return false;
    }
}
