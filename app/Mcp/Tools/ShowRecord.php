<?php

namespace App\Mcp\Tools;

use App\Suggestions\ReviewDesk;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('One record of the catalogue as a reviewer reads it: a work (titles, author, people, relations, its copies with their catalogue text), a manuscript copy, or a person (other names, life dates, works).')]
#[IsReadOnly]
class ShowRecord extends Tool
{
    public const TYPES = ['work' => \App\Models\Work::class, 'manuscript' => \App\Models\Manuscript::class, 'person' => \App\Models\Person::class];

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'type' => 'required|in:' . implode(',', array_keys(self::TYPES)),
            'id' => 'required|integer',
            'copies' => 'nullable|integer|min:0|max:100',
        ]);
        $record = self::TYPES[$validated['type']]::find($validated['id']);

        return $record ? ReviewJson::of(ReviewDesk::record($record, (int) ($validated['copies'] ?? 12)))
            : Response::error("No {$validated['type']} #{$validated['id']}.");
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(array_keys(self::TYPES))->description('The kind of record.')->required(),
            'id' => $schema->integer()->description('The record\'s id on the site.')->required(),
            'copies' => $schema->integer()->description('For a work: how many of its copies to include (default 12, at most 100).'),
        ];
    }
}
