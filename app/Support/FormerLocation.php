<?php

namespace App\Support;

/** One former place of a copy (metadata.former_locations), as the copy's page and its correction history read it. */
class FormerLocation
{
    /**
     * Where the copy sat in the former volume (step 14.80): «برگ ۲۱۳پ تا ۲۴۶پ (۳۴ برگ)», or the leaf count alone.
     * A copy that two catalogues described was often one treatise of a collection the present library split up.
     */
    public static function extent(array $former): ?string
    {
        $from = trim((string) ($former['range_from'] ?? ''));
        $to = trim((string) ($former['range_to'] ?? ''));
        $folios = (int) ($former['folios'] ?? 0);
        $count = $folios > 0 ? trans_choice(':count برگ', $folios, ['count' => Num::num($folios)]) : null;
        if ($from !== '' && $to !== '') {
            return __('برگ :from تا :to', ['from' => Num::digits($from), 'to' => Num::digits($to)]) . ($count ? ' (' . $count . ')' : '');
        }

        return $count;
    }
}
