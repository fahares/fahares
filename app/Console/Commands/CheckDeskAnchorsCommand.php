<?php

namespace App\Console\Commands;

use App\Models\NoteLink;
use App\Support\TextAnchor;
use Illuminate\Console\Command;

/**
 * Checks the pieces of source text that desk notes are on (step 14.570, backlog item 118): a quote no longer in its
 * page's or entry's text, as the text was imported again or corrected, is marked lost (the desk and the page say
 * so and keep the quote); one found again is unmarked. The page finds a quote by its words each time it is shown,
 * so nothing is moved here. Run each night, after the day's imports.
 */
class CheckDeskAnchorsCommand extends Command
{
    protected $signature = 'desk:check-anchors';

    protected $description = 'Marks the desk notes whose piece of source text is no longer in the text';

    public function handle(): int
    {
        $checked = $lost = $found = 0;
        // the notes' pieces, then the readers' links from pieces to records (step 14.591)
        foreach ([NoteLink::class, \App\Models\TextLink::class] as $model) {
            $this->check($model, $checked, $lost, $found);
        }
        $this->info("{$checked} quotes checked: {$lost} lost, {$found} found again.");

        return self::SUCCESS;
    }

    private function check(string $model, int &$checked, int &$lost, int &$found): void
    {
        $model::with('linkable')->whereNotNull('quote')->orderBy('linkable_type')->orderBy('linkable_id')->orderBy('page')
            ->chunkById(500, function ($links) use (&$checked, &$lost, &$found) {
                foreach ($links->groupBy(fn ($l) => $l->linkable_type . ':' . $l->linkable_id . ':' . $l->page) as $group) {
                    $text = TextAnchor::textOf($group->first()->linkable, $group->first()->page);
                    if ($text === null) {
                        continue;
                    }
                    foreach ($group as $link) {
                        $checked++;
                        $isLost = ! TextAnchor::found($link->quote, $text, $link->prefix, $link->suffix);
                        if ($isLost !== $link->lost) {
                            $link->update(['lost' => $isLost]);
                            $isLost ? $lost++ : $found++;
                        }
                    }
                }
            });
    }
}
