<?php

namespace App\Mcp\Tools;

use App\Models\Source;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Finds the pages of one source whose text holds a phrase, to locate an entry (a title, a shelfmark, a name) before reading it with read-source-pages. Exact substring on the text as transcribed: try the spelling of the print (Arabic «ي»/«ك» or Persian «ی»/«ک», with or without the article). One source at a time, optionally one volume; at most 30 pages, each with the line around the first match.')]
#[IsReadOnly]
class SearchSourceText extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'code' => 'required|string|max:100',
            'query' => 'required|string|min:3|max:200',
            'volume' => 'nullable|integer|min:0',
        ]);
        $source = Source::byCode($validated['code']);
        if (! $source) {
            return Response::error("No source with the code «{$validated['code']}»; see list-sources.");
        }
        $query = $validated['query'];
        $rows = DB::table('source_pages')->join('source_volumes', 'source_volumes.id', '=', 'source_pages.source_volume_id')
            ->where('source_volumes.source_id', $source->id)
            ->when(isset($validated['volume']), fn ($q) => $q->where('source_volumes.volume_number', (int) $validated['volume']))
            ->where('source_pages.text', 'like', '%' . addcslashes($query, '%_\\') . '%')
            ->orderBy('source_volumes.volume_number')->orderBy('source_pages.page')->limit(30)
            ->get(['source_volumes.volume_number as volume', 'source_pages.page', 'source_pages.text']);

        return ReviewJson::of(['source' => $source->code, 'query' => $query, 'found' => $rows->map(function ($row) use ($query) {
            $at = (int) mb_strpos($row->text, $query);

            return ['volume' => $row->volume, 'page' => $row->page,
                'around' => trim(preg_replace('/\s+/u', ' ', mb_substr($row->text, max(0, $at - 120), mb_strlen($query) + 240)))];
        })->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('The source\'s code (see list-sources).')->required(),
            'query' => $schema->string()->description('The phrase to find, as the print spells it; at least 3 letters.')->required(),
            'volume' => $schema->integer()->description('Only this volume.'),
        ];
    }
}
