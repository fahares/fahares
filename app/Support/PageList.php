<?php

namespace App\Support;

use App\Http\Controllers\SearchController;
use App\Http\Controllers\SourceController;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Source;
use App\Models\SourceEntry;

/**
 * A list of a page that is not a search with a filter (backlog item 202, the second kind): a source's linked list,
 * narrowed by volume, library and title (?list=source&source=&type=&volume=&library=&q=), and the copies a cataloger
 * catalogued (?list=cataloger&cataloger=). Its export reads the very query the page reads, in the page's order.
 */
class PageList
{
    /**
     * The list the parameters name: [type, name, ids(limit)], or null for a list that does not exist. The type is
     * SearchExport's: «entries:manuscripts» and «entries:works» for a source's entries, «manuscripts» for a cataloger.
     *
     * @return array{type: string, name: string, ids: \Closure(int): array<int>}|null
     */
    public static function resolve(array $params): ?array
    {
        $int = fn ($key) => ctype_digit((string) ($params[$key] ?? '')) && (int) $params[$key] > 0 ? (int) $params[$key] : null;

        switch ($params['list'] ?? null) {
            case 'source':
                $source = Source::where('code', (string) ($params['source'] ?? ''))->first();
                if (! $source) {
                    return null;
                }
                $type = ($params['type'] ?? null) === 'works' ? 'works' : 'manuscripts';
                $volume = $int('volume');
                $library = $type === 'manuscripts' ? $int('library') : null;
                $q = trim(mb_substr((string) ($params['q'] ?? ''), 0, 100));
                $query = SourceController::linkedQuery($source, $type, $volume, $library, $q);
                $name = implode('-', array_filter([$source->short_name ?: $source->title,
                    $volume ? 'جلد-' . $volume : null,
                    $library ? Library::find($library)?->raw_display_name : null, $q]));

                return ['type' => "entries:{$type}", 'name' => $name,
                    'ids' => fn (int $limit) => SourceController::linkedOrder(clone $query)->limit($limit)->pluck('id')->map(fn ($id) => (int) $id)->all()];

            case 'cataloger':
                $cataloger = ($id = $int('cataloger')) ? Cataloger::find($id) : null;
                if (! $cataloger) {
                    return null;
                }

                return ['type' => 'manuscripts', 'name' => $cataloger->name,
                    'ids' => fn (int $limit) => $cataloger->catalogedCitations()->orderBy('fe.volume_number')->orderBy('fe.page_start')->orderBy('c.legacy_id')
                        ->limit($limit)->pluck('c.legacy_id')->map(fn ($id) => (int) $id)->unique()->values()->all()];
        }

        return null;
    }

    /** The records of the ids, in their order, read 500 at a time so a large file does not hold them all */
    public static function records(string $type, array $ids): \Generator
    {
        $entries = str_starts_with($type, 'entries:');
        $recordType = $entries ? substr($type, 8) : $type;
        $model = $entries ? SourceEntry::class : SearchController::MODELS[$recordType];
        foreach (array_chunk($ids, 500) as $chunk) {
            $records = $model::query()->whereKey($chunk)->get()->keyBy('id');
            if ($entries) {
                $records->load(['source', 'citable']);
                $records->pluck('citable')->filter()->pipe(fn ($c) => new \Illuminate\Database\Eloquent\Collection($c->all()))->load(SearchController::WITH[$recordType]);
            } else {
                $records->load(SearchController::WITH[$recordType]);
            }
            foreach ($chunk as $id) {
                if ($record = $records->get($id)) {
                    yield $record;
                }
            }
        }
    }
}
