<?php

namespace App\Mcp\Tools;

use App\Suggestions\ReviewDesk;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Rehearses one review action without writing: the panel\'s own action runs in a transaction that is rolled back. Returns the suggestion before and after, the suggestions it would make, the rows it would add to the audit log (old and new values), any refusal, and, when it went through, a code for commit-review-action. Nothing is sent to anyone.')]
#[IsReadOnly]
class RehearseReviewAction extends Tool
{
    public const CACHE = 'review-desk:code:';

    public function handle(Request $request, ReviewDesk $desk): Response
    {
        $validated = $request->validate([
            'action' => 'required|string|in:' . implode(',', array_keys(ReviewDesk::ACTIONS)),
            'suggestion_id' => 'nullable|integer',
            'input' => 'nullable|array',
        ]);
        $input = (array) ($validated['input'] ?? []);
        $id = isset($validated['suggestion_id']) ? (int) $validated['suggestion_id'] : null;

        try {
            $result = $desk->run($request->user(), $validated['action'], $id, $input, false);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        if ($result['ok']) {
            $code = Str::lower(Str::random(10));
            Cache::put(self::CACHE . $code, ['user' => $request->user()->id, 'action' => $validated['action'], 'id' => $id, 'input' => $input],
                now()->addMinutes((int) config('mcp.review_code_minutes', 15)));
            $result['commit_code'] = $code;
            $result['next'] = 'Show this to the reviewer; after their yes, call commit-review-action with commit_code.';
        }

        return ReviewJson::of($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(array_keys(ReviewDesk::ACTIONS))->description('The action; see the server\'s instructions for each one\'s input.')->required(),
            'suggestion_id' => $schema->integer()->description('The suggestion, for every action but raise, create-work, direct-edit and merge-people.'),
            'input' => $schema->object()->description('The fields the panel\'s form would post for this action, e.g. {"applied_value": "…", "revision": 0, "public_note": "…"}.'),
        ];
    }
}
