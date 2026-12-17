<?php

namespace App\Suggestions;

/**
 * The choices of «مشارکت در این صفحه» (step 14.603): one window asks what the reader wants to say, and each answer
 * opens only its own form. Two choices lead it, fixing a value (the ✎ of the fields) and adding a note or a source;
 * then come the record's relations (SuggestionRegistry::RELATIONS) as short cards, and «چیز دیگری», the free text.
 *
 * A card may hold more than one relation of the registry: «دربارۀ کاتب» holds «the scribe is a recorded person» and
 * «another scribe took part»; the form then asks which, with each relation's line here. A relation no card names still
 * gets a card of its own, under the registry's label, so that a new relation is never left out of the window.
 */
class ContributeChoices
{
    /**
     * The cards of a record type's relations, in order.
     *
     * @return list<array{key: string, icon: string, title: string, example: string, relations: list<array{key: string, label: string}>}>
     */
    public static function cards(string $type): array
    {
        $type = SuggestionRegistry::typeKey($type) ?? $type;
        // a relation sent from one row of the page (from_row) has no card
        $offered = array_column(array_filter(SuggestionRegistry::relationChoices($type), fn ($r) => empty($r['from_row'])), 'label', 'key');
        $cards = [];
        foreach (self::defined($type) as $card) {
            $relations = [];
            foreach ($card['relations'] as $key => $line) {
                if (isset($offered[$key])) {
                    $relations[] = ['key' => $key, 'label' => $line ?? __($offered[$key])];
                    unset($offered[$key]);
                }
            }
            if ($relations) {
                $cards[] = ['key' => $relations[0]['key'], 'relations' => $relations] + $card;
            }
        }
        foreach ($offered as $key => $label) {
            // the registry's label is Persian (it is stored); the card shows it in the page's language
            $label = __($label);
            $cards[] = ['key' => $key, 'icon' => 'more', 'title' => $label, 'example' => '', 'relations' => [['key' => $key, 'label' => $label]]];
        }

        return array_map(fn ($card) => array_intersect_key($card, array_flip(['key', 'icon', 'title', 'example', 'relations'])), $cards);
    }

    /** The heading over a record's relation cards. */
    public static function heading(string $type): string
    {
        return match (SuggestionRegistry::typeKey($type) ?? $type) {
            'manuscript' => __('دربارۀ کل این نسخه'),
            'work' => __('دربارۀ کل این اثر'),
            'person' => __('دربارۀ کل این شخص'),
            'library' => __('دربارۀ کل این کتابخانه'),
            'source' => __('دربارۀ کل این فهرست'),
            'subject' => __('دربارۀ کل این موضوع'),
            'cataloger' => __('دربارۀ کل این فهرست‌نگار'),
            default => __('دربارۀ کل این صفحه'),
        };
    }

    /** The line under «چیزی می‌دانم که در صفحه نیست»: what a note of this record may be (NoteTypes::BY_RECORD). */
    public static function noteExample(string $type): string
    {
        return match (SuggestionRegistry::typeKey($type) ?? $type) {
            'manuscript' => __('تصویر، چاپ، پژوهش، فهرست دیگر یا نکته‌ای از خود نسخه'),
            'work' => __('چاپ، پژوهش، فهرست دیگر یا نکته‌ای پژوهشی'),
            'person' => __('تصویر، پژوهش یا نکته‌ای پژوهشی'),
            default => __('پیوند پایگاه برخط، پژوهش یا نکته‌ای پژوهشی'),
        };
    }

    /**
     * The cards as written for each record type. `relations`: the registry's keys, each with the line the form shows
     * when the card holds more than one (null: the card holds one, and the registry's label is enough).
     */
    private static function defined(string $type): array
    {
        return match ($type) {
            'manuscript' => [
                ['icon' => 'same', 'title' => __('در فهارس دو بار آمده است'), 'example' => __('همین نسخه صفحۀ دیگری هم در فهارس دارد'), 'relations' => ['duplicate' => null]],
                ['icon' => 'pen', 'title' => __('دربارۀ کاتب'), 'example' => __('کاتب در فهارس صفحه دارد، یا کاتب دیگری هم بوده است'), 'relations' => [
                    'scribe_is' => __('کاتب همان کسی است که در فهارس صفحه دارد'),
                    'scribe_also' => __('کاتب دیگری هم در کتابت سهم داشته است'),
                ]],
                ['icon' => 'person', 'title' => __('شخص دیگری با آن پیوند دارد'), 'example' => __('مالک، واقف، مصحح، محشی، مذهّب…'), 'relations' => [
                    'person_role' => __('شخصی را باید افزود'),
                    'person_role_removed' => __('یکی از اشخاص کنونی نادرست است و باید حذف شود'),
                ]],
                ['icon' => 'book', 'title' => __('از اثر دیگری است'), 'example' => __('زیر اثر نادرستی آمده است'), 'relations' => ['move_to_work' => null]],
                ['icon' => 'link', 'title' => __('با نسخۀ دیگری پیوند دارد'), 'example' => __('از روی آن نوشته شده، با آن مقابله شده، مجلد دیگر یا عکس آن است'), 'relations' => [
                    'manuscript_relation' => __('رابطه‌ای را باید افزود'),
                    'manuscript_relation_removed' => __('یکی از رابطه‌های کنونی نادرست است و باید حذف شود'),
                ]],
                ['icon' => 'place', 'title' => __('جا یا شماره‌اش عوض شده است'), 'example' => __('به کتابخانۀ دیگری رفته یا شمارۀ تازه گرفته است'), 'relations' => ['relocated' => null]],
                ['icon' => 'remove', 'title' => __('این صفحه اصلاً نسخه نیست'), 'example' => __('مثلاً توضیحی که به‌اشتباه نسخه‌ای جدا ثبت شده است'), 'relations' => ['redundant' => null]],
            ],
            'work' => [
                ['icon' => 'same', 'title' => __('در فهارس دو بار آمده است'), 'example' => __('همین اثر صفحۀ دیگری هم در فهارس دارد'), 'relations' => ['duplicate' => null]],
                ['icon' => 'pen', 'title' => __('دربارۀ پدیدآور'), 'example' => __('پدیدآور کس دیگری است، یا پدیدآور دیگری هم دارد'), 'relations' => [
                    'author_is' => __('پدیدآور کس دیگری است و انتساب کنونی نادرست است'),
                    'author_also' => __('پدیدآور دیگری هم دارد'),
                ]],
                ['icon' => 'person', 'title' => __('شخص دیگری با آن پیوند دارد'), 'example' => __('مترجم، تقدیم‌شده به، سفارش‌دهنده، مصحح…'), 'relations' => [
                    'person_role' => __('شخصی را باید افزود'),
                    'person_role_removed' => __('یکی از اشخاص کنونی نادرست است و باید حذف شود'),
                ]],
                ['icon' => 'link', 'title' => __('با اثر دیگری پیوند دارد'), 'example' => __('شرح، حاشیه، ترجمه، تلخیص یا ردیۀ اثری دیگر است'), 'relations' => [
                    'work_relation' => __('آن اثر در فهارس صفحه دارد'),
                    'work_relation_text' => __('آن اثر در فهارس صفحه‌ای ندارد'),
                    'work_relation_removed' => __('یکی از رابطه‌های کنونی نادرست است و باید حذف شود'),
                ]],
                ['icon' => 'split', 'title' => __('دو اثر در یک صفحه آمیخته‌اند'), 'example' => __('برخی نسخه‌های این صفحه از اثر دیگری‌اند'), 'relations' => ['conflated' => null]],
                ['icon' => 'remove', 'title' => __('این صفحه اصلاً اثر نیست'), 'example' => __('مثلاً توضیح یا سرعنوانی که به‌اشتباه اثر ثبت شده است'), 'relations' => ['redundant' => null]],
            ],
            'library' => [
                ['icon' => 'same', 'title' => __('با کتابخانۀ دیگری یکی است'), 'example' => __('دو بار ثبت شده، یا در کتابخانۀ دیگری ادغام شده است'), 'relations' => [
                    'duplicate' => __('همین کتابخانه دو بار ثبت شده است'),
                    'merged_into' => __('در کتابخانۀ دیگری ادغام شده و نسخه‌هایش اکنون آنجاست'),
                ]],
                ['icon' => 'rename', 'title' => __('نامش عوض شده است'), 'example' => __('نام تازۀ کتابخانه را بنویسید'), 'relations' => ['renamed' => null]],
            ],
            'source' => [
                ['icon' => 'pen', 'title' => __('دربارۀ فهرست‌نگار'), 'example' => __('فهرست‌نگار کس دیگری است، یا همکار دیگری هم داشته است'), 'relations' => [
                    'cataloger_is' => __('فهرست‌نگار این فهرست یا یکی از جلدهایش کس دیگری است'),
                    'cataloger_also' => __('فهرست‌نگار، همکار یا ناظر دیگری هم داشته است'),
                ]],
            ],
            'person' => [
                ['icon' => 'same', 'title' => __('در فهارس دو بار آمده است'), 'example' => __('همین شخص صفحۀ دیگری هم در فهارس دارد'), 'relations' => ['duplicate' => null]],
                ['icon' => 'rename', 'title' => __('نام یا شهرت دیگری دارد'), 'example' => __('نامی که در منابع یا نسخه‌ها به آن خوانده شده است'), 'relations' => ['alias' => null]],
                ['icon' => 'period', 'title' => __('دوره‌ای از زندگی‌اش'), 'example' => __('اقامت، تحصیل، تدریس، سفر یا منصب'), 'relations' => ['period' => null]],
                ['icon' => 'split', 'title' => __('دو شخص در یک صفحه آمیخته‌اند'), 'example' => __('برخی آثار یا نسخه‌های این صفحه از شخص دیگری‌اند'), 'relations' => ['conflated' => null]],
                ['icon' => 'remove', 'title' => __('این صفحه اصلاً نام شخص نیست'), 'example' => __('مثلاً عنوان یا عبارتی که به‌اشتباه نام شخص ثبت شده است'), 'relations' => ['redundant' => null]],
            ],
            default => [],
        };
    }
}
