<?php

namespace App\Support;

use App\Models\Manuscript;
use App\Models\Script;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A copy's scripts as links (manuscript_script), which the filters and counts read, written from its «نوع خط» as
 * ManuscriptCreator writes them (step 14.477). The links before and after go into the audit log as script_links, and
 * a rollback puts the earlier ones back (AuditLogController::rollbackVerify).
 */
class CopyScripts
{
    /** @return list<array{script_id: int, is_primary: bool}> */
    public static function links(int $manuscriptId): array
    {
        return DB::table('manuscript_script')->where('manuscript_id', $manuscriptId)->orderByDesc('is_primary')->orderBy('script_id')
            ->get(['script_id', 'is_primary'])->map(fn ($r) => ['script_id' => (int) $r->script_id, 'is_primary' => (bool) $r->is_primary])->all();
    }

    /** The names of the scripts a wording links to, in order, the first the main hand: «نسخ شکسته» → [نسخ, شکسته نستعلیق] */
    public static function namesOf(?string $wording): array
    {
        return $wording === null || trim($wording) === '' ? [] : array_values(ScriptNameCleaner::clean($wording)['scripts']);
    }

    /**
     * Relinks the copy to the scripts its wording names, making a script the site lacks. A wording that names none
     * leaves the links as they are.
     *
     * @return array{old: list<array>, new: list<array>}
     */
    public static function sync(Manuscript $manuscript, ?string $wording): array
    {
        $old = self::links($manuscript->id);
        $names = self::namesOf($wording);
        if (! $names) {
            return ['old' => $old, 'new' => $old];
        }
        $rows = [];
        foreach ($names as $i => $name) {
            $script = Script::where('name', $name)->first();
            if (! $script) {
                $script = Script::create(['name' => $name, 'slug' => Str::uuid()->toString()]);
                $script->update(['slug' => (Str::slug($name) ?: 'script') . '-' . $script->id]);
                \App\Suggestions\Vocabularies::flush();
            }
            $rows[] = ['script_id' => $script->id, 'is_primary' => $i === 0];
        }
        self::restore($manuscript->id, $rows);

        return ['old' => $old, 'new' => self::links($manuscript->id)];
    }

    /** Puts these links in place of the copy's own, and recounts the scripts on either side. */
    public static function restore(int $manuscriptId, array $rows): void
    {
        $before = DB::table('manuscript_script')->where('manuscript_id', $manuscriptId)->pluck('script_id')->all();
        DB::table('manuscript_script')->where('manuscript_id', $manuscriptId)->delete();
        DB::table('manuscript_script')->insertOrIgnore(array_map(fn ($r) => ['manuscript_id' => $manuscriptId,
            'script_id' => (int) $r['script_id'], 'is_primary' => (bool) $r['is_primary']], $rows));
        foreach (array_unique([...$before, ...array_column($rows, 'script_id')]) as $id) {
            DB::table('scripts')->where('id', $id)->update(['manuscripts_count' => DB::table('manuscript_script')->where('script_id', $id)->count()]);
        }
    }
}
