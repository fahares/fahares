<?php

namespace App\Mcp\Tools;

use App\Models\FieldSuggestion;
use App\Suggestions\ReviewDesk;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('One suggestion with what a reviewer needs to judge it: its text, grounds and revision, the record it is about (a work with its copies and their catalogue text, a copy, a person), the other record of a relation with the fields a merge would decide, and the conversation with the submitter.')]
#[IsReadOnly]
class ShowSuggestion extends Tool
{
    public function handle(Request $request, ReviewDesk $desk): Response
    {
        $validated = $request->validate(['id' => 'required|integer']);
        $suggestion = FieldSuggestion::find($validated['id']);

        return $suggestion ? ReviewJson::of($desk->show($suggestion)) : Response::error("Suggestion #{$validated['id']} was not found.");
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The suggestion\'s number.')->required()];
    }
}
