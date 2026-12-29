<?php

namespace App\Mcp\Tools;

use App\Suggestions\ReviewDesk;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Writes the action a rehearsal went through, by its commit_code: changes production data and may email the submitter. Call it only after the reviewer has seen that rehearsal\'s result and said yes. A code works once, for a short time, and only for the reviewer who rehearsed.')]
#[IsDestructive]
class CommitReviewAction extends Tool
{
    public function handle(Request $request, ReviewDesk $desk): Response
    {
        $validated = $request->validate(['commit_code' => 'required|string|max:40']);
        // taken out as it is read: a code is spent whether or not the write goes through
        $rehearsed = Cache::pull(RehearseReviewAction::CACHE . $validated['commit_code']);
        if (! is_array($rehearsed) || (int) $rehearsed['user'] !== (int) $request->user()->id) {
            return Response::error('This code is unknown, spent or expired. Rehearse the action again.');
        }

        try {
            $result = $desk->run($request->user(), $rehearsed['action'], $rehearsed['id'], $rehearsed['input'], true);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        return ReviewJson::of($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['commit_code' => $schema->string()->description('The commit_code a rehearsal returned.')->required()];
    }
}
