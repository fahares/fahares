<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Step 14.689 (backlog item 193): «هر اطلاعاتی که در سایت نمایش داده می‌شود باید پذیرای پیشنهاد اصلاح باشد». On a record's
 * page and in the components it is built of, an <x-ui.section> or <x-ui.meta> either has a `field`, or holds a
 * suggestion control in its body (the ✎ of a field or of a relation, a button that opens the suggestion form), or is
 * named below with the reason it has none. The survey behind the list is docs/plans/suggest-everything.md.
 */
class SuggestableDataTest extends TestCase
{
    /** The record pages, and the components that show a record's data on them */
    private const TEMPLATES = [
        'works/show.blade.php', 'manuscripts/show.blade.php', 'people/show.blade.php', 'libraries/show.blade.php',
        'sources/show.blade.php', 'subjects/show.blade.php', 'catalogers/show.blade.php',
        'components/work-people.blade.php', 'components/manuscript-people.blade.php', 'components/manuscript-collection.blade.php',
        'components/record-relations.blade.php', 'components/record-history.blade.php',
        'components/source/lives.blade.php', 'components/source/mentions.blade.php', 'components/source/reader-links.blade.php',
        'components/suggest/notes.blade.php', 'components/suggest/readings.blade.php',
    ];

    /** What in an element's body lets a reader suggest a correction of what it shows */
    private const CONTROL = '/<x-suggest\.(?:field|relation|cataloger|centered)\b|<x-ui\.(?:meta|section|quote)\b[^>]*?\s:?field=|\$dispatch\(\'suggest-field\'|<x-source\.page-card\b/';

    /**
     * The sections and rows with no suggestion control, each with its reason: «template: title or label as written» =>
     * why. A new one that shows data takes a field (SuggestionRegistry); only what is computed, another record's, a
     * source's printed text or the readers' own contributions belongs here.
     */
    private const WITHOUT = [
        // computed from other data: the fix belongs in the base data
        "works/show.blade.php: __('تاریخ تألیف اصل')" => 'the date of the work it is a part of, corrected on that work\'s page',
        "components/manuscript-collection.blade.php: __('تاریخ کتابت مشترک')" => 'read from the entries of all the treatises; corrected in each treatise\'s date',
        "components/manuscript-collection.blade.php: __('محل کتابت مشترک')" => 'read from the entries of all the treatises; corrected in each treatise\'s place',
        "people/show.blade.php: __('حضور در شهرها')" => 'computed from the places and years of the person\'s copies and works',
        // lists of other records, each corrected on its own page
        "works/show.blade.php: __('نسخه‌ها')" => 'the work\'s copies: other records',
        "people/show.blade.php: __('آثار')" => 'the person\'s works: other records',
        "people/show.blade.php: __('نسخه‌های کتابت‌شده')" => 'the copies the person wrote: other records',
        "people/show.blade.php: __(\\App\\Models\\WorkPerson::PERSON_TABS[\$role] ?? \$role)" => 'works the person has a role in: rows of those works, removed on the work\'s page',
        "people/show.blade.php: __('نقش‌های دیگر در نسخه‌ها')" => 'copies the person has a role in: rows of those copies, removed on the copy\'s page',
        "libraries/show.blade.php: __('فهرست‌های چاپی')" => 'the library\'s catalogues: source records, corrected on the source\'s page',
        "libraries/show.blade.php: __('نسخه‌ها')" => 'the library\'s copies: other records',
        "sources/show.blade.php: \$source->isUnpublished() ? __('فهرست چاپی همین کتابخانه') : __('چاپ‌های دیگر')" => 'other printings: source records with pages of their own',
        "sources/show.blade.php: __(':type پیوسته به این منبع', ['type' => \$labels[\$linked['type']]])" => 'the records with an entry in the source: each address is a field on the record\'s page',
        "subjects/show.blade.php: __('زیرشاخه‌ها')" => 'the subject\'s children: other subjects',
        "subjects/show.blade.php: __('آثار')" => 'the subject\'s works: other records',
        "catalogers/show.blade.php: __('بخش‌ها')" => 'the parts of volumes the cataloger wrote: rows of those sources, corrected on the source\'s page',
        "catalogers/show.blade.php: __('کتاب‌شناسی‌ها و مآخذ')" => 'the bibliographies the cataloger wrote: source records with pages of their own',
        // a source's printed text, which has its own correction flow (the page texts, backlog item 124)
        "works/show.blade.php: __('متن مأخذ')" => 'the printed text of the sources',
        "manuscripts/show.blade.php: __('متن مأخذ')" => 'the printed text of the sources',
        "sources/show.blade.php: __('فهرست مطالب')" => 'the source\'s printed table of contents',
        "components/source/lives.blade.php: __('زندگی‌نامه در منابع')" => 'entries of the sources tied to the person: a wrong tie is reported from the entry\'s machine badge',
        "components/source/mentions.blade.php: \$title" => 'mentions found in the sources\' text',
        "components/source/reader-links.blade.php: __('یادکرد در منابع، به پیوند خوانندگان')" => 'links readers made in the sources\' text, managed where they were made',
        // the readers' and reviewers' own contributions
        "components/suggest/readings.blade.php: __('اقوال، اصلاحات و تعلیقات')" => 'the approved suggestions themselves',
        "components/record-history.blade.php: __('تاریخچۀ اصلاحات')" => 'the log of corrections',
        // still to get a field: listed as left in backlog item 193 (docs/plans/suggest-everything.md)
    ];

    public function test_a_section_or_row_of_a_record_page_takes_suggestions_or_says_why_not(): void
    {
        $bare = [];
        foreach (self::TEMPLATES as $path) {
            $source = file_get_contents(resource_path('views/' . $path));
            foreach (['section', 'meta'] as $tag) {
                foreach (self::elements($source, $tag) as [$attributes, $body, $line]) {
                    if (preg_match('/\s:?field=/', $attributes) || preg_match(self::CONTROL, $body)) {
                        continue;
                    }
                    $bare[] = $path . ': ' . self::nameOf($attributes, $tag === 'section' ? 'title' : 'label') . ' (line ' . $line . ')';
                }
            }
        }

        $unexplained = array_values(array_filter($bare, fn ($item) => ! isset(self::WITHOUT[preg_replace('/ \(line \d+\)$/', '', $item)])));
        $this->assertSame([], $unexplained, 'Give the section or row a `field` (SuggestionRegistry), or name it in WITHOUT with the reason '
            . 'it takes no suggestion (docs/plans/suggest-everything.md)');

        // an exception that no longer matches anything is taken out, so the list stays what the pages are
        $found = array_map(fn ($item) => preg_replace('/ \(line \d+\)$/', '', $item), $bare);
        $this->assertSame([], array_values(array_diff(array_keys(self::WITHOUT), $found)), 'These exceptions match no section or row any more');
    }

    /** Every record page is covered: a new one is added to TEMPLATES */
    public function test_the_record_pages_are_all_in_the_list(): void
    {
        foreach (self::TEMPLATES as $path) {
            $this->assertFileExists(resource_path('views/' . $path));
        }
        // a page with the suggestion desk is a record page
        $withDesk = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            $path = str_replace(resource_path('views') . '/', '', (string) $file);
            if (str_ends_with($path, '.blade.php') && ! str_starts_with($path, 'components/') && ! str_starts_with($path, 'admin/')
                && str_contains(file_get_contents((string) $file), '<x-suggest.desk')) {
                $withDesk[] = $path;
            }
        }
        $this->assertSame([], array_values(array_diff($withDesk, self::TEMPLATES)));
    }

    /**
     * The <x-ui.{tag}> elements of a template: [the opening tag's attributes, the body up to its closing tag, the line].
     * A tag may run over several lines and hold «>» in a quoted or {{ }} value.
     *
     * @return list<array{string, string, int}>
     */
    private static function elements(string $source, string $tag): array
    {
        $found = [];
        $open = '<x-ui.' . $tag;
        $offset = 0;
        while (($start = strpos($source, $open, $offset)) !== false) {
            $after = $source[$start + strlen($open)] ?? '';
            $offset = $start + strlen($open);
            // <x-ui.meta-list> is not <x-ui.meta>
            if (! preg_match('/[\s>\/]/', $after)) {
                continue;
            }
            $end = self::tagEnd($source, $offset);
            $attributes = substr($source, $offset, $end - $offset);
            $selfClosing = str_ends_with(rtrim($attributes), '/');
            $close = $selfClosing ? false : strpos($source, '</x-ui.' . $tag . '>', $end);
            $body = $close === false ? '' : substr($source, $end + 1, $close - $end - 1);
            $found[] = [$attributes, $body, substr_count($source, "\n", 0, $start) + 1];
        }

        return $found;
    }

    /** The place of the «>» that ends the opening tag starting before $from */
    private static function tagEnd(string $source, int $from): int
    {
        $quote = null;
        $braces = 0;
        for ($i = $from, $n = strlen($source); $i < $n; $i++) {
            $c = $source[$i];
            if ($quote !== null) {
                $quote = $c === $quote ? null : $quote;
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '{') {
                $braces++;
            } elseif ($c === '}') {
                $braces = max(0, $braces - 1);
            } elseif ($c === '>' && $braces === 0) {
                return $i;
            }
        }

        return $n;
    }

    /** The title or label of an element as its template writes it, for the list of exceptions */
    private static function nameOf(string $attributes, string $attribute): string
    {
        if (! preg_match('/\s:?' . $attribute . '="((?:[^"\\\\]|\\\\.)*)"/s', $attributes, $m)) {
            return '(no ' . $attribute . ')';
        }

        return trim(preg_replace('/^\{\{\s*(.*?)\s*\}\}$/s', '$1', trim($m[1])));
    }
}
