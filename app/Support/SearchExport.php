<?php

namespace App\Support;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A list of search results as an Excel or CSV file (backlog item 83, phase 4): Persian headers, a right-to-left
 * sheet, and each record's address on the site, so a researcher can return to it and cite it.
 */
class SearchExport
{
    /**
     * Rows a guest and a signed-in user may take in one file. Built in the request: 5000 rows took 144 MB and
     * 3.3 s locally, beyond php-fpm's 128 MB; a larger file needs a queued job (backlog item 83, phase 4).
     */
    public const GUEST_LIMIT = 500;
    public const MEMBER_LIMIT = 2000;

    public static function columns(string $type): array
    {
        // a source's entries (backlog item 202): the place in that source first, so the file matches the source's own
        // list, then the record's columns
        if (str_starts_with($type, 'entries:')) {
            $entry = [
                'منبع' => fn (\App\Models\SourceEntry $e) => $e->source?->short_name ?: $e->source?->title,
                'جلد' => fn (\App\Models\SourceEntry $e) => $e->volume_number,
                'صفحه در منبع' => fn (\App\Models\SourceEntry $e) => $e->page_start,
                'شماره در منبع' => fn (\App\Models\SourceEntry $e) => $e->entry_number,
                'ارجاع' => fn (\App\Models\SourceEntry $e) => $e->citation_text,
                'نشانی در منبع برخط' => fn (\App\Models\SourceEntry $e) => $e->url,
            ];
            $record = array_map(fn ($value) => fn (\App\Models\SourceEntry $e) => $e->citable ? $value($e->citable) : null, self::columns(substr($type, 8)));
            // the record's own «صفحه» (its page count) beside the entry's page: renamed so the keys stay apart
            if (isset($record['صفحه'])) {
                $record = array_combine(array_map(fn ($k) => $k === 'صفحه' ? 'صفحه‌های نسخه' : $k, array_keys($record)), $record);
            }

            return $entry + $record;
        }

        return match ($type) {
            'manuscripts' => [
                'شناسه' => fn (Manuscript $m) => $m->id,
                'عنوان اثر' => fn (Manuscript $m) => $m->work?->primary_title,
                'پدیدآور' => fn (Manuscript $m) => $m->work?->author?->name ?? $m->work?->author_name,
                'کتابخانه' => fn (Manuscript $m) => $m->libraryRecord?->raw_display_name ?? $m->library,
                'شهر' => fn (Manuscript $m) => $m->city,
                'شمارۀ نسخه' => fn (Manuscript $m) => $m->shelfmark,
                'کاتب' => fn (Manuscript $m) => $m->scribe_name ?: ($m->is_autograph ? 'مؤلف' : null),
                'تاریخ کتابت' => fn (Manuscript $m) => $m->copy_date_raw,
                'سال کتابت (ق)' => fn (Manuscript $m) => $m->copy_date_hijri_year,
                'محل کتابت' => fn (Manuscript $m) => $m->copy_place,
                'خط' => fn (Manuscript $m) => $m->script_names,
                'برگ' => fn (Manuscript $m) => $m->folios,
                'صفحه' => fn (Manuscript $m) => $m->pages,
                'برگ‌ها در مجموعه' => fn (Manuscript $m) => $m->range_from ? ($m->range_from === $m->range_to ? $m->range_from : $m->range_from . '-' . $m->range_to) : null,
                'سطر' => fn (Manuscript $m) => $m->lines,
                'اندازه' => fn (Manuscript $m) => $m->dimensions,
                'دستخط مؤلف' => fn (Manuscript $m) => $m->is_autograph ? 'بله' : null,
                'ارجاع فهرست' => fn (Manuscript $m) => $m->catalog_citation,
                'نشانی در فهارس' => fn (Manuscript $m) => url("/m/{$m->id}"),
            ],
            'sources' => [
                'شناسه' => fn (\App\Models\SourceItem $i) => $i->id,
                'منبع' => fn (\App\Models\SourceItem $i) => $i->source?->short_name ?: $i->source?->title,
                'جلد' => fn (\App\Models\SourceItem $i) => $i->volume_number,
                'صفحه' => fn (\App\Models\SourceItem $i) => $i->page_start,
                'شمارۀ مدخل' => fn (\App\Models\SourceItem $i) => $i->entry_number,
                'عنوان' => fn (\App\Models\SourceItem $i) => $i->title,
                'متن' => fn (\App\Models\SourceItem $i) => $i->text,
                'نشانی در فهارس' => fn (\App\Models\SourceItem $i) => $i->url(),
            ],
            'authors', 'scribes' => [
                'شناسه' => fn (Person $p) => $p->id,
                'نام' => fn (Person $p) => $p->name,
                'تولد (ق)' => fn (Person $p) => $p->birth_year_hijri,
                'وفات (ق)' => fn (Person $p) => $p->death_year_hijri,
                'سده' => fn (Person $p) => $p->century_hijri,
                'سده‌های زندگی' => fn (Person $p) => implode('، ', $p->lifeCenturies()),
                'شمار آثار' => fn (Person $p) => $p->works_count,
                'نسخه‌های کتابت‌شده' => fn (Person $p) => $p->manuscripts_count,
                'کتابت از سال (ق)' => fn (Person $p) => $p->scribed_from,
                'کتابت تا سال (ق)' => fn (Person $p) => $p->scribed_to,
                'نشانی در فهارس' => fn (Person $p) => url("/p/{$p->id}"),
            ],
            default => [
                'شناسه' => fn (Work $w) => $w->id,
                'عنوان' => fn (Work $w) => $w->primary_title,
                'پدیدآور' => fn (Work $w) => $w->author?->name ?? $w->author_name,
                'وفات پدیدآور (ق)' => fn (Work $w) => $w->author?->death_year_hijri,
                'تاریخ تألیف (ق)' => fn (Work $w) => $w->effective_composition_year,
                'موضوع' => fn (Work $w) => $w->subjects->pluck('name')->implode('، '),
                'زبان' => fn (Work $w) => $w->languages->pluck('name')->implode('، '),
                'شمار نسخه' => fn (Work $w) => $w->manuscripts_count,
                'نشانی در فهارس' => fn (Work $w) => url("/w/{$w->id}"),
            ],
        };
    }

    /**
     * The largest file, built in the queue and sent by a notification (App\Jobs\ExportSearchResults); kept on the
     * uploads volume for KEEP_DAYS days
     */
    public const QUEUED_LIMIT = 50000;
    public const KEEP_DAYS = 7;
    public const DIRECTORY = 'exports';

    public static function download(iterable $records, string $type, string $format, string $filename): StreamedResponse
    {
        return response()->streamDownload(fn () => self::write($records, $type, $format, 'php://output'),
            "{$filename}." . ($format === 'csv' ? 'csv' : 'xlsx'), ['Content-Type' => self::contentType($format)]);
    }

    public static function contentType(string $format): string
    {
        return $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    /** The most characters an Excel cell holds; OpenSpout refuses a longer value */
    public const XLSX_CELL_LIMIT = 32767;

    /**
     * Writes the records, one row at a time, to a file or a stream. In xlsx a longer text, such as the full text of a
     * long source entry, is cut to the cell limit and ends with «…». The writer is closed even when a row fails, since
     * OpenSpout deletes its temporary folder only on close.
     *
     * An xlsx file is built in a temporary folder of its own (OpenSpout puts its xlsx… folder and the .zip beside it
     * there), removed in `finally` and again at shutdown: when the client closes the connection, or the time or memory
     * limit is hit, PHP ends the request without running `finally`, and the leftovers in the container's /tmp blocked
     * the release push (step 14.174 handled only a failing row; step 14.199).
     */
    public static function write(iterable $records, string $type, string $format, string $target): void
    {
        $columns = self::columns($type);
        $rows = (function () use ($records, $columns) {
            foreach ($records as $record) {
                yield array_map(fn ($value) => $value($record), array_values($columns));
            }
        })();
        self::writeRows(array_keys($columns), $rows, $format, $target);
    }

    /**
     * Writes a header and rows of plain values, the part of write() that does not know the records: also the tables of
     * the insights pages (InsightsExport, backlog item 204). $rightToLeft turns the xlsx sheet right to left.
     */
    public static function writeRows(array $headers, iterable $rows, string $format, string $target, bool $rightToLeft = true): void
    {
        $csv = $format === 'csv';
        $tempFolder = $csv ? null : self::makeTempFolder();
        if ($csv) {
            $writer = new CsvWriter;
        } else {
            $options = new XlsxOptions;
            $options->setTempFolder($tempFolder);
            $writer = new XlsxWriter($options);
        }
        try {
            $writer->openToFile($target);
            if (! $csv) {
                $writer->getCurrentSheet()->setSheetView((new SheetView)->setRightToLeft($rightToLeft));
            }
            $writer->addRow(Row::fromValues($headers, (new Style)->setFontBold()));
            foreach ($rows as $values) {
                $writer->addRow(Row::fromValues($csv ? $values : array_map(self::fitCell(...), $values)));
            }
        } finally {
            try {
                $writer->close();
            } finally {
                if ($tempFolder !== null) {
                    self::removeTempFolder($tempFolder);
                }
            }
        }
    }

    /** An xlsx of several sheets, right to left: name => [headers, rows of plain values] */
    public static function writeSheets(array $sheets, string $target): void
    {
        $tempFolder = self::makeTempFolder();
        $options = new XlsxOptions;
        $options->setTempFolder($tempFolder);
        $writer = new XlsxWriter($options);
        try {
            $writer->openToFile($target);
            $first = true;
            foreach ($sheets as $name => [$headers, $rows]) {
                $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $first = false;
                // Excel takes 31 characters, none of these among them
                $sheet->setName(mb_substr(str_replace(['\\', '/', '?', '*', ':', '[', ']'], ' ', $name), 0, 31));
                $sheet->setSheetView((new SheetView)->setRightToLeft(true));
                $writer->addRow(Row::fromValues($headers, (new Style)->setFontBold()));
                foreach ($rows as $values) {
                    $writer->addRow(Row::fromValues(array_map(self::fitCell(...), $values)));
                }
            }
        } finally {
            try {
                $writer->close();
            } finally {
                self::removeTempFolder($tempFolder);
            }
        }
    }

    /** Temporary folders of exports still being written, removed at shutdown if the request ends early */
    private static array $pendingTempFolders = [];

    private static bool $shutdownRegistered = false;

    private static function makeTempFolder(): string
    {
        $folder = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'fahares-export-' . bin2hex(random_bytes(8));
        if (! @mkdir($folder, 0700) && ! is_dir($folder)) {
            throw new \RuntimeException("Cannot create the export folder {$folder}");
        }
        self::$pendingTempFolders[$folder] = true;
        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                foreach (array_keys(self::$pendingTempFolders) as $pending) {
                    self::removeTempFolder($pending);
                }
            });
        }

        return $folder;
    }

    /**
     * Minutes after its last change that an export's leftover in the temp folder is removed. Well above the longest
     * export: php-fpm kills a request at 150 s and a queued export at its job timeout, 900 s.
     */
    public const TEMP_MAX_AGE_MINUTES = 30;

    /**
     * Removes the export leftovers that neither `finally` nor the shutdown function could remove, because the process
     * was killed (php-fpm's request_terminate_timeout, the queue worker's timeout, the OOM killer): our
     * fahares-export-… folders, and the xlsx… folders and .zip files that OpenSpout left directly in the temp folder
     * before step 14.199. Only an entry that has not changed for $minutes, inside or out, is removed; nothing else in
     * the folder is touched. Returns the paths removed (step 14.243).
     */
    public static function pruneTempFolders(?string $directory = null, int $minutes = self::TEMP_MAX_AGE_MINUTES): array
    {
        $directory = rtrim($directory ?? sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        $before = time() - $minutes * 60;
        $removed = [];
        foreach (scandir($directory) ?: [] as $name) {
            // fahares-export-<16 hex> from makeTempFolder; xlsx<uniqid('xlsx', true)> and its .zip from OpenSpout
            if (! preg_match('/^(?:fahares-export-[0-9a-f]{16}|xlsx[0-9a-f]{13}\d\.\d{8}(?:\.zip)?)$/', $name)) {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || self::lastChange($path) >= $before) {
                continue;
            }
            if (is_dir($path)) {
                self::removeTempFolder($path);
            } else {
                @unlink($path);
            }
            if (! file_exists($path)) {
                $removed[] = $path;
            }
        }

        return $removed;
    }

    /** The latest change to a file, or to a folder and anything in it */
    private static function lastChange(string $path): int
    {
        $latest = (int) @filemtime($path);
        if (is_dir($path)) {
            try {
                $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
                foreach ($items as $item) {
                    $latest = max($latest, (int) $item->getMTime());
                }
            } catch (\UnexpectedValueException) {
                // A folder this process cannot read is left alone
                return PHP_INT_MAX;
            }
        }

        return $latest;
    }

    private static function removeTempFolder(string $folder): void
    {
        unset(self::$pendingTempFolders[$folder]);
        if (! is_dir($folder)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($folder);
    }

    private static function fitCell(mixed $value): mixed
    {
        if (! is_string($value) || mb_strlen($value) <= self::XLSX_CELL_LIMIT) {
            return $value;
        }

        return mb_substr($value, 0, self::XLSX_CELL_LIMIT - 1) . '…';
    }
}
