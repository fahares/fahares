<?php

namespace App\Mcp\Tools;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Finds works by a part of the title, people by a part of the name, or manuscript copies by library name and shelfmark, to check whether a record already exists or which one a suggestion means. Plain substring match on the stored Persian spelling; at most 30 rows.')]
#[IsReadOnly]
class FindRecords extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'type' => 'required|in:work,person,manuscript',
            'query' => 'required|string|min:2|max:200',
            'shelfmark' => 'nullable|string|max:100',
        ]);
        $like = '%' . addcslashes($validated['query'], '%_\\') . '%';

        $rows = match ($validated['type']) {
            'work' => Work::where('primary_title', 'like', $like)->orderBy('id')->limit(30)->get()
                ->map(fn (Work $work) => ['id' => $work->id, 'title' => $work->primary_title, 'author' => $work->author_label, 'copies' => $work->manuscripts()->count()]),
            'person' => Person::where('name', 'like', $like)->orderBy('id')->limit(30)->get()
                ->map(fn (Person $person) => ['id' => $person->id, 'name' => $person->name, 'life_dates' => $person->life_dates_raw, 'other_names' => $person->aliases]),
            'manuscript' => Manuscript::where('library', 'like', $like)
                ->when($validated['shelfmark'] ?? null, fn ($q, $shelfmark) => $q->where('shelfmark', 'like', addcslashes($shelfmark, '%_\\') . '%'))
                ->orderBy('id')->limit(30)->get()
                ->map(fn (Manuscript $copy) => ['id' => $copy->id, 'library' => $copy->library, 'shelfmark' => $copy->shelfmark, 'work_id' => $copy->work_id, 'work' => $copy->work?->primary_title]),
        };

        return ReviewJson::of($rows->values()->all());
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['work', 'person', 'manuscript'])->description('What to look for.')->required(),
            'query' => $schema->string()->description('A part of the work\'s title, the person\'s name, or the library\'s name.')->required(),
            'shelfmark' => $schema->string()->description('For a manuscript: the start of its shelfmark.'),
        ];
    }
}
