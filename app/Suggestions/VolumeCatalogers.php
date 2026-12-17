<?php

namespace App\Suggestions;

use App\Models\AuditLog;
use App\Models\CatalogVolume;
use App\Models\Cataloger;
use App\Models\Source;
use App\Sources\SourceMerger;
use App\Sources\VolumeEditor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The people of a source's volumes as a suggestion changes them (step 14.58): «the cataloger of this catalogue, or of
 * one of its volumes, is someone else» replaces the volume's people in that role, «it had another one too» adds one.
 * The change runs through VolumeEditor, as the admin's volume form does (step 14.50), so the copies' catalogers and the
 * counts follow; it is logged once for the source as «volume_people», with each volume's people before and after,
 * which the reviewer's reopen undoes.
 */
class VolumeCatalogers
{
    /** The roles a person has in a volume, as the admin's volume form names them; a public form prints them through __. */
    // @i18n
    public const ROLES = ['cataloger' => 'فهرست‌نگار', 'supervisor' => 'زیر نظر', 'translator' => 'مترجم'];

    public const ACTION = 'volume_people';

    /**
     * The volumes of the source with their people, for the suggestion form and the reviewer: a source volume and its
     * catalogue volume share the id. Volumes without a catalogue volume take no people and are left out.
     *
     * $display: the label and the roles worded in the page's language, for the public form; the panel and the checks read
     * the Persian ones.
     *
     * @return list<array{id: int, number: ?int, label: string, people: string}>
     */
    public static function volumes(Source $source, bool $display = false): array
    {
        $role = fn (string $key) => $display ? __(self::ROLES[$key] ?? $key) : (self::ROLES[$key] ?? $key);

        $volumes = $source->volumes()->with('catalogers:id,name')->orderBy('volume_number')->orderBy('id')->get();
        $catalogued = CatalogVolume::whereIn('id', $volumes->pluck('id'))->pluck('id')->all();

        return $volumes->filter(fn ($v) => in_array($v->id, $catalogued, true))->map(fn ($v) => [
            'id' => $v->id,
            'number' => $v->volume_number,
            'label' => $display
                ? ($v->volume_number ? __('جلد :n', ['n' => \App\Support\Num::digits((string) $v->volume_number)]) : ($v->title ?: __('جلد #:id', ['id' => $v->id])))
                : ($v->volume_number ? 'جلد ' . \App\Support\Fa::digits((string) $v->volume_number) : ($v->title ?: 'جلد #' . $v->id)),
            'people' => $v->catalogers->map(fn ($c) => $c->name . (($c->pivot->role ?? 'cataloger') !== 'cataloger' ? ' (' . $role((string) $c->pivot->role) . ')' : ''))->implode('، '),
        ])->values()->all();
    }

    /**
     * The parts of the source's volumes with their people (step 14.689): a part of a volume, such as one library's
     * pages in a catalogue of several, has catalogers of its own. Its id is written «p{id}», beside the volumes' ids in
     * the public form's list of volumes.
     *
     * @return list<array{id: string, part: int, volume: int, label: string, people: string}>
     */
    public static function parts(Source $source, bool $display = false): array
    {
        if (! \App\Models\CatalogVolumePart::ready()) {
            return [];
        }
        $role = fn (string $key) => $display ? __(self::ROLES[$key] ?? $key) : (self::ROLES[$key] ?? $key);
        $volumes = $source->volumes()->pluck('volume_number', 'id');
        $parts = \App\Models\CatalogVolumePart::with('catalogers:id,name')->whereIn('catalog_volume_id', $volumes->keys())
            ->orderBy('catalog_volume_id')->orderBy('sort')->orderBy('id')->get();

        return $parts->map(function ($part) use ($volumes, $display, $role) {
            $number = $volumes[$part->catalog_volume_id] ?? null;
            $label = $display
                ? ($number ? __('جلد :n، بخش «:title»', ['n' => \App\Support\Num::digits((string) $number), 'title' => $part->title]) : __('بخش «:title»', ['title' => $part->title]))
                : ($number ? 'جلد ' . \App\Support\Fa::digits((string) $number) . '، بخش «' . $part->title . '»' : 'بخش «' . $part->title . '»');

            return ['id' => 'p' . $part->id, 'part' => $part->id, 'volume' => (int) $part->catalog_volume_id, 'label' => $label,
                'people' => $part->catalogers->map(fn ($c) => $c->name . (($c->pivot->role ?? 'cataloger') !== 'cataloger' ? ' (' . $role((string) $c->pivot->role) . ')' : ''))->implode('، ')];
        })->values()->all();
    }

    /** Whether the part is one of a volume of the source. */
    public static function hasPart(Source $source, int $partId): bool
    {
        return in_array($partId, array_column(self::parts($source), 'part'), true);
    }

    /** Whether the volume is one of the source's own catalogue volumes. */
    public static function hasVolume(Source $source, int $volumeId): bool
    {
        return in_array($volumeId, array_column(self::volumes($source), 'id'), true);
    }

    /** A cataloger made from a name the reviewer wrote, as the import makes one. */
    public static function createCataloger(string $name, int $suggestionId): Cataloger
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 3) {
            throw new InvalidArgumentException('نام فهرست‌نگار تازه را بنویسید.');
        }
        $slug = Str::slug($name, '-', null) ?: 'cataloger';
        while (Cataloger::where('slug', $slug)->exists()) {
            $slug .= '-' . Str::lower(Str::random(4));
        }

        return Cataloger::create(['name' => $name, 'slug' => $slug, 'metadata' => ['sources' => ["پیشنهاد #{$suggestionId}"]]]);
    }

    /**
     * Puts the cataloger into the volumes in the role: in place of the volume's people in that role ($replace), or
     * beside them. Logs it and returns the log's old and new people per volume.
     *
     * @param  list<int>  $volumeIds
     * @return array{old: array<int, list<array>>, new: array<int, list<array>>, log: AuditLog}
     */
    public function apply(Source $source, array $volumeIds, Cataloger $cataloger, string $role, bool $replace, int $suggestionId, array $extra = [], array $partIds = []): array
    {
        if (! array_key_exists($role, self::ROLES)) {
            throw new InvalidArgumentException('نقش را انتخاب کنید.');
        }
        $volumeIds = array_values(array_unique(array_map('intval', $volumeIds)));
        $partIds = array_values(array_unique(array_map('intval', $partIds)));
        if ((! $volumeIds && ! $partIds) || array_diff($volumeIds, array_column(self::volumes($source), 'id'))
            || array_diff($partIds, array_column(self::parts($source), 'part'))) {
            throw new InvalidArgumentException('دست‌کم یک جلد یا بخش از همین منبع را انتخاب کنید.');
        }

        $put = fn (array $people) => collect($people)
            ->reject(fn ($p) => $p['cataloger_id'] === $cataloger->id || ($replace && $p['role'] === $role))
            ->push(['cataloger_id' => $cataloger->id, 'role' => $role])->values()->all();
        $old = [];
        $new = [];
        foreach ($volumeIds as $id) {
            $old[$id] = self::people($id);
            $new[$id] = $put($old[$id]);
        }
        // the parts of a volume (step 14.689)
        $oldParts = [];
        $newParts = [];
        foreach ($partIds as $id) {
            $oldParts[$id] = self::partPeople($id);
            $newParts[$id] = $put($oldParts[$id]);
        }
        if ($old == $new && $oldParts == $newParts) {
            throw new InvalidArgumentException('این شخص با همین نقش در جلدهای انتخاب‌شده ثبت شده است؛ تغییری لازم نیست.');
        }

        $effects = $this->write($new) + $this->writeParts($newParts);
        $log = AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Source::class,
            'auditable_id' => $source->id,
            'action' => self::ACTION,
            'old_values' => ['volumes' => $old] + ($partIds ? ['parts' => $oldParts] : []),
            'new_values' => ['volumes' => $new, 'suggestion_id' => $suggestionId, 'effect' => $effects] + ($partIds ? ['parts' => $newParts] : []) + $extra,
            'ip_address' => request()->ip(),
        ]);
        SourceMerger::forget([$source->id]);

        return ['old' => $old, 'new' => $new, 'old_parts' => $oldParts, 'new_parts' => $newParts, 'log' => $log];
    }

    /** Takes a logged change back: each volume gets its people before it, unless it was changed again since. */
    public function undo(AuditLog $log): void
    {
        $volumes = (array) ($log->old_values['volumes'] ?? []);
        foreach ($volumes as $id => $_) {
            if (self::people((int) $id) != array_values((array) ($log->new_values['volumes'][$id] ?? []))) {
                throw new InvalidArgumentException('فهرست‌نگاران جلد #' . $id . ' پس از این تأیید دوباره تغییر کرده‌اند؛ آن را در صفحۀ جلد دستی بازگردانید.');
            }
        }
        $parts = (array) ($log->old_values['parts'] ?? []);
        foreach ($parts as $id => $_) {
            if (self::partPeople((int) $id) != array_values((array) ($log->new_values['parts'][$id] ?? []))) {
                throw new InvalidArgumentException('فهرست‌نگاران بخش #' . $id . ' پس از این تأیید دوباره تغییر کرده‌اند؛ آن را در صفحۀ جلد دستی بازگردانید.');
            }
        }
        $this->write(array_map(fn ($people) => array_values((array) $people), $volumes));
        $this->writeParts(array_map(fn ($people) => array_values((array) $people), $parts));
        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => $log->auditable_type,
            'auditable_id' => $log->auditable_id,
            'action' => 'rollback_' . self::ACTION,
            'old_values' => ['volumes' => $log->new_values['volumes'] ?? [], 'parts' => $log->new_values['parts'] ?? [], 'rolled_back_log_id' => $log->id],
            'new_values' => ['volumes' => $volumes, 'parts' => $parts],
            'ip_address' => request()->ip(),
        ]);
        SourceMerger::forget([(int) $log->auditable_id]);
        // the suggestion goes back to the queue, as every undone approval does
        if ($suggestionId = $log->new_values['suggestion_id'] ?? null) {
            \App\Models\FieldSuggestion::whereKey($suggestionId)->update(['status' => 'pending', 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
        }
    }

    /** @return list<array{cataloger_id: int, role: string}> */
    public static function people(int $volumeId): array
    {
        return DB::table('catalog_volume_cataloger')->where('catalog_volume_id', $volumeId)->orderBy('id')->get(['cataloger_id', 'role'])
            ->map(fn ($r) => ['cataloger_id' => (int) $r->cataloger_id, 'role' => $r->role])->all();
    }

    /** @return list<array{cataloger_id: int, role: string}> */
    public static function partPeople(int $partId): array
    {
        return DB::table('catalog_volume_part_cataloger')->where('catalog_volume_part_id', $partId)->orderBy('id')->get(['cataloger_id', 'role'])
            ->map(fn ($r) => ['cataloger_id' => (int) $r->cataloger_id, 'role' => $r->role ?? 'cataloger'])->all();
    }

    /**
     * @param  array<int, list<array>>  $people  part id => its people; each written through its volume's editor
     * @return array<string, int> «p{id}» => the copies whose cataloger changed
     */
    private function writeParts(array $people): array
    {
        $editor = app(VolumeEditor::class);
        $effects = [];
        foreach ($people as $id => $rows) {
            $part = \App\Models\CatalogVolumePart::findOrFail((int) $id);
            $effect = $editor->run(CatalogVolume::findOrFail($part->catalog_volume_id), function () use ($part, $rows) {
                DB::table('catalog_volume_part_cataloger')->where('catalog_volume_part_id', $part->id)->delete();
                foreach ($rows as $row) {
                    DB::table('catalog_volume_part_cataloger')->insert(['catalog_volume_part_id' => $part->id, 'cataloger_id' => (int) $row['cataloger_id'],
                        'role' => $row['role'], 'created_at' => now(), 'updated_at' => now()]);
                }
            });
            $effects['p' . $id] = $effect['cataloger'];
        }

        return $effects;
    }

    /** @param  array<int, list<array>>  $people  volume id => its people */
    private function write(array $people): array
    {
        $editor = app(VolumeEditor::class);
        $effects = [];
        foreach ($people as $id => $rows) {
            $volume = CatalogVolume::findOrFail((int) $id);
            $effect = $editor->run($volume, function () use ($volume, $rows) {
                DB::table('catalog_volume_cataloger')->where('catalog_volume_id', $volume->id)->delete();
                foreach ($rows as $row) {
                    DB::table('catalog_volume_cataloger')->insert(['catalog_volume_id' => $volume->id, 'cataloger_id' => (int) $row['cataloger_id'],
                        'role' => $row['role'], 'created_at' => now(), 'updated_at' => now()]);
                }
            });
            $effects[$id] = $effect['cataloger'];
        }

        return $effects;
    }
}
