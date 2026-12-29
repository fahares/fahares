<?php

namespace App\Mcp\Tools;

use App\Suggestions\ReviewDesk;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Lists the suggestions waiting for a reviewer\'s decision, oldest first: id, kind, field, record, submitter, and the start of the suggested value.')]
#[IsReadOnly]
class ListOpenSuggestions extends Tool
{
    public function handle(Request $request, ReviewDesk $desk): Response
    {
        $validated = $request->validate(['limit' => 'nullable|integer|min:1|max:300']);

        return ReviewJson::of($desk->open((int) ($validated['limit'] ?? 100)));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->description('How many to list (default 100, at most 300).')];
    }
}
