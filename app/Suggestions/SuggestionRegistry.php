<?php

namespace App\Suggestions;

use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\SourceEntry;
use App\Models\Person;
use App\Models\Source;
use App\Models\Subject;
use App\Models\Work;
use App\Support\HijriYear;
use Illuminate\Database\Eloquent\Model;

/**
 * The single list of fields the public may suggest corrections for. It is the
 * submission whitelist, it drives the per-field buttons on the record pages and
 * it tells the reviewer desk how an approved value is applied.
 *
 * Input types:
 *   text, textarea, boolean   plain column write
 *   integer      optional min/max
 *   hijri_date   raw text column plus its numeric year column (year_column)
 *   person       name column plus a link to `people` (id_column), see SuggestionApplier
 *   quote        incipit/explicit: the copy's rows of text_excerpts, whose texts the column joins (step 14.544)
 *   list         one item per line; stored in a metadata list (meta_key) or in the field's own
 *                JSON column, as strings or as objects keyed by item_key
 *   catalog_page where the record stands in a source, as «ج 2، ص 7» (and «، ردیف 3» with with_row):
 *                the record's own Fankha columns (columns), or its entry in another source (entry_id,
 *                in a field named source_entry_{id}, see sourceEntryField); «نیست» (absent)
 *                rejects that entry; or one page a work's bibliography cites (bibliography_page_{catalog}_{volume}_{page},
 *                see bibliographyPageField), rewritten in the bibliography text. See SuggestionApplier.
 *
 * Optional keys: vocab (the value is names from one of the site's lists, see Vocabularies), required (no empty value), mirror (columns that take the same value, e.g. clean_title),
 * bit_column/bit_label (a flag meaning "the catalog says there is none").
 */
class SuggestionRegistry
{
    public const TYPES = [
        'manuscript' => Manuscript::class,
        'work' => Work::class,
        'person' => Person::class,
        'library' => Library::class,
        // a printed source's own page (/sources/{code}): its title, compiler, publisher… (step 14.52)
        'source' => Source::class,
        // a subject's page and a cataloger's page (step 14.689, backlog item 193)
        'subject' => Subject::class,
        'cataloger' => Cataloger::class,
    ];

    // note: a research note added to the record, see NoteTypes; feedback: about the site, no record
    public const KINDS = ['field', 'general', 'relation', 'note', 'feedback'];

    /** How the reviewer's forms name each kind. */
    public const KIND_LABELS = [
        'field' => 'اصلاح یک فیلد',
        'note' => 'یادداشت یا منبع پژوهشی',
        'general' => 'پیشنهاد کلی',
        'relation' => 'رابطه یا اصلاح ساختاری (انتقال، ادغام، تکراری…)',
        'feedback' => 'بازخورد سایت (بی‌رکورد)',
    ];

    /** Categories of site feedback, kept in field_name. */
    // @i18n
    public const FEEDBACK_CATEGORIES = [
        'bug' => 'اشکال فنی (چیزی کار نمی‌کند)',
        'data' => 'خطا در داده‌های این صفحه',
        'idea' => 'پیشنهاد برای سایت',
        'stats' => 'درخواست آمار یا نمودار تازه',
        'other' => 'موارد دیگر',
        // From the «تماس با ما» page's form only (ContactController); the feedback dialog does not offer it
        'contact' => 'پیام از صفحۀ تماس با ما',
    ];

    /**
     * Relational suggestions per record type: the submitter points at another record (target).
     * Stored with kind "relation", the key in field_name and {"target_id": …} in payload.
     *
     * apply: how approval works. move/merge (RecordMerger), merge_people (the people merge tool),
     * contributor_set (the record's primary scribe or author becomes the target person),
     * contributor_add (the target person is added as a further scribe or author),
     * alias (no target: the submitted text is added to the person's other names),
     * person_role (a person connected with the copy or work in a role; the target is optional, a name will do;
 * with remove, the reviewer deletes one of the record's rows instead),
     * record_relation (a commentary on, copied from… another record; see RecordRelations),
     * relocate (the copy is now in another library or has a new shelfmark; see ManuscriptLocation),
     * merge_library (a duplicate library, or one absorbed into another, is folded into it; see LibraryMerger),
     * rename_library (no target: the submitted text is the library's new name; see LibraryMerger),
     * remove (no target: the record should not exist and is deleted; see RecordRemover),
     * split (no target: two works or people were catalogued as one; the reviewer creates the second; see RecordSplitter).
     * needs_text: the submitted text is the value itself (another name, a new name) and may not be empty.
     * person_period (a period of the person's life: its kind, and in the text where, when and the source; see PersonPeriod).
     * Relations with options (person_role, record_relation, person_period) carry the chosen option in payload.role.
     *
     * The label and the action are kept in Persian (the label stands in for an empty text and is stored; the action is the
     * reviewer's name for it) and translated where a public page prints them (displayRelation, my/suggestions).
     *
     * @i18n label, action
     */
    public const RELATIONS = [
        'manuscript' => [
            'move_to_work' => ['label' => 'این نسخه از اثر دیگری است', 'target' => 'work', 'action' => 'انتقال نسخه به اثر دیگر', 'apply' => 'move'],
            'duplicate' => ['label' => 'این نسخه تکراری است (همان نسخۀ دیگری است)', 'target' => 'manuscript', 'action' => 'ادغام نسخۀ تکراری', 'apply' => 'merge'],
            'scribe_is' => ['label' => 'کاتب این نسخه همان شخصی است که در فهارس ثبت شده', 'target' => 'person', 'action' => 'پیوند کاتب به این شخص', 'apply' => 'contributor_set'],
            'scribe_also' => ['label' => 'کاتب دیگری هم در کتابت این نسخه سهم داشته است', 'target' => 'person', 'action' => 'افزودن کاتب', 'apply' => 'contributor_add'],
            'person_role' => ['label' => 'شخص دیگری با این نسخه مرتبط است (مالک، واقف، مصحح، محشی…)', 'target' => 'person', 'target_optional' => true, 'action' => 'افزودن شخص مرتبط با نسخه', 'apply' => 'person_role'],
            // remove: the reviewer picks the row to delete, as for a work (step 14.689)
            'person_role_removed' => ['label' => 'یکی از اشخاص مرتبط با این نسخه نادرست ثبت شده است و باید حذف شود', 'target' => 'person', 'target_optional' => true, 'action' => 'حذف شخص مرتبط با نسخه', 'apply' => 'person_role', 'remove' => true],
            'manuscript_relation' => ['label' => 'این نسخه با نسخۀ دیگری رابطه دارد (استنساخ، مقابله، مجلد دیگر، نسخۀ عکسی یا میکروفیلم)', 'target' => 'manuscript', 'action' => 'ثبت رابطۀ دو نسخه', 'apply' => 'record_relation'],
            // The other copy is the one named in the wrong row; the reviewer picks the rows between the two (step 14.689)
            'manuscript_relation_removed' => ['label' => 'رابطۀ این نسخه با نسخۀ دیگری نادرست ثبت شده است و باید حذف شود', 'target' => 'manuscript', 'action' => 'حذف رابطۀ دو نسخه', 'apply' => 'remove_relation'],
            // The new library is optional (only the number changed); payload.shelfmark carries the new number
            'relocated' => ['label' => 'این نسخه به کتابخانۀ دیگری منتقل شده یا شماره‌اش تغییر کرده است', 'target' => 'library', 'target_optional' => true, 'action' => 'تغییر کتابخانه یا شمارۀ نسخه', 'apply' => 'relocate'],
            'redundant' => ['label' => 'این رکورد زائد است (نسخه‌ای وجود ندارد؛ مثلاً توضیح یا سرعنوانی که به‌اشتباه نسخه ثبت شده)', 'target' => null, 'action' => 'حذف رکورد زائد', 'apply' => 'remove'],
        ],
        'work' => [
            'duplicate' => ['label' => 'این اثر تکراری است (همان اثر دیگری است)', 'target' => 'work', 'action' => 'ادغام اثر تکراری', 'apply' => 'merge'],
            'author_is' => ['label' => 'پدیدآور این اثر شخص دیگری است (انتساب فعلی نادرست است)', 'target' => 'person', 'action' => 'تعیین پدیدآور', 'apply' => 'contributor_set'],
            'author_also' => ['label' => 'این اثر پدیدآور دیگری هم دارد', 'target' => 'person', 'action' => 'افزودن پدیدآور', 'apply' => 'contributor_add'],
            'person_role' => ['label' => 'شخص دیگری با این اثر مرتبط است (مترجم، تقدیم‌شده به، به سفارش، مصحح…)', 'target' => 'person', 'target_optional' => true, 'action' => 'افزودن شخص مرتبط با اثر', 'apply' => 'person_role'],
            // remove: the reviewer picks the row to delete; role, person or name only point at it
            'person_role_removed' => ['label' => 'یکی از اشخاص مرتبط با این اثر نادرست ثبت شده است و باید حذف شود', 'target' => 'person', 'target_optional' => true, 'action' => 'حذف شخص مرتبط با اثر', 'apply' => 'person_role', 'remove' => true],
            'work_relation' => ['label' => 'این اثر با اثر دیگری رابطه دارد (شرح، حاشیه، ترجمه، تلخیص، نظم، تکمله، ردیه…)', 'target' => 'work', 'action' => 'ثبت رابطۀ دو اثر', 'apply' => 'record_relation'],
            'work_relation_removed' => ['label' => 'رابطۀ این اثر با اثر دیگری نادرست ثبت شده است و باید حذف شود', 'target' => 'work', 'action' => 'حذف رابطۀ دو اثر', 'apply' => 'remove_relation'],
            // ...and with a work that has no record (work_text_relations), sent from that row's own button
            'work_relation_text_removed' => ['label' => 'این رابطه با اثری بیرون از فهارس نادرست ثبت شده است و باید حذف شود', 'target' => null, 'action' => 'حذف رابطه با اثری بیرون از فهارس', 'apply' => 'remove_text_relation', 'from_row' => true],
            // The other work has no record on the site (step 14.280): its title and author are the submitted text, and
            // the relation is a row of work_text_relations. no_direct: there is no second record for the panel's tools.
            'work_relation_text' => ['label' => 'این اثر با اثری رابطه دارد که در فهارس رکوردی ندارد (شرح، حاشیه، ترجمه…)', 'target' => null, 'action' => 'ثبت رابطه با اثری بیرون از فهارس', 'apply' => 'text_relation', 'needs_text' => true, 'no_direct' => true],
            'redundant' => ['label' => 'این رکورد زائد است (اثری وجود ندارد؛ مثلاً توضیح یا سرعنوانی که به‌اشتباه اثر ثبت شده)', 'target' => null, 'action' => 'حذف رکورد زائد', 'apply' => 'remove'],
            'conflated' => ['label' => 'دو اثر متفاوت در این رکورد خلط شده‌اند (برخی نسخه‌ها از اثر دیگری‌اند)', 'target' => null, 'action' => 'تفکیک اثر', 'apply' => 'split', 'needs_text' => true],
        ],
        'library' => [
            'duplicate' => ['label' => 'این کتابخانه تکراری است (همان کتابخانۀ دیگری است)', 'target' => 'library', 'action' => 'ادغام کتابخانۀ تکراری', 'apply' => 'merge_library'],
            'merged_into' => ['label' => 'این کتابخانه با کتابخانۀ دیگری ادغام شده و نسخه‌هایش اکنون آنجاست', 'target' => 'library', 'action' => 'ادغام در کتابخانۀ دیگر', 'apply' => 'merge_library'],
            'renamed' => ['label' => 'نام این کتابخانه تغییر کرده است', 'target' => null, 'action' => 'تغییر نام کتابخانه', 'apply' => 'rename_library', 'needs_text' => true],
        ],
        // The people of the source's volumes (step 14.58): a cataloger from the list, or only a name; the volume is
        // optional (all volumes), in payload.volume_id. See VolumeCatalogers.
        'source' => [
            'cataloger_is' => ['label' => 'فهرست‌نگار این فهرست (یا یکی از جلدهایش) شخص دیگری است', 'target' => 'cataloger', 'target_optional' => true, 'action' => 'تعیین فهرست‌نگار جلد', 'apply' => 'volume_cataloger', 'replace' => true],
            'cataloger_also' => ['label' => 'این فهرست (یا یکی از جلدهایش) فهرست‌نگار، همکار یا ناظر دیگری هم دارد', 'target' => 'cataloger', 'target_optional' => true, 'action' => 'افزودن فهرست‌نگار جلد', 'apply' => 'volume_cataloger'],
            // its library and the source it is a printing of (step 14.689): a column set to the record picked, or emptied
            // when none is picked; offered from the line on the page (from_row keeps them off the general cards)
            'library_is' => ['label' => 'کتابخانۀ این منبع کتابخانۀ دیگری است، یا این منبع به کتابخانه‌ای وابسته نیست', 'target' => 'library', 'target_optional' => true, 'action' => 'تعیین کتابخانۀ منبع', 'apply' => 'source_link', 'column' => 'library_id', 'from_row' => true],
            'edition_of_is' => ['label' => 'این منبع یکی از چاپ‌های منبع دیگری است، یا از چاپ‌های منبع ثبت‌شده نیست', 'target' => 'source', 'target_optional' => true, 'action' => 'تعیین منبعی که این منبع یکی از چاپ‌های آن است', 'apply' => 'source_link', 'column' => 'edition_of_id', 'from_row' => true],
        ],
        'person' => [
            'duplicate' => ['label' => 'این شخص همان شخص دیگری است', 'target' => 'person', 'action' => 'ادغام اشخاص', 'apply' => 'merge_people'],
            'alias' => ['label' => 'نام یا شهرت دیگری از همین شخص', 'target' => null, 'action' => 'افزودن نام دیگر', 'apply' => 'alias', 'needs_text' => true],
            // A period of the person's life (item 139, step 14.219): the kind in payload.role, where, when and the source in
            // the text; the reviewer enters the place and the years on approval. no_direct: a reviewer adds one on the person's page.
            'period' => ['label' => 'دوره‌ای از زندگی این شخص (اقامت، تحصیل، تدریس، سفر، منصب)', 'target' => null, 'action' => 'ثبت دورۀ زندگی', 'apply' => 'person_period', 'needs_text' => true, 'no_direct' => true],
            // One period that is wrong (step 14.689), sent from that period's own button (from_row: no card of its own); the
            // reviewer corrects or removes it with the period's form
            'period_wrong' => ['label' => 'این دورۀ زندگی نادرست ثبت شده است و باید اصلاح یا حذف شود', 'target' => null, 'action' => 'اصلاح یا حذف دورۀ زندگی', 'apply' => 'person_period_fix', 'needs_text' => true, 'no_direct' => true, 'from_row' => true],
            'redundant' => ['label' => 'این رکورد زائد است (شخصی با این نام وجود ندارد؛ مثلاً عنوان یا عبارتی که به‌اشتباه نام شخص ثبت شده)', 'target' => null, 'action' => 'حذف رکورد زائد', 'apply' => 'remove'],
            'conflated' => ['label' => 'دو شخص متفاوت در این رکورد خلط شده‌اند (برخی آثار یا نسخه‌ها از شخص دیگری‌اند)', 'target' => null, 'action' => 'تفکیک شخص', 'apply' => 'split', 'needs_text' => true],
        ],
    ];

    /**
     * Answers of «تصحیح جمعی» (backlog item 80) that keep the data as it is: kept out of the suggestion forms, filed
     * only by a queue, and decided in the panel's queue (apply «queue»).
     *
     * @i18n label, action
     */
    public const QUEUE_RELATIONS = [
        'person' => [
            'namesakes_apart' => ['label' => 'این اشخاص هم‌نام چند نفرند و جدا می‌مانند', 'target' => null, 'action' => 'جدا ماندن اشخاص هم‌نام', 'apply' => 'queue', 'queue_only' => true],
            'one_person' => ['label' => 'همۀ نسخه‌های این رکورد از یک نفرند', 'target' => null, 'action' => 'یک نفر بودن رکورد', 'apply' => 'queue', 'queue_only' => true],
        ],
        'work' => [
            'author_not' => ['label' => 'پدیدآور این اثر آن شخص نیست', 'target' => null, 'action' => 'رد پیوند پدیدآور', 'apply' => 'queue', 'queue_only' => true],
        ],
    ];

    public static function relation(string $type, ?string $key): ?array
    {
        $relation = self::RELATIONS[self::typeKey($type)][$key] ?? self::QUEUE_RELATIONS[self::typeKey($type)][$key] ?? null;

        return $relation ? ['key' => $key] + $relation : null;
    }

    /**
     * The relations a form offers for one record type, each with its options: the public suggestion form, the
     * reviewer's convert form and the admin's direct structural tools all read this, so a new relation reaches them all.
     *
     * @return array<int, array> each relation with its key and options (null when it has none)
     */
    public static function relationChoices(string $type, bool $display = false): array
    {
        $type = self::typeKey($type);
        $choices = [];
        foreach (self::RELATIONS[$type] ?? [] as $key => $relation) {
            $choices[] = ['key' => $key] + $relation + ['options' => self::relationOptions($type, $relation, $display)];
        }

        return $display ? array_map(fn ($c) => ['label' => __($c['label']), 'action' => __($c['action'])] + $c, $choices) : $choices;
    }

    /**
     * The options of a relation that needs one (a person's role in the copy, a kind of relation between records). The
     * keys are what the form submits, the labels what it shows: with $display they are the page's language's, for the
     * config of a public page only (RecordRelations::options stays Persian for the readings and the panel).
     */
    public static function relationOptions(string $type, array $relation, bool $display = false): ?array
    {
        $options = match ($relation['apply'] ?? null) {
            'person_role' => self::personRoles($type),
            'record_relation' => $display ? RecordRelations::displayOptions($type) : RecordRelations::options($type),
            // the same kinds, the other work being the one the submitter names
            'text_relation' => $display ? RecordRelations::displayOptions($type, true)
                : array_map(fn ($label) => str_replace('اثر انتخاب‌شده', 'اثری که نام می‌برید', $label), RecordRelations::options($type)),
            'volume_cataloger' => VolumeCatalogers::ROLES,
            'person_period' => \App\Models\PersonPeriod::KINDS,
            default => null,
        };
        // the sentences of the two relation kinds are built already translated
        $built = $display && in_array($relation['apply'] ?? null, ['record_relation', 'text_relation'], true);

        return $display && $options !== null && ! $built ? array_map(fn ($label) => __($label), $options) : $options;
    }

    /** The roles a person can have in a copy (owner, endower…) or a work (translator, dedicatee…), besides scribe and author. */
    public static function personRoles(string $type): array
    {
        return self::typeKey($type) === 'work' ? \App\Models\WorkPerson::ROLES : \App\Models\ManuscriptPerson::ROLES;
    }

    /**
     * A field's label as a reader of the page's language is shown it. The label itself stays Persian (the reviewer's desk
     * and the stored suggestions read it): a field with names or numbers in it carries its whole key in label_key and the
     * values in label_args, which are put in here.
     */
    public static function displayLabel(array $field): string
    {
        $args = $field['label_args'] ?? [];

        return match (true) {
            isset($field['new_note_type']) => self::newNoteLabelText($field['new_note_type']) ?? __($field['label']),
            // the cataloguer's own label of an item is data
            ! empty($field['label_data']) => $field['label'],
            isset($field['entry_id']) => ($args['edition'] ?? null) ? __('نشانی در :name، چاپ :edition', $args) : __('نشانی در :name', ['name' => (string) ($args['name'] ?? '')]),
            isset($field['label_key']) => __($field['label_key'], self::labelArgs($field)),
            default => __($field['label']),
        };
    }

    /** @return array<string, string> the values of label_args as the page shows them: numbers in its digits, type names translated */
    private static function labelArgs(array $field): array
    {
        $args = [];
        foreach ($field['label_args'] ?? [] as $key => $value) {
            $args[$key] = is_int($value) ? \App\Support\Num::num($value)
                : (in_array($key, $field['label_translate'] ?? [], true) ? __((string) $value) : (string) $value);
        }

        return $args;
    }

    /** A choice field's options for the page: the submitted value (Persian, as it is stored and compared) => its label shown */
    public static function displayOptions(array $field): array
    {
        return array_combine($field['options'] ?? [], array_map(fn ($option) => __($option), $field['options'] ?? []));
    }

    /**
     * The field's current value as the page shows it: the yes/no words, the catalogue's «none», an autograph's mark and an
     * address read in the page's language. The stored value (currentValue) stays Persian; this is for the form's display.
     */
    public static function displayCurrent(array $field, ?string $current): ?string
    {
        if ($current === null) {
            return null;
        }
        if ($field['input'] === 'boolean') {
            return __($current);
        }
        if (! empty($field['vocab_term'])) {
            return \App\Support\Vocab::term($current);
        }
        if (isset($field['bit_label']) && $current === $field['bit_label']) {
            return __($current);
        }
        if ($field['input'] === 'person' && preg_match('/^دستخط مؤلف(?: \((.*)\))?$/us', $current, $m)) {
            return isset($m[1]) ? __('دستخط مؤلف (:name)', ['name' => $m[1]]) : __('دستخط مؤلف');
        }
        if ($field['input'] === 'catalog_page') {
            if ($current === self::ABSENT) {
                return __(self::ABSENT);
            }
            if ($page = self::parseCatalogPage($current)) {
                // the digits of the page's language, with no thousands separator (as formatCatalogPage writes them)
                $num = fn (int $n) => \App\Support\Num::digits((string) $n);
                $unit = ($field['unit'] ?? 'ص') === 'ستون' ? __('ستون :n', ['n' => $num($page['page'])]) : __('ص :n', ['n' => $num($page['page'])]);
                $row = $page['row'] ? [isset($field['entry_id']) ? __('ش :n', ['n' => $num($page['row'])]) : __('ردیف :n', ['n' => $num($page['row'])])] : [];

                return implode('، ', [__('ج :n', ['n' => $num($page['volume'])]), $unit, ...$row]);
            }
        }
        // several of a field's values, each by its label in the page's language (step 14.707)
        if ($field['input'] === 'choices') {
            return implode('، ', array_map(fn ($label) => __($label), self::choicesOf($current)));
        }

        return $current;
    }

    /**
     * A record's fields as the suggestion forms describe them to the browser: input type and the address field's
     * flags, with the dynamic fields of the record (source_entry_N, bibliography_page_*) when a record is given.
     *
     * @return array<string, array{name: string, label: string, input: string, withRow: bool, canBeAbsent: bool, unit: string}>
     */
    public static function fieldChoices(string $type, ?Model $record = null): array
    {
        $choices = [];
        foreach ($record ? self::recordFields($record) : self::fields($type) as $name => $def) {
            $choices[$name] = [
                'name' => $name,
                'label' => $def['label'],
                'input' => $def['input'],
                'withRow' => ! empty($def['with_row']),
                'canBeAbsent' => ! empty($def['can_be_absent']),
                'unit' => $def['unit'] ?? 'ص',
                'clearable' => self::clearable($def),
                'pair' => $def['pair']['label'] ?? null,
                // a choice's values, by their labels (step 14.497)
                'options' => $def['options'] ?? [],
            ];
            // What the record holds now, so a reviewer who converts a suggestion sees what it would replace
            if ($record) {
                $choices[$name]['current'] = self::currentValue($record, ['name' => $name] + $def);
                $choices[$name]['pairCurrent'] = self::pairCurrent($record, ['name' => $name] + $def);
            }
        }

        return $choices;
    }

    // @i18n
    private const FLAG_LABELS = [
        'is_autograph' => 'نسخۀ اصل (دستخط مؤلف)',
        'has_author_marginalia' => 'حواشی به خط مؤلف',
        'corrected_by_author' => 'مقابله یا تصحیح به دست مؤلف',
        'collated_with_author_copy' => 'مقابله با نسخۀ مؤلف',
        'copied_from_author_copy' => 'کتابت از روی نسخۀ مؤلف',
        'is_illuminated' => 'تذهیب و سرلوح',
        'is_illustrated' => 'نگاره و نقاشی',
        'is_corrected' => 'تصحیح‌شده (مصحح)',
        'has_marginal_notes' => 'دارای حواشی (محشی)',
        'is_ruled' => 'سطور مجدول (جدول‌بندی)',
        'has_catchwords' => 'دارای رکابه',
        'is_collated' => 'مقابله و بلاغ',
        'is_facsimile' => 'نسخه عکسی / میکروفیلم',
    ];

    public static function fields(string $type): array
    {
        return match (self::typeKey($type)) {
            'manuscript' => self::manuscriptFields(),
            'work' => self::workFields(),
            'person' => self::personFields(),
            'library' => self::libraryFields(),
            'source' => self::sourceFields(),
            'subject' => self::subjectFields(),
            'cataloger' => self::catalogerFields(),
            default => [],
        };
    }

    public static function field(string $type, ?string $name): ?array
    {
        if ($name === null) {
            return null;
        }
        $field = self::fields($type)[$name] ?? match (self::typeKey($type)) {
            'manuscript' => self::sourceEntryField($name) ?? self::noteField($name) ?? self::collectionField($name) ?? self::quoteItemField($name),
            'work' => self::bibliographyPageField($name) ?? self::altTitleField($name) ?? self::sourceEntryField($name) ?? self::workExcerptField($name),
            'person' => self::aliasField($name),
            // its place in a source, on the card of «در منابع» (step 14.689)
            'library' => self::sourceEntryField($name),
            // a column of one of its volumes or of a volume's parts (step 14.689)
            'source' => self::sourceChildField($name),
            default => null,
        };

        return $field ? ['name' => $name] + $field : null;
    }

    /**
     * A field of this very record, or null: an address field must be one of the record's own, its entry in another
     * source or a page its bibliography cites. Used by the public form and by the reviewer's convert form.
     */
    public static function fieldOf(Model $record, ?string $name): ?array
    {
        $field = self::field($record::class, $name);
        // one of the record's other titles, or the field that adds one: the record's own, with its title in the label
        if ($field && (isset($field['alt_title']) || isset($field['alias']))) {
            $own = self::recordFields($record)[$field['name']] ?? null;

            return $own ? ['name' => $field['name']] + $own : null;
        }
        if (! $field || (isset($field['child']) && ! ($record instanceof Source && $field['child']['source_id'] === (int) $record->id))
            || (isset($field['work_excerpt_id']) && ! \App\Models\TextExcerpt::whereKey($field['work_excerpt_id'])->where('owner_type', $record::class)->where('owner_id', $record->id)->exists())
            || (isset($field['entry_id']) && ! SourceEntry::whereKey($field['entry_id'])->where('citable_type', $record::class)->where('citable_id', $record->id)->exists())
            || (isset($field['bibliography']) && ! array_key_exists($field['name'], self::recordFields($record)))
            // an old list of notes the page no longer shows (step 14.683)
            || (! empty($field['one_line_items']) && ! array_key_exists($field['name'], self::recordFields($record)))
            // a note of this very copy, or a new one of a type the copy can take
            || ((isset($field['note_id']) || isset($field['new_note_type']) || isset($field['note_type_of']) || isset($field['note_author_of'])) && ! array_key_exists($field['name'], self::recordFields($record)))
            // one of the copy's incipits or explicits, or one more of them (step 14.419)
            // (a field named by its text, from before the rows of step 14.544, while the text is the copy's)
            || (isset($field['quote_item']) && ! array_key_exists($field['name'], self::recordFields($record)) && ! ($field['quote_item'] !== 'new' && ! isset($field['excerpt_id']) && self::quoteItem($record, $field)))
            // a field of the copy's «مجموعه»: the copy is a treatise of one
            || (isset($field['collection']) && ! ($record instanceof Manuscript && $record->boundCollection()))) {
            return null;
        }

        return $field;
    }

    /**
     * The submitted value in its stored form: an address is written as «ج 2، ص 7» whatever the submitter typed.
     * Throws ValidationException (suggested_value) when an address has no volume and page.
     */
    public static function submittedValue(array $field, ?string $value): string
    {
        $value = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
        // one of the field's own values (step 14.269)
        // ...or none, when the field may be emptied (a request to empty it sends no value)
        if ($field['input'] === 'choice' && ! in_array($value, $field['options'], true) && ! ($value === '' && self::clearable($field))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['suggested_value' => __('یکی از گزینه‌های فهرست را برگزینید.')]);
        }
        // ...or several of them, written by their labels in the list's order (step 14.707)
        if ($field['input'] === 'choices') {
            $chosen = self::choicesOf($value);
            if (array_diff($chosen, $field['options']) || (! $chosen && ! self::clearable($field))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['suggested_value' => __('یک یا چند گزینه از فهرست را برگزینید.')]);
            }

            return implode('، ', array_values(array_intersect($field['options'], $chosen)));
        }
        if ($field['input'] !== 'catalog_page' || (! empty($field['can_be_absent']) && $value === self::ABSENT)) {
            return $value;
        }
        $page = self::parseCatalogPage($value);
        if (! $page) {
            throw \Illuminate\Validation\ValidationException::withMessages(['suggested_value' => __('شمارۀ جلد و صفحه را بنویسید.')]);
        }

        return self::formatCatalogPage($page['volume'], $page['page'], $page['row'], $field['unit'] ?? 'ص', isset($field['entry_id']) ? 'ش' : 'ردیف');
    }

    /** Accepts a short key ('manuscript') or a model class. */
    public static function typeKey(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        if (isset(self::TYPES[$type])) {
            return $type;
        }
        $key = array_search(ltrim($type, '\\'), self::TYPES, true);

        return $key === false ? null : $key;
    }

    public static function modelClass(string $type): ?string
    {
        $key = self::typeKey($type);

        return $key ? self::TYPES[$key] : null;
    }

    /**
     * The record types with structural tools (backlog item 45): a source has relations of its own (its volumes'
     * catalogers), applied only through a reviewed suggestion.
     */
    public const STRUCTURE_TYPES = ['manuscript', 'work', 'person', 'library'];

    /** What a relation may point at: a record type, or a cataloger (step 14.58), which has fields of its own since step 14.689. */
    public const TARGETS = ['cataloger' => Cataloger::class];

    public static function targetClass(?string $target): ?string
    {
        return $target === null ? null : (self::TARGETS[$target] ?? self::modelClass($target));
    }

    /** Short identification of a record for pickers and the reviewer desk. */
    public static function describe(Model $record): array
    {
        if ($record instanceof Cataloger) {
            return ['label' => $record->name, 'sub' => implode(' · ', array_filter([$record->life_years_text,
                $record->volumes_count ? trans_choice(':count جلد فهرست', $record->volumes_count, ['count' => \App\Support\Num::num($record->volumes_count)]) : null])), 'url' => route('catalogers.show', $record->getRouteKey()), 'id' => $record->id];
        }

        return match (self::typeKey($record::class)) {
            'manuscript' => [
                'label' => trim(($record->work?->primary_title ?? 'نسخه') . ' — ' . ($record->libraryRecord?->tr('name') ?? $record->library ?? '') . ' ' . (\App\Support\ShownShelfmark::text($record->shelfmark, $record->library, $record->city) ?? '')),
                'sub' => implode(' · ', array_filter([$record->city, $record->scribe_name ? __('کاتب: :name', ['name' => $record->scribe_name]) : null, $record->copy_date_raw])),
                'url' => route('manuscripts.show', $record),
            ],
            'work' => [
                'label' => $record->primary_title,
                'sub' => implode(' · ', array_filter([$record->author_name, $record->composition_date_raw, trans_choice(':count نسخه', (int) $record->manuscripts_count, ['count' => \App\Support\Num::num($record->manuscripts_count)])])),
                'url' => route('works.show', $record),
            ],
            'person' => [
                // a person's and a library's name in the page's language (step 14.657); the panel's pages are Persian
                'label' => $record->tr('name'),
                'sub' => implode(' · ', array_filter([
                    \App\Http\Controllers\SuggestionController::lifeYears($record),
                    $record->works_count ? trans_choice(':count اثر', $record->works_count, ['count' => \App\Support\Num::num($record->works_count)]) : null,
                    $record->manuscripts_count ? trans_choice(':count نسخه', $record->manuscripts_count, ['count' => \App\Support\Num::num($record->manuscripts_count)]) : null,
                ])),
                'url' => route('people.show', $record),
            ],
            'library' => ['label' => $record->tr('name'), 'sub' => \App\Support\Vocab::term($record->city), 'url' => route('libraries.show', $record)],
            'subject' => ['label' => $record->tr('name'), 'sub' => $record->parent ? __('زیرشاخۀ :parent', ['parent' => $record->parent->tr('name')]) : null, 'url' => route('subjects.show', $record)],
            'source' => ['label' => $record->title, 'sub' => implode(' · ', array_filter([isset(Source::KIND_LABELS[$record->kind]) ? __(Source::KIND_LABELS[$record->kind]) : null, $record->compiler])), 'url' => $record->code ? route('sources.show', $record->code) : route('sources.index')],
            default => ['label' => '#' . $record->getKey(), 'sub' => null, 'url' => null],
        } + ['id' => $record->getKey()];
    }

    /** The record types' names, as the panel and (through __) the public pages say them */
    // @i18n
    private const TYPE_LABELS = [
        'manuscript' => 'نسخه',
        'work' => 'اثر',
        'person' => 'شخص',
        'library' => 'کتابخانه',
        'cataloger' => 'فهرست‌نگار',
        'source' => 'منبع',
        'subject' => 'موضوع',
    ];

    /** Kept in Persian (it is stored and compared); a public page prints it through __ */
    public static function typeLabel(?string $type): string
    {
        // @i18n
        if ($type === null) {
            return 'بازخورد سایت';
        }

        return self::TYPE_LABELS[self::typeKey($type) ?? $type] ?? class_basename($type);
    }

    /** The address field of a manuscript's entry in another source (step 13.3). */
    public const SOURCE_ENTRY_PREFIX = 'source_entry_';

    /**
     * The columns of a source's volumes and of their parts that its page shows (step 14.689): «volume_{id}_title»,
     * «volume_{id}_year», «part_{id}_title», «part_{id}_pages». kind => what => [column, label, label with the volume's number, required]
     *
     * @i18n
     */
    private const SOURCE_CHILD_LABELS = ['عنوان جلد :n', 'سال نشر جلد :n', 'عنوان بخشی از جلد :n', 'صفحه‌های بخشی از جلد :n'];

    private const SOURCE_CHILDREN = [
        'volume' => ['title' => ['title', 'عنوان جلد', 0, false], 'year' => ['publication_year', 'سال نشر جلد', 1, false]],
        'part' => ['title' => ['title', 'عنوان بخش', 2, true], 'pages' => ['pages', 'صفحه‌های بخش', 3, false]],
    ];

    public static function sourceChildField(string $name, ?Model $row = null, ?\App\Models\SourceVolume $volume = null): ?array
    {
        if (! preg_match('/^(volume|part)_(\d+)_(title|year|pages)$/', $name, $m) || ! isset(self::SOURCE_CHILDREN[$m[1]][$m[3]])) {
            return null;
        }
        [$column, $label, $key, $required] = self::SOURCE_CHILDREN[$m[1]][$m[3]];
        $class = $m[1] === 'volume' ? \App\Models\SourceVolume::class : \App\Models\CatalogVolumePart::class;
        $row ??= $class::find((int) $m[2]);
        if (! $row) {
            return null;
        }
        $volume = $m[1] === 'volume' ? $row : ($volume ?? \App\Models\SourceVolume::find($row->catalog_volume_id));
        if (! $volume) {
            return null;
        }

        return ['label' => $label, 'label_key' => self::SOURCE_CHILD_LABELS[$key], 'label_args' => ['n' => (int) $volume->volume_number], 'input' => 'text',
            'child' => ['class' => $class, 'id' => $row->id, 'column' => $column, 'source_id' => (int) $volume->source_id]] + ($required ? ['required' => true] : []);
    }

    /** «work_excerpt_123»: one numbered incipit or explicit of a work, or one of a part's (text_excerpts, step 14.689) */
    public const WORK_EXCERPT_PREFIX = 'work_excerpt_';

    /** The labels of a work's excerpt fields, by kind, for a field read without its row */
    // @i18n
    private const WORK_EXCERPT_LABELS = ['incipit' => 'یکی از آغازهای اثر', 'explicit' => 'یکی از انجام‌های اثر'];

    /**
     * The field of one of a work's rows of text_excerpts: the text as the page shows it under the row's heading
     * («آغاز ۲ (دیباچه)», «آغاز جلد دوم»). It may not be emptied: a wrong row is one the reviewer removes in the panel.
     */
    public static function workExcerptField(string $name, ?\App\Models\TextExcerpt $excerpt = null): ?array
    {
        if (! preg_match('/^' . self::WORK_EXCERPT_PREFIX . '(\d+)$/', $name, $m)) {
            return null;
        }
        $excerpt ??= \App\Models\TextExcerpt::whereKey((int) $m[1])->where('owner_type', Work::class)->whereNotNull('text')->first();
        if (! $excerpt || $excerpt->owner_type !== Work::class) {
            return null;
        }

        return ['label' => self::WORK_EXCERPT_LABELS[$excerpt->kind] ?? 'آغاز یا انجام اثر', 'input' => 'textarea', 'work_excerpt_id' => $excerpt->id, 'required' => true];
    }

    /** The name that field had before step 13.3, by the manuscript_catalog_references row. */
    public const CATALOG_REFERENCE_PREFIX = 'catalog_reference_';

    /**
     * Whether a suggestion may ask for the field to be emptied: a yes/no flag has no empty state, a required field
     * may not be empty, and a copy missing from another source is said with «نیست» instead.
     */
    /** @return list<string> the values of a «choices» field, written joined by «، » */
    public static function choicesOf(?string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[،,]/u', (string) $value)), fn ($v) => $v !== '')));
    }

    public static function clearable(array $field): bool
    {
        return $field['input'] !== 'boolean' && empty($field['required']) && empty($field['can_be_absent']);
    }

    /** Shown for a suggestion that asks for the field to be emptied (payload clear). */
    // @i18n
    public const CLEAR_LABEL = '— این فیلد خالی شود —';

    /** Value of a catalog_page field that says the record is not in that source at all. */
    // @i18n
    public const ABSENT = 'نیست';

    /**
     * The fields of a record's places in sources the reader does not see on its page (backlog item 147, step 14.490):
     * Fankha's own place (fankha_page) and its other printings' (source_entry_{id}) where the reader sees the record
     * first-hand (SourceVisibility). They have no button on the page, so the form leaves them out, and with them
     * Fankha's name; a suggestion sent for one is still checked against recordFields.
     *
     * @return list<string>
     */
    public static function unseenSourceFields(Model $record): array
    {
        if (! method_exists($record, 'sources') || ! in_array(\App\Models\Concerns\HasSourceEntries::class, class_uses_recursive($record), true)) {
            return [];
        }
        $sources = $record->sources();
        $seesFirstHand = $sources->seesFirstHand();
        $visibility = \App\Support\SourceVisibility::forViewer();
        $unseen = [];
        if (($primary = $sources->primary()) && ! $visibility->shows($primary->source, $seesFirstHand)) {
            $unseen[] = 'fankha_page';
        }
        foreach ($sources->cards() as $entry) {
            if (! $visibility->shows($entry->source, $seesFirstHand)) {
                $unseen[] = self::SOURCE_ENTRY_PREFIX . $entry->id;
            }
        }

        return $unseen;
    }

    /**
     * The fields of one record: the fixed list plus, for a manuscript, one address field per catalogue
     * reference shown on its page (backlog item 51).
     */
    public static function recordFields(Model $record): array
    {
        $fields = self::fields($record::class);
        if ($record instanceof Manuscript) {
            // a copy of several incipits or explicits (two texts in one record, a text in parts): each is a field of
            // its own, and one more can be added beside those the copy has (step 14.419)
            foreach (self::QUOTE_ITEMS as $column => [$prefix, , $word]) {
                $list = self::quoteList($record, $column);
                foreach (count($list) > 1 ? $list : [] as $index => $item) {
                    $name = self::quoteItemNameOf($column, $item);
                    // the cataloguer's own label of the item is data; the numbered one is ours
                    $own = trim((string) ($item['label'] ?? ''));
                    $fields[$name] = ($own !== '' ? ['label' => $own, 'label_data' => true]
                        : ['label' => $word . ' ' . \App\Support\Fa::digits((string) ($index + 1)), 'label_key' => self::QUOTE_LABELS[$column]['n'], 'label_args' => ['n' => $index + 1]])
                        + self::quoteItemField($name, $item['id'] ? $column : null);
                }
                if ($list) {
                    $fields[$prefix . 'new'] = self::quoteItemField($prefix . 'new');
                }
            }
        }
        // the record's entries the page shows, each with its own address field (Fankha's own is fankha_page): a copy's,
        // and a work's and a library's, whose cards had the button and no field behind it (step 14.689)
        if ($record instanceof Manuscript || $record instanceof Work || $record instanceof Library) {
            foreach ($record->sources()->cards() as $entry) {
                if ($field = self::sourceEntryField(self::SOURCE_ENTRY_PREFIX . $entry->id, $entry)) {
                    $fields[self::SOURCE_ENTRY_PREFIX . $entry->id] = $field;
                }
            }
        }
        // the volumes of a source and their parts, each column the page shows (step 14.689)
        if ($record instanceof Source) {
            // the parts only once the deploy has migrated their tables (CatalogVolumePart::ready)
            $parts = \App\Models\CatalogVolumePart::ready();
            foreach ($record->volumes()->when($parts, fn ($q) => $q->with('parts'))->get() as $volume) {
                foreach (['title', 'year'] as $what) {
                    $fields["volume_{$volume->id}_{$what}"] = self::sourceChildField("volume_{$volume->id}_{$what}", $volume);
                }
                foreach ($parts ? $volume->parts : [] as $part) {
                    foreach (['title', 'pages'] as $what) {
                        $fields["part_{$part->id}_{$what}"] = self::sourceChildField("part_{$part->id}_{$what}", $part, $volume);
                    }
                }
            }
        }
        // a work's numbered incipits and explicits and those of its parts, each a field of its own (step 14.689)
        if ($record instanceof Work) {
            foreach ($record->excerpts()->whereNotNull('text')->get() as $excerpt) {
                $fields[self::WORK_EXCERPT_PREFIX . $excerpt->id] = self::workExcerptField(self::WORK_EXCERPT_PREFIX . $excerpt->id, $excerpt);
            }
        }
        if ($record instanceof Manuscript) {
            // each typed note of the copy is a field of its own, and a seal, an ownership note, an endowment or an
            // acquisition can be added (step 14.264), to a copy without a note too (step 14.318); the list of them
            // all is then no field, unless the page still shows it (Manuscript::keepsSealsList)
            foreach ($record->notes as $note) {
                $fields[self::NOTE_PREFIX . $note->id] = self::noteField(self::NOTE_PREFIX . $note->id, $note);
                // ...and so is its type (step 14.269)
                $fields[self::NOTE_TYPE_PREFIX . $note->id] = self::noteField(self::NOTE_TYPE_PREFIX . $note->id, $note);
                // ...and whether it is the author's (step 14.689)
                $fields[self::NOTE_AUTHOR_PREFIX . $note->id] = self::noteField(self::NOTE_AUTHOR_PREFIX . $note->id, $note);
            }
            $provenance = ! $record->keepsSealsList() || ! $record->ownership_and_seals_list;
            if ($provenance) {
                unset($fields['ownership_and_seals']);
            }
            // the two old lists of notes stay while the page shows them (Manuscript::keepsOldNotes, step 14.683)
            if (! $record->keepsOldNotes() || ! $record->residualNoteParts()) {
                unset($fields['residual_notes']);
            }
            if (! $record->keepsOldNotes() || ! $record->editorial_notes_list) {
                unset($fields['editorial_notes']);
            }
            // what only some copies have and the page shows only then (step 14.689)
            foreach (['lines_raw', 'copy_date_note'] as $column) {
                if (blank($record->{$column})) {
                    unset($fields[$column]);
                }
            }
            if (! self::metaList($record, 'other_shelfmarks')) {
                unset($fields['other_shelfmarks']);
            }
            if (! $record->is_facsimile && blank($record->original_note)) {
                unset($fields['original_note']);
            }
            // a note of any type can be added (step 14.269); one of provenance not beside the old list of them
            foreach (ManuscriptNote::GROUPS as $key => $group) {
                foreach ($key === 'provenance' && ! $provenance ? [] : $group['types'] as $type) {
                    if ($field = self::noteField(self::NEW_NOTE_PREFIX . $type)) {
                        $fields[self::NEW_NOTE_PREFIX . $type] = $field;
                    }
                }
            }
        }
        if ($record instanceof Manuscript && $record->boundCollection()) {
            // what is its «مجموعه»'s: corrected for the whole volume from any of its treatises' pages (step 14.330)
            foreach (array_keys(self::COLLECTION_FIELDS) as $column) {
                $fields[self::COLLECTION_PREFIX . $column] = self::collectionField(self::COLLECTION_PREFIX . $column);
            }
        }
        if ($record instanceof Person) {
            // each other name is a field of its own, and one more adds a name (step 14.299)
            foreach ((array) $record->aliases as $alias) {
                if (is_string($alias) && trim($alias) !== '') {
                    $fields[self::aliasName($alias)] = self::aliasField(self::aliasName($alias), trim($alias));
                }
            }
            $fields[self::ALIAS_NEW] = self::aliasField(self::ALIAS_NEW);
        }
        if ($record instanceof Work) {
            foreach (\App\Support\BibliographyLinks::viewerPages($record->sources()->bibliography()->pluck('citation_text')) as $vp) {
                $name = self::bibliographyPageName($vp);
                if ($field = self::bibliographyPageField($name)) {
                    $fields[$name] = $field;
                }
            }
            // each other title is a field of its own, and one more adds a title (step 14.286)
            foreach ((array) $record->alternative_titles as $item) {
                $title = is_array($item) ? trim((string) ($item['title'] ?? '')) : '';
                if ($title !== '') {
                    $fields[self::altTitleName($title)] = self::altTitleField(self::altTitleName($title), $title);
                }
            }
            $fields[self::ALT_TITLE_NEW] = self::altTitleField(self::ALT_TITLE_NEW);
        }

        return $fields;
    }

    /** column => [the prefix of its items' field names, the metadata list, the word for one] (step 14.419) */
    public const QUOTE_ITEMS = ['incipit_text' => ['incipit_', 'incipits', 'آغاز'], 'explicit_text' => ['explicit_', 'explicits', 'انجام']];

    /** The labels of those fields as whole keys, one set for each word: «:n» is the item's place in the list (displayLabel) */
    // @i18n
    private const QUOTE_LABELS = [
        'incipit_text' => ['one' => 'یکی از آغازهای نسخه', 'add' => 'افزودن آغاز دیگر', 'n' => 'آغاز :n'],
        'explicit_text' => ['one' => 'یکی از انجامهای نسخه', 'add' => 'افزودن انجام دیگر', 'n' => 'انجام :n'],
    ];

    /**
     * The copy's incipits or explicits as it holds them: its rows of text_excerpts (backlog item 177, step 14.544), or
     * before it has them its metadata list and column (CopyExcerpts::items).
     *
     * @return list<array{id: ?int, label: ?string, text: string}>
     */
    public static function quoteList(Model $record, string $column): array
    {
        if (! $record instanceof Manuscript) {
            return [];
        }

        return array_map(fn ($item) => array_diff_key($item, ['row' => 0]), \App\Support\CopyExcerpts::items($record, \App\Support\CopyExcerpts::kindOf($column)));
    }

    /** «incipit_3f2a9c01de»: one incipit of a copy, named by its text (step 14.419), before the copy had rows. */
    public static function quoteItemName(string $column, string $text): string
    {
        return self::QUOTE_ITEMS[$column][0] . substr(md5(trim($text)), 0, 10);
    }

    /** The field of one item of quoteList: «excerpt_123» by its row (step 14.544), else by its text. */
    public static function quoteItemNameOf(string $column, array $item): string
    {
        return ! empty($item['id']) ? \App\Support\CopyExcerpts::FIELD_PREFIX . $item['id'] : self::quoteItemName($column, (string) ($item['text'] ?? ''));
    }

    /**
     * The field of one incipit or explicit of a copy, or of one to add. Emptied, the item is removed. `quote_item` is
     * the field's own name, or «new»; `quote_of` is the column the list belongs to. A row's field («excerpt_123») is
     * of the kind of its row; $column saves asking for it.
     */
    public static function quoteItemField(string $name, ?string $column = null): ?array
    {
        if (preg_match('/^' . \App\Support\CopyExcerpts::FIELD_PREFIX . '(\d+)$/', $name, $m)) {
            $column ??= \App\Support\CopyExcerpts::COLUMNS[\App\Models\TextExcerpt::whereKey((int) $m[1])->where('owner_type', Manuscript::class)
                ->whereNotNull('text')->value('kind') ?? ''] ?? null;

            return $column ? ['label' => 'یکی از ' . self::QUOTE_ITEMS[$column][2] . 'های نسخه', 'label_key' => self::QUOTE_LABELS[$column]['one'], 'input' => 'textarea', 'quote_item' => $name, 'quote_of' => $column, 'excerpt_id' => (int) $m[1]] : null;
        }
        foreach (self::QUOTE_ITEMS as $column => [$prefix, , $word]) {
            if ($name === $prefix . 'new') {
                return ['label' => "افزودن {$word} دیگر", 'label_key' => self::QUOTE_LABELS[$column]['add'], 'input' => 'textarea', 'quote_item' => 'new', 'quote_of' => $column, 'required' => true];
            }
            if (preg_match('/^' . $prefix . '[0-9a-f]{10}$/', $name)) {
                return ['label' => "یکی از {$word}های نسخه", 'label_key' => self::QUOTE_LABELS[$column]['one'], 'input' => 'textarea', 'quote_item' => $name, 'quote_of' => $column];
            }
        }

        return null;
    }

    /** The item a field names, by its row or (a field from before step 14.544) by its text, with its place in the list; null for the adding field. */
    public static function quoteItem(Model $record, array $field): ?array
    {
        foreach (self::quoteList($record, $field['quote_of']) as $index => $item) {
            $name = $field['quote_item'] ?? null;
            if (self::quoteItemNameOf($field['quote_of'], $item) === $name || self::quoteItemName($field['quote_of'], (string) $item['text']) === $name) {
                return ['index' => $index] + $item;
            }
        }

        return null;
    }

    public const ALIAS_PREFIX = 'alias_';

    /** The field that adds another name to a person. */
    public const ALIAS_NEW = 'alias_new';

    /** «alias_3f2a9c01de»: one of a person's other names, named by its text (as altTitleName). */
    public static function aliasName(string $alias): string
    {
        return self::ALIAS_PREFIX . substr(md5(trim($alias)), 0, 10);
    }

    /**
     * The field of one of a person's other names (step 14.299), or of the name to add: the name with its
     * transliteration beside it. Emptied, the name is removed. `alias` is the field's own name, or «new».
     */
    public static function aliasField(string $name, ?string $alias = null): ?array
    {
        // @i18n label
        $pair = ['label' => 'آوانگاری'];
        if ($name === self::ALIAS_NEW) {
            // @i18n label
            return ['label' => 'افزودن نام دیگر', 'input' => 'text', 'alias' => 'new', 'required' => true, 'pair' => $pair];
        }
        if (! preg_match('/^' . self::ALIAS_PREFIX . '[0-9a-f]{10}$/', $name)) {
            return null;
        }

        if ($alias === null) {
            // @i18n label
            return ['label' => 'نام دیگر', 'input' => 'text', 'alias' => $name, 'pair' => $pair];
        }

        // @i18n label_key
        return ['label' => "نام دیگر «{$alias}»", 'label_key' => 'نام دیگر «:name»', 'label_args' => ['name' => $alias], 'input' => 'text', 'alias' => $name, 'pair' => $pair];
    }

    /** The other name of the person a field names, with its place in the list and its transliteration; null for the adding field. */
    public static function aliasItem(Model $record, array $field): ?array
    {
        foreach ($record->aliasItems() as $index => $item) {
            if (self::aliasName($item['name']) === ($field['alias'] ?? null)) {
                return ['index' => $index] + $item;
            }
        }

        return null;
    }

    public const ALT_TITLE_PREFIX = 'alternative_title_';

    /** The field that adds another title to a work. */
    public const ALT_TITLE_NEW = 'alternative_title_new';

    /** «alternative_title_3f2a9c01de»: one of a work's other titles, named by its text so that it survives a reorder. */
    public static function altTitleName(string $title): string
    {
        return self::ALT_TITLE_PREFIX . substr(md5(trim($title)), 0, 10);
    }

    /**
     * The field of one of a work's other titles (step 14.286), or of the title to add: its text with its
     * transliteration beside it. Emptied, the title is removed. `alt_title` is the field's own name, or «new».
     */
    public static function altTitleField(string $name, ?string $title = null): ?array
    {
        // @i18n label
        $pair = ['label' => 'آوانگاری'];
        if ($name === self::ALT_TITLE_NEW) {
            // @i18n label
            return ['label' => 'افزودن عنوان دیگر', 'input' => 'text', 'alt_title' => 'new', 'required' => true, 'pair' => $pair];
        }
        if (! preg_match('/^' . self::ALT_TITLE_PREFIX . '[0-9a-f]{10}$/', $name)) {
            return null;
        }

        if ($title === null) {
            // @i18n label
            return ['label' => 'عنوان دیگر', 'input' => 'text', 'alt_title' => $name, 'pair' => $pair];
        }

        // @i18n label_key
        return ['label' => "عنوان دیگر «{$title}»", 'label_key' => 'عنوان دیگر «:title»', 'label_args' => ['title' => $title], 'input' => 'text', 'alt_title' => $name, 'pair' => $pair];
    }

    /** The item of the work's other titles a field names, with its place in the list; null for the adding field. */
    public static function altTitleItem(Model $record, array $field): ?array
    {
        foreach (array_values((array) ($record->alternative_titles ?? [])) as $index => $item) {
            if (is_array($item) && isset($item['title']) && self::altTitleName((string) $item['title']) === ($field['alt_title'] ?? null)) {
                return ['index' => $index] + $item;
            }
        }

        return null;
    }

    /** The value that goes with the field's own (a title's transliteration) as the record has it now; null without one. */
    public static function pairCurrent(Model $record, array $field): ?string
    {
        if (! isset($field['pair'])) {
            return null;
        }
        if (isset($field['alt_title'])) {
            return self::altTitleItem($record, $field)['transliteration'] ?? null;
        }
        if (isset($field['alias'])) {
            return self::aliasItem($record, $field)['transliteration'] ?? null;
        }

        return $record->{$field['pair']['column']};
    }

    /**
     * The address field of a manuscript's entry in another source, «source_entry_{id}» (step 13.3). A suggestion made
     * before it names the manuscript_catalog_references row, «catalog_reference_{id}», and finds the entry copied from it.
     */
    public static function sourceEntryField(string $name, ?SourceEntry $entry = null): ?array
    {
        if (! $entry) {
            $entry = match (true) {
                (bool) preg_match('/^' . self::SOURCE_ENTRY_PREFIX . '(\d+)$/', $name, $m) => SourceEntry::find((int) $m[1]),
                (bool) preg_match('/^' . self::CATALOG_REFERENCE_PREFIX . '(\d+)$/', $name, $m) => SourceEntry::where('legacy_type', 'catalog_reference')->where('legacy_id', (int) $m[1])->first(),
                default => null,
            };
        }
        // Fankha's own entry is fankha_page; the page Fankha cites has no image to compare with
        if (! $entry || $entry->is_primary || $entry->role !== SourceEntry::ROLE_ENTRY || in_array($entry->origin, SourceEntry::CITED_ORIGINS, true)) {
            return null;
        }

        return [
            'label' => 'نشانی در ' . implode('، ', array_filter([$entry->sourceName(), $entry->editionLabel() ? 'چاپ ' . $entry->editionLabel() : null])),
            // displayLabel: «نشانی در :name» or «نشانی در :name، چاپ :edition»
            'label_args' => ['name' => $entry->sourceName(), 'edition' => $entry->editionLabel() ?: null],
            'input' => 'catalog_page',
            'entry_id' => $entry->id,
            'can_be_absent' => true,
        ];
    }

    /** One typed note of a copy, «note_{id}», and a new note of a type, «note_new_{type}» (steps 14.264, 14.269). */
    public const NOTE_PREFIX = 'note_';

    public const NEW_NOTE_PREFIX = 'note_new_';

    /** The type of one note, «note_type_{id}» (step 14.269) */
    public const NOTE_TYPE_PREFIX = 'note_type_';

    /** Whether one note is the author's, «note_author_{id}» (step 14.689) */
    public const NOTE_AUTHOR_PREFIX = 'note_author_';

    /** What the form calls a new note of a type, where «افزودن» and the type's short label do not say it */
    // @i18n
    public const NEW_NOTE_LABELS = ['acquisition' => 'افزودن ورود به کتابخانه', 'annex' => 'افزودن یادداشت افزوده‌ها', 'cataloguer' => 'افزودن یادداشت فهرست‌نگار',
        'contents' => 'افزودن یادداشت محتوا', 'codicology' => 'افزودن یادداشت نسخه‌شناسی', 'transcription' => 'افزودن یادداشت کتابت'];

    /** «افزودن مهر»; a note of no type («other») is not added, a type is always chosen */
    public static function newNoteLabel(string $type): ?string
    {
        return $type === 'other' || ! isset(ManuscriptNote::TYPES[$type]) ? null : (self::NEW_NOTE_LABELS[$type] ?? 'افزودن ' . ManuscriptNote::TYPES[$type]);
    }

    /** «افزودن مهر» as a reader of the page's language is shown it: the same sentence as newNoteLabel, translated */
    public static function newNoteLabelText(string $type): ?string
    {
        if ($type === 'other' || ! isset(ManuscriptNote::TYPES[$type])) {
            return null;
        }

        return isset(self::NEW_NOTE_LABELS[$type]) ? __(self::NEW_NOTE_LABELS[$type]) : __('افزودن :type', ['type' => __(ManuscriptNote::TYPES[$type])]);
    }

    /**
     * The field of one note of a copy: its text, which an emptied value removes; or of a note to add, by its type.
     */
    public static function noteField(string $name, ?ManuscriptNote $note = null): ?array
    {
        if (str_starts_with($name, self::NEW_NOTE_PREFIX)) {
            $type = substr($name, strlen(self::NEW_NOTE_PREFIX));

            return ($label = self::newNoteLabel($type)) ? ['label' => $label, 'input' => 'textarea', 'new_note_type' => $type, 'required' => true] : null;
        }
        if (str_starts_with($name, self::NOTE_TYPE_PREFIX)) {
            $note ??= ctype_digit($id = substr($name, strlen(self::NOTE_TYPE_PREFIX))) ? ManuscriptNote::find((int) $id) : null;

            // one of the types, by its label; «other» only where the note has it
            // @i18n label_key
            return $note ? ['label' => 'نوع یادداشت «' . \Illuminate\Support\Str::limit($note->text, 40) . '»', 'label_key' => 'نوع یادداشت «:text»', 'label_args' => ['text' => \Illuminate\Support\Str::limit($note->text, 40)], 'input' => 'choice',
                'options' => array_values(array_diff_key(ManuscriptNote::TYPES, $note->type === 'other' ? [] : ['other' => 1])), 'note_type_of' => $note->id, 'required' => true] : null;
        }
        if (str_starts_with($name, self::NOTE_AUTHOR_PREFIX)) {
            $note ??= ctype_digit($id = substr($name, strlen(self::NOTE_AUTHOR_PREFIX))) ? ManuscriptNote::find((int) $id) : null;

            // @i18n label_key
            return $note ? ['label' => 'یادداشت «' . \Illuminate\Support\Str::limit($note->text, 40) . '» از مؤلف است', 'label_key' => 'یادداشت «:text» از مؤلف است', 'label_args' => ['text' => \Illuminate\Support\Str::limit($note->text, 40)], 'input' => 'boolean', 'note_author_of' => $note->id] : null;
        }
        if (! $note && preg_match('/^' . self::NOTE_PREFIX . '(\d+)$/', $name, $m)) {
            $note = ManuscriptNote::find((int) $m[1]);
        }

        // @i18n label_key
        return $note ? ['label' => 'یادداشت ' . (ManuscriptNote::TYPES[$note->type] ?? $note->type), 'label_key' => 'یادداشت :type', 'label_args' => ['type' => ManuscriptNote::TYPES[$note->type] ?? $note->type], 'label_translate' => ['type'], 'input' => 'textarea', 'note_id' => $note->id] : null;
    }

    public const COLLECTION_PREFIX = 'collection_';

    /**
     * The fields of a copy's «مجموعه» (backlog item 163, step 14.330), named collection_{column} on the copy: the
     * suggestion is made on a treatise's page and the approved value is written to the collection's record as an
     * editor's (SuggestionApplier::applyCollection), which the derivation from the treatises then leaves alone.
     *
     * @i18n label
     */
    public const COLLECTION_FIELDS = [
        'binding' => ['label' => 'جلد مجموعه', 'input' => 'textarea'],
        'dimensions' => ['label' => 'اندازۀ مجموعه', 'input' => 'text'],
        // the leaves of the whole volume, which no treatise's entry gives: a library's catalogue or an editor does (step 14.331)
        'folios' => ['label' => 'شمار برگ کل مجموعه', 'input' => 'integer'],
        'paper' => ['label' => 'کاغذ مجموعه', 'input' => 'textarea'],
        'script_names' => ['label' => 'نوع خط مجموعه (خط همۀ رساله‌هایی که خودشان خطی ندارند)', 'input' => 'text', 'vocab' => 'scripts'],
        'lines' => ['label' => 'تعداد سطر مجموعه (سطر همۀ رساله‌هایی که خودشان شماری ندارند)', 'input' => 'integer'],
    ];

    /** «collection_binding»: a field of the collection the copy is a treatise of. */
    public static function collectionField(string $name): ?array
    {
        $column = str_starts_with($name, self::COLLECTION_PREFIX) ? substr($name, strlen(self::COLLECTION_PREFIX)) : null;

        return isset(self::COLLECTION_FIELDS[$column]) ? self::COLLECTION_FIELDS[$column] + ['collection' => $column] : null;
    }

    public const BIBLIOGRAPHY_PAGE_PREFIX = 'bibliography_page_';

    /** The address field of one page a work's bibliography cites, by the viewer detail of that page. */
    public static function bibliographyPageName(array $viewer): string
    {
        return self::BIBLIOGRAPHY_PAGE_PREFIX . "{$viewer['catalog']}_{$viewer['volume']}_{$viewer['page']}";
    }

    /** «bibliography_page_dharia_25_101»: page 101 of volume 25 of al-Dharia, as cited in the work's bibliography. */
    public static function bibliographyPageField(string $name): ?array
    {
        if (! preg_match('/^' . self::BIBLIOGRAPHY_PAGE_PREFIX . '([a-z0-9-]+)_(\d+)_(\d+)$/', $name, $m)) {
            return null;
        }
        $source = collect(config('bibliography.sources', []))->first(fn ($src) => ($src['viewer']['catalog'] ?? null) === $m[1]);
        // a source whose citations a page map places (Sezgin, step 14.527) has no such field: the image's page is not
        // the cited one, so a new address could not be written back into the citation (rewriteCitation)
        if (! $source || isset($source['viewer']['map'])) {
            return null;
        }

        // @i18n label_key
        return [
            'label' => 'نشانی در ' . $source['viewer']['name'],
            'label_key' => 'نشانی در :name',
            'label_args' => ['name' => $source['viewer']['name']],
            'input' => 'catalog_page',
            'bibliography' => ['catalog' => $m[1], 'volume' => (int) $m[2], 'page' => (int) $m[3]],
            'unit' => $source['unit'] ?? 'ص',
        ];
    }

    /** «ج 2، ص 7، ردیف 3» read back into numbers; null when the volume or the page is missing. */
    public static function parseCatalogPage(?string $value): ?array
    {
        $value = strtr((string) $value, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        $read = fn (string $key) => preg_match('/(?:' . $key . ')\s*\.?\s*:?\s*(\d+)/u', $value, $m) ? (int) $m[1] : null;
        // the number the source gives at that place: a copy's row under its work in Fankha («ردیف»), an entry's printed
        // number in another source («ش»), step 14.405
        $parsed = ['volume' => $read('ج'), 'page' => $read('ص|ستون'), 'row' => $read('ردیف|شمارۀ|شماره|ش')];

        return $parsed['volume'] && $parsed['page'] ? $parsed : null;
    }

    public static function formatCatalogPage(?int $volume, ?int $page, ?int $row = null, string $unit = 'ص', string $number = 'ردیف'): ?string
    {
        if (! $volume || ! $page) {
            return null;
        }

        return \App\Support\Fa::digits("ج {$volume}، {$unit} {$page}" . ($row ? "، {$number} {$row}" : ''));
    }

    /**
     * The rows that the fields of a source's volumes and parts read, in one query for each table: [class => [id => row]].
     * For a page that prints them all; the Azhar catalogue's 28 volumes took 56 queries (step 14.920).
     */
    public static function childRows(array $fields): array
    {
        $ids = [];
        foreach ($fields as $field) {
            if (isset($field['child'])) {
                $ids[$field['child']['class']][$field['child']['id']] = $field['child']['id'];
            }
        }

        return array_map(fn (string $class) => $class::whereKey(array_values($ids[$class]))->get()->keyBy('id')->all(), array_combine(array_keys($ids), array_keys($ids)));
    }

    /**
     * The field's current value as plain text, for the suggestion form and the reviewer's comparison. $childRows, from
     * childRows(), spares a query for each volume and part of a source.
     */
    public static function currentValue(Model $record, array $field, array $childRows = []): ?string
    {
        $name = $field['name'];

        if (isset($field['alt_title'])) {
            return self::altTitleItem($record, $field)['title'] ?? null;
        }
        if (isset($field['alias'])) {
            return self::aliasItem($record, $field)['name'] ?? null;
        }
        if (isset($field['quote_item'])) {
            return self::quoteItem($record, $field)['text'] ?? null;
        }
        if (isset($field['work_excerpt_id'])) {
            return \App\Models\TextExcerpt::find($field['work_excerpt_id'])?->text;
        }
        if (! empty($field['links'])) {
            return \App\Support\ExternalLinks::toLines($record);
        }
        // a cataloger's sources, one to a line with a link after «|», as the panel's form writes them (step 14.689)
        if (! empty($field['cataloger_sources'])) {
            return \App\Http\Controllers\Admin\CatalogerController::sourcesText(self::metaList($record, 'sources')) ?: null;
        }
        if (isset($field['child'])) {
            // a part's pages are two numbers, read as one range (step 14.689)
            if ($field['child']['column'] === 'pages') {
                $row = $childRows[$field['child']['class']][$field['child']['id']] ?? $field['child']['class']::find($field['child']['id']);

                return $row?->page_first ? \App\Support\Fa::digits($row->page_last && $row->page_last !== $row->page_first ? "{$row->page_first}–{$row->page_last}" : (string) $row->page_first) : null;
            }
            $row = $childRows[$field['child']['class']][$field['child']['id']] ?? null;
            $value = $row ? $row->{$field['child']['column']} : $field['child']['class']::whereKey($field['child']['id'])->value($field['child']['column']);

            return $value === null || $value === '' ? null : (string) $value;
        }
        if (isset($field['note_author_of'])) {
            return ($note = ManuscriptNote::find($field['note_author_of'])) ? ($note->by_author ? 'بله' : 'خیر') : null;
        }
        if (isset($field['note_type_of'])) {
            return ManuscriptNote::TYPES[ManuscriptNote::find($field['note_type_of'])?->type] ?? null;
        }
        // a value stored as its key is shown by its label (step 14.497)
        if (isset($field['codes'])) {
            $value = $record->{$name};
            // ...each of several, joined (step 14.707)
            if (is_array($value)) {
                return $value ? implode('، ', array_map(fn ($code) => $field['codes'][$code] ?? (string) $code, $value)) : null;
            }

            return $value === null || $value === '' ? null : ($field['codes'][$value] ?? (string) $value);
        }
        if (isset($field['note_id']) || isset($field['new_note_type'])) {
            return isset($field['note_id']) ? ManuscriptNote::find($field['note_id'])?->text : null;
        }
        if (isset($field['collection'])) {
            $value = $record instanceof Manuscript ? $record->boundCollection()?->{$field['collection']} : null;

            return $value === null || $value === '' ? null : (string) $value;
        }

        // one key of a JSON column: a person's id in an authority file (step 14.689)
        if (isset($field['json_key'])) {
            $value = trim((string) (((array) $record->{$field['json_key'][0]})[$field['json_key'][1]] ?? ''));

            return $value === '' ? null : $value;
        }

        // «2–7», «34پ–43ر»: both ends of the copy's place in its volume are one field
        if (! empty($field['leaf_range'])) {
            return $record->range_from === null ? null : ($record->range_from === $record->range_to ? $record->range_from : $record->range_from . '–' . $record->range_to);
        }

        $value = match ($field['input']) {
            'boolean' => $record->{$name} ? 'بله' : 'خیر',
            // a copy's incipits or explicits are its rows (step 14.544)
            'quote' => implode("\n\n", array_column(self::quoteList($record, $name), 'text')) ?: $record->{$name},
            'list' => implode("\n", self::listItems($record, $field)),
            'catalog_page' => match (true) {
                isset($field['entry_id']) => (fn ($e) => $e ? self::formatCatalogPage($e->volumeNumber(), $e->page_start, $e->entry_number, $field['unit'] ?? 'ص', 'ش') : null)(SourceEntry::find($field['entry_id'])),
                isset($field['bibliography']) => self::formatCatalogPage($field['bibliography']['volume'], $field['bibliography']['page'], null, $field['unit']),
                // the place is the record's Fankha entry's (step 14.399, backlog item 170); a copy's row is its entry_number
                default => (function () use ($record, $field) {
                    $held = \App\Sources\RecordEntries::fankhaOf($record);
                    $of = fn (string $column) => $held[$column === 'sequence_number' ? 'entry_number' : $column] ?? null;

                    return self::formatCatalogPage($of($field['columns'][0]), $of($field['columns'][1]), isset($field['columns'][2]) ? $of($field['columns'][2]) : null);
                })(),
            },
            // a copy whose scribe is only linked has no name text of its own: the linked person's name stands
            'person' => $record->{$name} ?: Person::find($record->{$field['id_column']})?->name,
            default => $record->{$name},
        };

        // An autograph copy: its scribe is the author, as the record page says
        if ($field['input'] === 'person' && ! empty($field['autograph_column']) && $record->{$field['autograph_column']}) {
            return 'دستخط مؤلف' . ($value ? " ({$value})" : '');
        }

        // «بی‌کاتب» / «بی‌تاریخ»: the catalog states the copy has none
        if (($value === null || $value === '') && ! empty($field['bit_column']) && $record->{$field['bit_column']}) {
            return $field['bit_label'];
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** @return string[] */
    public static function listItems(Model $record, array $field): array
    {
        // a work's bibliography is its entries' (step 14.399, backlog item 170)
        $items = isset($field['meta_key']) ? self::metaList($record, $field['meta_key'])
            : ($record instanceof \App\Models\Work && $field['name'] === 'bibliography' ? \App\Sources\RecordEntries::bibliographyOf($record) : (array) ($record->{$field['name']} ?? []));
        if (isset($field['item_key'])) {
            $items = array_map(fn ($item) => is_array($item) ? ($item[$field['item_key']] ?? '') : (string) $item, $items);
        }

        $one = ! empty($field['one_line_items']);

        return array_values(array_filter(array_map(fn ($item) => is_scalar($item) ? ($one ? trim(preg_replace('/\s*\R\s*/u', ' ', (string) $item)) : trim((string) $item)) : '', $items), 'strlen'));
    }

    private static function metaList(Model $record, string $key): array
    {
        $list = $record->metadata[$key] ?? [];
        // a copy's residual notes may be stored as one string
        $list = is_string($list) ? [$list] : $list;

        return is_array($list) ? array_values(array_filter($list)) : [];
    }

    private static function manuscriptFields(): array
    {
        // @i18n label, bit_label
        $fields = [
            'scribe_name' => ['label' => 'کاتب', 'input' => 'person', 'id_column' => 'scribe_id', 'role' => 'scribe', 'bit_column' => 'is_bika', 'bit_label' => 'بی‌کاتب', 'autograph_column' => 'is_autograph'],
            'copy_date_raw' => ['label' => 'تاریخ کتابت', 'input' => 'hijri_date', 'year_column' => 'copy_date_hijri_year', 'bit_column' => 'is_bita', 'bit_label' => 'بی‌تاریخ'],
            // the level of doubt of the date, the scribe and the place, where no hedge word in the text says it; once
            // approved, no batch command takes it back (ProtectedColumns; backlog item 18, step 14.773)
            'copy_date_certainty' => ['label' => 'تردید در تاریخ کتابت'] + \App\Support\Certainty::field(),
            'scribe_certainty' => ['label' => 'تردید در کاتب'] + \App\Support\Certainty::field(),
            'copy_place_certainty' => ['label' => 'تردید در محل کتابت'] + \App\Support\Certainty::field(),
            // what the catalogue says beside the date («در حیات مؤلف»); only on a copy that has one (step 14.689)
            'copy_date_note' => ['label' => 'یادداشت تاریخ کتابت', 'input' => 'text'],
            'copy_place' => ['label' => 'محل کتابت', 'input' => 'text'],
            'commissioned_by' => ['label' => 'سفارش‌دهندۀ کتابت', 'input' => 'text'],
            'shelfmark' => ['label' => 'شمارۀ نسخه', 'input' => 'text'],
            // what a photograph or film is a copy of; only on such a copy or one whose text names it (step 14.923)
            'original_note' => ['label' => 'نسخۀ مادر (اصلِ عکس یا میکروفیلم)', 'input' => 'text'],
            // the numbers the copy has besides its own, one to a line; only on a copy that has one (step 14.689)
            'other_shelfmarks' => ['label' => 'شماره‌های دیگر نسخه', 'input' => 'list', 'meta_key' => 'other_shelfmarks', 'item_key' => 'shelfmark'],
            // chosen from the site's scripts, or a new one proposed (step 14.682, Vocabularies); approval relinks the copy
            'script_names' => ['label' => 'نوع خط', 'input' => 'text', 'vocab' => 'scripts'],
            'script_style' => ['label' => 'کیفیت خط', 'input' => 'text'],
            'folios' => ['label' => 'تعداد برگ', 'input' => 'integer'],
            // the page count and the copy's place in its volume, which only the Fankha text filled (step 14.244)
            'pages' => ['label' => 'تعداد صفحه', 'input' => 'integer'],
            'range_from' => ['label' => 'جای نسخه در مجموعه (برگ یا صفحه؛ مثلاً ۲–۷ یا ۳۴پ–۴۳ر)', 'input' => 'text', 'leaf_range' => true],
            // a count set here takes the catalogue's wording away, which the page shows before the count (step 14.689)
            'lines' => ['label' => 'تعداد سطر', 'input' => 'integer', 'clears' => ['lines_raw']],
            // the catalogue's wording of the lines, which the page shows; the count follows its first number
            'lines_raw' => ['label' => 'شمار سطر به نوشتۀ فهرست (مثلاً «۱۸ و ۲۱ سطر»)', 'input' => 'text', 'first_number_to' => 'lines'],
            'dimensions' => ['label' => 'ابعاد', 'input' => 'text'],
            'paper' => ['label' => 'کاغذ', 'input' => 'textarea'],
            'binding' => ['label' => 'جلد', 'input' => 'textarea'],
            'incipit_text' => ['label' => 'آغاز نسخه', 'input' => 'quote'],
            'explicit_text' => ['label' => 'انجام نسخه', 'input' => 'quote'],
            'ownership_and_seals' => ['label' => 'مهرها، تملک‌ها و وقف‌نامه‌ها', 'input' => 'list', 'meta_key' => 'ownership_and_seals'],
            // the old lists of notes: one note to a line, so a note's own line breaks become spaces in the form (step 14.683)
            'editorial_notes' => ['label' => 'یادداشت‌های فهرست‌نگار', 'input' => 'list', 'meta_key' => 'editorial_notes', 'one_line_items' => true],
            'residual_notes' => ['label' => 'فوائد و رسائل مندرج در نسخه', 'input' => 'list', 'meta_key' => 'residual_notes', 'one_line_items' => true],
            // Where the copy stands in Fankha; the library catalogues get source_entry_{id} fields
            'fankha_page' => ['label' => 'نشانی در فنخا', 'input' => 'catalog_page', 'columns' => ['volume_number', 'page_start', 'sequence_number'], 'with_row' => true],
        ];

        foreach (self::FLAG_LABELS as $name => $label) {
            $fields[$name] = ['label' => $label, 'input' => 'boolean'];
        }

        return $fields;
    }

    private static function workFields(): array
    {
        // @i18n label
        return [
            // the title is corrected with its transliteration, in one suggestion (step 14.286)
            'primary_title' => ['label' => 'عنوان اثر', 'input' => 'text', 'mirror' => ['clean_title'], 'required' => true,
                'pair' => ['label' => 'آوانگاری عنوان', 'column' => 'transliteration']],
            'alternative_titles' => ['label' => 'عناوین دیگر', 'input' => 'list', 'item_key' => 'title'],
            'transliteration' => ['label' => 'آوانگاری عنوان', 'input' => 'text'],
            'author_name' => ['label' => 'پدیدآور', 'input' => 'person', 'id_column' => 'author_id', 'role' => 'author'],
            'composition_date_raw' => ['label' => 'تاریخ تألیف', 'input' => 'hijri_date', 'year_column' => 'composition_year_hijri'],
            // the level of doubt of the date (backlog item 18, step 14.773)
            'composition_date_certainty' => ['label' => 'تردید در تاریخ تألیف'] + \App\Support\Certainty::field(),
            'composition_place' => ['label' => 'محل تألیف', 'input' => 'text'],
            // the wording and the links to the site's subjects and languages change together (step 14.415, WorkTerms)
            // ...chosen from the site's lists, or a new one proposed (step 14.682, Vocabularies)
            'subject_summary' => ['label' => 'موضوع', 'input' => 'text', 'terms' => true, 'vocab' => 'subjects'],
            'language_summary' => ['label' => 'زبان', 'input' => 'text', 'terms' => true, 'vocab' => 'languages'],
            // one of the forms, chosen by its label and stored as its key; «این فیلد خالی شود» takes it away (step 14.497)
            // ...or several of them, for a work that is more than one (a treatise half in verse; step 14.707)
            'work_form' => ['label' => 'قالب', 'input' => 'choices', 'options' => array_values(\App\Support\SearchFilters::WORK_FORMS),
                'codes' => \App\Support\SearchFilters::WORK_FORMS],
            'dedication' => ['label' => 'اهدا / به درخواست', 'input' => 'text'],
            'description' => ['label' => 'معرفی اثر', 'input' => 'textarea'],
            'incipit_text' => ['label' => 'آغاز اثر', 'input' => 'textarea'],
            'explicit_text' => ['label' => 'انجام اثر', 'input' => 'textarea'],
            'print_info' => ['label' => 'چاپ‌ها و سوابق اثر', 'input' => 'textarea'],
            // one to a line, what it is and then its address (step 14.834)
            'links' => ['label' => 'چاپ‌های برخط اثر', 'input' => 'textarea', 'links' => true],
            'bibliography' => ['label' => 'مآخذ کتاب‌شناسی', 'input' => 'list'],
            // Where the work's entry starts in Fankha (page_end moves with it); each cited bibliography page gets a
            // bibliography_page_{catalog}_{volume}_{page} field
            'fankha_page' => ['label' => 'نشانی در فنخا', 'input' => 'catalog_page', 'columns' => ['volume_number', 'page_start'], 'end_column' => 'page_end'],
        ];
    }

    private static function personFields(): array
    {
        // @i18n label
        return [
            'name' => ['label' => 'نام', 'input' => 'text', 'required' => true],
            'aliases' => ['label' => 'شهرت‌ها و القاب', 'input' => 'list'],
            'transliteration' => ['label' => 'آوانگاری نام', 'input' => 'text'],
            'century_hijri' => ['label' => 'سده (قمری)', 'input' => 'integer', 'min' => 1, 'max' => 15],
            // the first century of a life in two centuries, for a person of no birth year (step 14.247)
            'century_from' => ['label' => 'نخستین سدۀ زندگی (قمری؛ برای کسی که در دو سده زیسته و سال تولدش دانسته نیست، مثلاً ۹ برای «سده‌های ۹ و ۱۰»)', 'input' => 'integer', 'min' => 1, 'max' => 15, 'century_from' => true],
            'birth_year_hijri' => ['label' => 'سال تولد (قمری)', 'input' => 'integer', 'min' => 1, 'max' => HijriYear::MAX],
            'death_year_hijri' => ['label' => 'سال وفات (قمری)', 'input' => 'integer', 'min' => 1, 'max' => HijriYear::MAX],
            'death_year_gregorian' => ['label' => 'سال وفات (میلادی)', 'input' => 'integer', 'min' => 500, 'max' => 2100],
            // the catalogue's wording of the life, which the death year and range are read from (step 14.245)
            'life_dates_raw' => ['label' => 'تاریخ زندگی به شیوۀ فهرست (مثلاً «۸۱۷ - ۸۹۸ قمری»، «- ۹۴۰ ؟ قمری»، «قرن ۱۰»، یا سالی که زنده بوده: «۹۳۰ قمری»)', 'input' => 'text', 'life_dates' => true],
            'bio_notes' => ['label' => 'زندگی‌نامۀ کوتاه', 'input' => 'textarea'],
            // misspelt forms of the name some sources have, one to a line (backlog item 90; step 14.689)
            'wrong_names' => ['label' => 'صورت‌های نادرست نام در منابع', 'input' => 'list'],
            // the person's id in each authority file (Person::AUTHORITIES), a key of authority_ids (step 14.689)
            'authority_viaf' => ['label' => 'شناسۀ VIAF', 'input' => 'text', 'json_key' => ['authority_ids', 'viaf']],
            'authority_wikidata' => ['label' => 'شناسۀ Wikidata', 'input' => 'text', 'json_key' => ['authority_ids', 'wikidata']],
            'authority_lc' => ['label' => 'شناسۀ LC', 'input' => 'text', 'json_key' => ['authority_ids', 'lc']],
        ];
    }

    // The name is left out: it goes through the relation «renamed», which keeps the former name. The city is copied onto
    // every manuscript and the search index, and SuggestionApplier carries it there (step 14.689)
    private static function libraryFields(): array
    {
        // @i18n label
        return [
            'full_name' => ['label' => 'نام کامل', 'input' => 'text'],
            // a city and a country are vocabulary words: a page of another language shows and takes them in its own (Vocab::word);
            // the form offers the ones the site's libraries have to choose from (Vocabularies::PICKS, step 14.710)
            'city' => ['label' => 'شهر کتابخانه', 'input' => 'text', 'required' => true, 'vocab_term' => true, 'pick' => 'cities'],
            // the other names the library is known by, one to a line (step 14.689)
            'aliases' => ['label' => 'نام‌های دیگر کتابخانه', 'input' => 'list'],
            'country' => ['label' => 'کشور', 'input' => 'text', 'vocab_term' => true, 'pick' => 'countries'],
            'description' => ['label' => 'معرفی کتابخانه', 'input' => 'textarea'],
            // its website and digital copies, one to a line as «label: url» (step 14.689, ExternalLinks::fromLines)
            'links' => ['label' => 'پیوندهای کتابخانه', 'input' => 'textarea', 'links' => true],
        ];
    }

    /** A source's own columns (step 14.52); the catalogers of each volume are linked records, suggested in general. */
    private static function sourceFields(): array
    {
        // @i18n label
        return [
            'title' => ['label' => 'عنوان منبع', 'input' => 'text', 'required' => true],
            'short_name' => ['label' => 'نام کوتاه منبع', 'input' => 'text'],
            // «چاپ ۱۳۸۸», «ویراست دوم» (step 14.689)
            'edition_label' => ['label' => 'برچسب چاپ', 'input' => 'text'],
            'compiler' => ['label' => 'پدیدآورنده (مؤلف یا فهرست‌نگار)', 'input' => 'text'],
            'publication_place' => ['label' => 'محل نشر', 'input' => 'text'],
            'publisher' => ['label' => 'ناشر', 'input' => 'text'],
            'publication_year' => ['label' => 'سال نشر', 'input' => 'text'],
            'description' => ['label' => 'معرفی منبع', 'input' => 'textarea'],
            'links' => ['label' => 'پیوندهای منبع', 'input' => 'textarea', 'links' => true],
        ];
    }

    /**
     * A subject's own columns (step 14.689, backlog item 193). On a page of another language the name is its form there
     * (LocalForms); on the Persian page it is the subject's name itself, which the works' wording of their subjects does
     * not follow (WorkTerms), as with a rename in the panel.
     */
    private static function subjectFields(): array
    {
        // @i18n label
        return [
            'name' => ['label' => 'نام موضوع', 'input' => 'text', 'required' => true],
            'description' => ['label' => 'توضیح موضوع', 'input' => 'textarea'],
        ];
    }

    /**
     * A cataloger's page (step 14.689, backlog item 193): the columns and the profile in metadata that the panel's form
     * edits (Admin\CatalogerController), but the picture and the link to a person.
     */
    private static function catalogerFields(): array
    {
        // @i18n label
        return [
            'name' => ['label' => 'نام فهرست‌نگار', 'input' => 'text', 'required' => true],
            'birth_year_solar' => ['label' => 'سال تولد (شمسی)', 'input' => 'integer', 'min' => 1, 'max' => 1500],
            'death_year_solar' => ['label' => 'سال وفات (شمسی)', 'input' => 'integer', 'min' => 1, 'max' => 1500],
            'birth_year_hijri' => ['label' => 'سال تولد (قمری)', 'input' => 'integer', 'min' => 1, 'max' => HijriYear::MAX],
            'death_year_hijri' => ['label' => 'سال وفات (قمری)', 'input' => 'integer', 'min' => 1, 'max' => HijriYear::MAX],
            // keys of metadata (CatalogerController::TEXT_META)
            'specialty' => ['label' => 'تخصص', 'input' => 'text', 'json_key' => ['metadata', 'specialty']],
            'birth_place' => ['label' => 'زادگاه', 'input' => 'text', 'json_key' => ['metadata', 'birth_place']],
            'death_place' => ['label' => 'محل درگذشت', 'input' => 'text', 'json_key' => ['metadata', 'death_place']],
            'resting_place' => ['label' => 'آرامگاه', 'input' => 'text', 'json_key' => ['metadata', 'resting_place']],
            'bio' => ['label' => 'زندگی‌نامه و کارنامه', 'input' => 'textarea'],
            'sources' => ['label' => 'منابع زندگی‌نامه (هر منبع در یک سطر؛ پیوند پس از «|»)', 'input' => 'list', 'meta_key' => 'sources', 'cataloger_sources' => true],
            'institutions' => ['label' => 'نهادهای محل خدمت', 'input' => 'list', 'meta_key' => 'institutions'],
            'major_catalogs' => ['label' => 'فهرست‌های شاخص', 'input' => 'list', 'meta_key' => 'major_catalogs'],
            'links' => ['label' => 'پیوندهای فهرست‌نگار', 'input' => 'textarea', 'links' => true],
        ];
    }
}
