<?php

namespace App\Mcp\Tools;

use App\Models\Source;
use App\Models\SourceVolume;
use App\Support\PageImages;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The sources the site holds (library catalogues, union catalogues such as Fankha, bibliographies such as al-Dharia, biographical dictionaries). Without `code`: every source matching `query` (part of its title, short name or code), with its code. With `code`: that source and each of its volumes, with the range of pages whose text the site has and the range that has scanned images. Use the code and volume number with read-source-pages, show-source-page-image and search-source-text.')]
#[IsReadOnly]
class ListSources extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate(['query' => 'nullable|string|max:200', 'code' => 'nullable|string|max:100']);

        if ($code = $validated['code'] ?? null) {
            $source = Source::byCode($code);
            if (! $source) {
                return Response::error("No source with the code «{$code}».");
            }
            $texts = DB::table('source_pages')->whereIn('source_volume_id', $source->volumes()->pluck('id'))
                ->groupBy('source_volume_id')->selectRaw('source_volume_id, min(page) as first, max(page) as last, count(*) as pages')->get()->keyBy('source_volume_id');

            return ReviewJson::of(self::line($source) + [
                'compiler' => $source->compiler, 'publisher' => $source->publisher, 'language' => $source->language,
                'volumes' => $source->volumes()->orderBy('volume_number')->get()->map(fn (SourceVolume $volume) => [
                    'volume' => $volume->volume_number,
                    'title' => $volume->title,
                    'text_pages' => isset($texts[$volume->id]) ? ['first' => $texts[$volume->id]->first, 'last' => $texts[$volume->id]->last, 'count' => $texts[$volume->id]->pages] : null,
                    'image_pages' => PageImages::runs($volume) ?: null,
                ])->all(),
            ]);
        }

        $like = '%' . addcslashes((string) ($validated['query'] ?? ''), '%_\\') . '%';

        return ReviewJson::of(Source::where(fn ($q) => $q->where('title', 'like', $like)->orWhere('short_name', 'like', $like)->orWhere('code', 'like', $like))
            ->orderBy('title')->limit(400)->get()->map(fn (Source $source) => self::line($source))->all());
    }

    /** @return array<string, mixed> */
    private static function line(Source $source): array
    {
        return ['code' => $source->code, 'title' => $source->title, 'short_name' => $source->short_name, 'kind' => $source->kind, 'volumes_count' => $source->volumes_count];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('A part of the source\'s title, short name or code; leave out to list them all.'),
            'code' => $schema->string()->description('A source\'s code, to see its volumes and which pages have text and images.'),
        ];
    }
}
