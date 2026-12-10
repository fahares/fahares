<?php

namespace App\Support;

use App\Models\Bookmark;
use App\Models\Note;

/** The free tags of the desk's bookmarks and notes (step 14.596, backlog item 189). */
class Tags
{
    public const MAX = 10;

    public const LENGTH = 30;

    /** The tags of a typed list («نسخه‌شناسی، تصحیح، #منطق») or an array: trimmed, without «#», each once; null for none. */
    public static function clean(string|array|null $input): ?array
    {
        $words = is_array($input) ? $input : preg_split('/[,،;\n]+/u', (string) $input);
        $tags = [];
        foreach ($words as $word) {
            $tag = mb_substr(trim(preg_replace('/\s+/u', ' ', ltrim(trim((string) $word), '#'))), 0, self::LENGTH);
            if ($tag !== '' && ! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        return array_slice($tags, 0, self::MAX) ?: null;
    }

    /** The user's tags with how many bookmarks and notes carry each, the most used first. */
    public static function forUser(int $userId): array
    {
        $counts = [];
        foreach ([Bookmark::class, Note::class] as $model) {
            foreach ($model::where('user_id', $userId)->whereNotNull('tags')->limit(5000)->pluck('tags') as $tags) {
                foreach ((array) $tags as $tag) {
                    $counts[$tag] = ($counts[$tag] ?? 0) + 1;
                }
            }
        }
        arsort($counts);

        return $counts;
    }
}
