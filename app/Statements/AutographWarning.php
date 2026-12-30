<?php

namespace App\Statements;

use App\Models\Manuscript;
use App\Models\Work;
use App\Support\Fa;

/**
 * «کاتب = مؤلف» stores the person, so the scribe of an author's own copy does not follow the author of its work, and
 * the other way round: when one of the two is changed the reviewer is told, and decides (the user's decision of 29 Azar
 * 1405, docs/plans/statement-model-phase2.md; step 14.926). Nothing is changed here.
 *
 * An author's own copy is one marked «دستخط مؤلف», or one whose scribe is the author of its work. The words go to the
 * signed-in user's next page; a batch command has nobody to tell, and what it leaves apart is found by the check
 * App\Statements\Checks\AutographNotByAuthor.
 */
final class AutographWarning
{
    /** No more than this many in one request: a merge may move a hundred copies. */
    private const MOST = 4;

    public static function workSaved(Work $work): void
    {
        if (! $work->wasChanged('author_id') || ! self::told()) {
            return;
        }
        $before = $work->getOriginal('author_id');
        $copies = Manuscript::query()->where('work_id', $work->id)
            ->where(fn ($q) => $q->where('is_autograph', true)->when($before, fn ($q) => $q->orWhere('scribe_id', $before)))
            ->when($work->author_id, fn ($q) => $q->where(fn ($q) => $q->whereNull('scribe_id')->orWhere('scribe_id', '!=', $work->author_id)))
            ->orderBy('id')->pluck('id');
        if ($copies->isEmpty()) {
            return;
        }
        $list = Fa::digits($copies->take(10)->implode('، ')) . ($copies->count() > 10 ? ' و …' : '');
        $n = Fa::digits((string) $copies->count());
        self::tell($before
            ? "مؤلف این اثر عوض شد و {$n} نسخۀ دستخط مؤلف دارد که کاتبشان عوض نشده است. اگر کاتب آن‌ها هم باید عوض شود، در صفحۀ هر نسخه اصلاح کنید (شناسۀ نسخه‌ها: {$list})."
            : "این اثر مؤلف گرفت و {$n} نسخۀ دستخط مؤلف دارد. اگر کاتب آن‌ها همین شخص است، در صفحۀ هر نسخه ثبت کنید (شناسۀ نسخه‌ها: {$list}).");
    }

    public static function copySaved(Manuscript $copy): void
    {
        if (! $copy->wasChanged(['scribe_id', 'work_id', 'is_autograph']) || ! self::told()) {
            return;
        }
        $author = $copy->work_id ? Work::query()->whereKey($copy->work_id)->value('author_id') : null;

        if ($copy->wasChanged('work_id')) {
            if (($copy->is_autograph || ($copy->scribe_id && self::authorOf($copy->getOriginal('work_id')) === (int) $copy->scribe_id))
                && $author && (int) $author !== (int) $copy->scribe_id) {
                self::tell('نسخۀ ' . Fa::digits((string) $copy->id) . ' دستخط مؤلف ثبت شده و به اثری رفت که مؤلفش شخص دیگری است. کاتب نسخه عوض نشده است؛ اگر باید عوض شود، در صفحۀ نسخه اصلاح کنید.');
            }

            return;
        }
        if ($copy->wasChanged('scribe_id')) {
            $before = $copy->getOriginal('scribe_id');
            if (($copy->is_autograph || ($before && $author && (int) $before === (int) $author)) && $author && (int) $author !== (int) $copy->scribe_id) {
                $others = Manuscript::query()->where('work_id', $copy->work_id)->whereKeyNot($copy->id)->count();
                self::tell('نسخۀ ' . Fa::digits((string) $copy->id) . ' دستخط مؤلف ثبت شده و کاتبش عوض شد. مؤلف اثر عوض نشده است؛ اگر او هم باید عوض شود، در صفحۀ اثر اصلاح کنید (اثر '
                    . Fa::digits((string) $others) . ' نسخۀ دیگر دارد).');
            }

            return;
        }
        if (! $copy->is_autograph && $copy->scribe_id && $author && (int) $author === (int) $copy->scribe_id) {
            self::tell('علامت «دستخط مؤلف» از نسخۀ ' . Fa::digits((string) $copy->id) . ' برداشته شد، ولی کاتب آن هنوز مؤلف اثر است. اگر کاتب کس دیگری است، در صفحۀ نسخه اصلاح کنید.');
        }
    }

    private static function authorOf(mixed $workId): ?int
    {
        $author = $workId ? Work::query()->whereKey($workId)->value('author_id') : null;

        return $author ? (int) $author : null;
    }

    /** Somebody is there to read it: a signed-in user's request, not a command. */
    private static function told(): bool
    {
        return ! app()->runningInConsole() || app()->runningUnitTests() ? auth()->check() && app()->bound('session') : false;
    }

    private static function tell(string $words): void
    {
        $said = array_filter(explode("\n", (string) session('warning')));
        if (count($said) >= self::MOST || in_array($words, $said, true)) {
            return;
        }
        session()->flash('warning', implode("\n", [...$said, $words]));
    }
}
