<?php

namespace App\Sources;

use App\Models\AuditLog;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

/**
 * A new source in the registry, with its volumes (step 14.50; the panel's «منبع تازه», and since step 14.494
 * sources:import-bibliography-names). A library's catalogue is a catalog volume too, under the same id as its source
 * volume, which copies are tied to.
 */
class SourceRegistrar
{
    /**
     * The sources whose title is the same once spelling is evened out, or holds it.
     *
     * @return list<int>
     */
    public static function similar(string $title): array
    {
        $plain = fn (string $t) => str_replace(' ', '', SourceMerger::normalize(CitationForms::normalize(SourceMerger::baseTitle($t))));
        $mine = $plain($title);

        return Source::get(['id', 'title'])->filter(function ($s) use ($plain, $mine) {
            $theirs = $plain($s->title);

            return $theirs === $mine || (mb_strlen($mine) >= 6 && (str_contains($theirs, $mine) || str_contains($mine, $theirs) && mb_strlen($theirs) >= 6));
        })->pluck('id')->all();
    }

    /**
     * Makes the source and its volumes, and logs it; in the caller's transaction.
     *
     * @param  array{code: string, kind: string, title: string, volumes: int, rank?: ?int, short_name?: ?string, compiler?: ?string, publisher?: ?string, publication_year?: ?string, edition_label?: ?string, edition_of_id?: ?int, library_id?: ?int, unit?: string, description?: ?string}  $v
     * @param  list<int>  $last  each volume's last page, or none
     * @param  bool  $runsOn  the pages run on from one volume to the next
     * @param  array  $metadata  what the source keeps of how it was made
     */
    public static function create(array $v, array $last = [], bool $runsOn = false, array $metadata = ['made_by' => 'admin', 'images' => false],
        ?int $userId = null, ?string $ip = null): Source
    {
        $source = Source::create([
            'code' => $v['code'], 'kind' => $v['kind'], 'rank' => $v['rank'] ?? Source::KIND_RANKS[$v['kind']], 'title' => $v['title'],
            'short_name' => $v['short_name'] ?? null, 'compiler' => $v['compiler'] ?? null, 'publisher' => $v['publisher'] ?? null,
            'publication_year' => $v['publication_year'] ?? null, 'edition_label' => $v['edition_label'] ?? null,
            'edition_of_id' => $v['edition_of_id'] ?? null, 'library_id' => $v['library_id'] ?? null, 'unit' => $v['unit'] ?? 'صفحه',
            'description' => $v['description'] ?? null, 'volumes_count' => (int) $v['volumes'], 'metadata' => $metadata,
        ]);
        $first = 1;
        for ($n = 1; $n <= (int) $v['volumes']; $n++) {
            $pages = isset($last[$n - 1]) ? ['page_first' => $first, 'page_last' => $last[$n - 1]] : [];
            $row = ['volume_number' => $n, 'title' => $v['title'] . ((int) $v['volumes'] > 1 ? ' - جلد ' . $n : ''), 'created_at' => now(), 'updated_at' => now()] + $pages;
            $id = $v['kind'] === Source::KIND_LIBRARY_CATALOGUE
                ? DB::table('catalog_volumes')->insertGetId($row + ['library_id' => $v['library_id'] ?? null, 'pages_count' => isset($pages['page_last']) ? $pages['page_last'] - $first + 1 : null])
                : null;
            DB::table('source_volumes')->insert(($id ? ['id' => $id] : []) + $row + ['source_id' => $source->id]);
            $first = $runsOn && isset($last[$n - 1]) ? $last[$n - 1] + 1 : 1;
        }
        AuditLog::create(['user_id' => $userId, 'auditable_type' => Source::class, 'auditable_id' => $source->id, 'action' => 'create',
            'old_values' => null, 'new_values' => $source->only(['code', 'kind', 'rank', 'title', 'volumes_count']) + ['last_pages' => $last], 'ip_address' => $ip]);

        return $source;
    }
}
