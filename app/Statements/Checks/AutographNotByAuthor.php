<?php

namespace App\Statements\Checks;

use Illuminate\Support\Facades\DB;

/**
 * A copy marked «دستخط مؤلف» whose scribe is not the author of its work: the author was changed, the copy was moved
 * to another work, or the work got its author after the copy was read, and nobody was there to ask (a batch command),
 * or the reviewer who was asked has not decided (the user's decision of 29 Azar 1405; step 14.926,
 * App\Statements\AutographWarning). A work with no author as a person is not listed: there is nobody to compare with.
 */
final class AutographNotByAuthor implements Check
{
    public function key(): string
    {
        return 'autograph_not_by_author';
    }

    public function find(): iterable
    {
        $rows = DB::table('manuscripts as m')->join('works as w', 'w.id', '=', 'm.work_id')
            ->leftJoin('people as a', 'a.id', '=', 'w.author_id')->leftJoin('people as s', 's.id', '=', 'm.scribe_id')
            ->where('m.is_autograph', true)->whereNotNull('w.author_id')
            ->where(fn ($q) => $q->whereNull('m.scribe_id')->orWhereColumn('m.scribe_id', '!=', 'w.author_id'))
            ->orderBy('m.id')->get(['m.id', 'a.name as author', 's.name as scribe', 'm.scribe_name']);

        foreach ($rows as $row) {
            $scribe = $row->scribe ?? $row->scribe_name;
            yield ['record' => (int) $row->id,
                'why' => "marked as the author's own copy; the work's author is {$row->author}, the scribe " . ($scribe ? "is {$scribe}" : 'is not a person'),
                'fa' => "دستخط مؤلف ثبت شده؛ مؤلف اثر «{$row->author}» است و کاتب " . ($scribe ? "«{$scribe}»" : 'به شخصی پیوند ندارد')];
        }
    }
}
