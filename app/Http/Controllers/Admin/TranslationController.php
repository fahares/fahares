<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Language;
use App\Models\Library;
use App\Models\Script;
use App\Models\Source;
use App\Models\Subject;
use App\Support\Translations;
use App\Support\Vocab;
use Illuminate\Http\Request;

/**
 * The names of the vocabulary in the site's other languages (step 14.632, backlog item 138): one page for each kind
 * of record, a box for each language, and «ناقص» for what has neither a translation written here nor a draft in the
 * vocabulary file (lang/<language>/vocab.php). The sources' titles and short names are here too (step 14.740), with
 * their drafts from lang/<language>/sources.php.
 */
class TranslationController extends Controller
{
    /** key => [class, label, the column the list is ordered by, the column the box searches (`name` when not given)] */
    public const KINDS = [
        'subjects' => [Subject::class, 'موضوع‌ها', 'works_count'],
        'languages' => [Language::class, 'زبان‌ها', 'works_count'],
        'scripts' => [Script::class, 'خط‌ها', 'manuscripts_count'],
        'libraries' => [Library::class, 'کتابخانه‌ها', 'manuscripts_count'],
        'sources' => [Source::class, 'منابع', 'rank', 'title'],
    ];

    public function index(Request $request)
    {
        $kind = array_key_exists($request->query('kind'), self::KINDS) ? $request->query('kind') : 'subjects';
        [$class, , $order] = self::KINDS[$kind];
        $searched = self::KINDS[$kind][3] ?? 'name';
        $locales = self::locales();
        $locale = in_array($request->query('locale'), $locales, true) ? $request->query('locale') : ($locales[0] ?? null);
        abort_unless($locale, 404);
        $missing = $request->boolean('missing');
        $search = trim((string) $request->query('q'));

        $records = $class::query()
            ->when($search !== '', fn ($q) => \App\Support\TextSearch::where($q, $searched, $search))
            ->orderByDesc($order)->orderBy('id')->get();
        $written = Translations::of($class, $locale);
        $rows = $records->map(fn ($record) => [
            'record' => $record,
            'fields' => collect($class::TRANSLATABLE)->filter(fn ($field) => filled($record->{$field}))->mapWithKeys(fn ($field) => [$field => [
                'value' => $record->{$field},
                'written' => $written[$record->id][$field] ?? null,
                'draft' => method_exists($record, 'draftOf') ? $record->draftOf($field, $locale)
                    : (Vocab::has($record->{$field}, $locale) ? Vocab::term($record->{$field}, $locale) : null),
            ]])->all(),
        ]);
        $lacks = fn (array $row) => collect($row['fields'])->contains(fn ($f) => $f['written'] === null && $f['draft'] === null);
        $missingCount = $rows->filter($lacks)->count();
        if ($missing) {
            $rows = $rows->filter($lacks)->values();
        }

        return view('admin.translations.index', [
            'kinds' => self::KINDS, 'kind' => $kind, 'locales' => $locales, 'locale' => $locale, 'rows' => $rows,
            'missing' => $missing, 'missingCount' => $missingCount, 'total' => $records->count(), 'search' => $search,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', 'in:' . implode(',', array_keys(self::KINDS))],
            'locale' => ['required', 'in:' . implode(',', self::locales())],
            'values' => 'array',
            'values.*' => 'array',
            'values.*.*' => 'nullable|string|max:1000',
        ]);
        [$class] = self::KINDS[$data['kind']];
        $written = Translations::of($class, $data['locale']);
        $changed = 0;
        foreach ($data['values'] ?? [] as $id => $fields) {
            $record = null;
            foreach ($fields as $field => $value) {
                $value = trim((string) $value);
                if (! in_array($field, $class::TRANSLATABLE, true) || $value === (string) ($written[$id][$field] ?? '')) {
                    continue;
                }
                $record ??= $class::find($id);
                if ($record) {
                    $record->setTranslation($field, $data['locale'], $value, $request->user()->id);
                    $changed++;
                }
            }
        }

        return back()->with('success', $changed ? \App\Support\Fa::num($changed) . ' ترجمه ذخیره شد.' : 'تغییری نبود.');
    }

    /** @return array<int, string> the site's languages but the default one, whatever their status */
    private static function locales(): array
    {
        return array_values(array_diff(array_keys(config('locales.supported')), [config('locales.default')]));
    }
}
