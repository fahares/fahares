<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The scanned image of one printed page of a source, to read the print itself where the transcribed text is doubtful or missing. Give the source\'s code, the volume and the page. Not every volume has images: list-sources with the code shows which pages do.')]
#[IsReadOnly]
class ShowSourcePageImage extends Tool
{
    /** A scan above this is not sent: an assistant's answer has a size limit */
    public const MOST_BYTES = 3_000_000;

    public function handle(Request $request): Response
    {
        $validated = $request->validate(['code' => 'required|string|max:100', 'volume' => 'required|integer|min:0', 'page' => 'required|integer|min:0']);
        $volume = SourcePages::volume($validated['code'], (int) $validated['volume']);
        if (! $volume) {
            return Response::error("No volume {$validated['volume']} of a source «{$validated['code']}»; see list-sources.");
        }
        $path = SourcePages::imagePath($volume, (int) $validated['page']);
        if (! $path) {
            return Response::error("The site has no image of page {$validated['page']} of this volume; list-sources with the code shows which pages have images.");
        }
        if (filesize($path) > self::MOST_BYTES) {
            return Response::error('This scan is too large to send here; read it on the site: ' . $volume->pageUrl((int) $validated['page']));
        }

        // one answer, not a text beside it: two would be sent as a stream, which not every client reads
        return Response::image((string) file_get_contents($path), 'image/webp');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('The source\'s code (see list-sources).')->required(),
            'volume' => $schema->integer()->description('The volume\'s number.')->required(),
            'page' => $schema->integer()->description('The printed page.')->required(),
        ];
    }
}
