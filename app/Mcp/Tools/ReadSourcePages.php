<?php

namespace App\Mcp\Tools;

use App\Models\SourcePage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The text of printed pages of any source the site holds, page by page: give the source\'s code, the volume and the first page; up to 12 pages in a row. The text is the site\'s transcription (often OCR): for a doubtful reading compare the scan with show-source-page-image. Each page says whether it has an image.')]
#[IsReadOnly]
class ReadSourcePages extends Tool
{
    public const MOST = 12;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'code' => 'required|string|max:100',
            'volume' => 'required|integer|min:0',
            'page' => 'required|integer|min:0',
            'count' => 'nullable|integer|min:1|max:' . self::MOST,
        ]);
        $volume = SourcePages::volume($validated['code'], (int) $validated['volume']);
        if (! $volume) {
            return Response::error("No volume {$validated['volume']} of a source «{$validated['code']}»; see list-sources.");
        }
        $first = (int) $validated['page'];
        $last = $first + (int) ($validated['count'] ?? 1) - 1;
        $texts = SourcePage::where('source_volume_id', $volume->id)->whereBetween('page', [$first, $last])->pluck('text', 'page');

        $pages = [];
        for ($page = $first; $page <= $last; $page++) {
            $pages[] = ['page' => $page, 'text' => $texts[$page] ?? null, 'has_image' => SourcePages::imagePath($volume, $page) !== null];
        }

        return ReviewJson::of(['source' => $volume->source->code, 'title' => $volume->source->title, 'volume' => $volume->volume_number,
            'volume_title' => $volume->title, 'pages' => $pages,
            'note' => $texts->isEmpty() ? 'The site has no text for these pages; list-sources with this code shows which pages have text and images.' : null]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('The source\'s code, e.g. fankha (see list-sources).')->required(),
            'volume' => $schema->integer()->description('The volume\'s number.')->required(),
            'page' => $schema->integer()->description('The first printed page to read.')->required(),
            'count' => $schema->integer()->description('How many pages in a row (default 1, at most ' . self::MOST . ').'),
        ];
    }
}
