<?php

namespace App\Console\Commands;

use App\Models\HomeItem;
use App\Models\Page;
use App\Models\Post;
use App\Models\SiteSetting;
use App\Support\Locales;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The Arabic of the editorial content (step 14.656, backlog item 138): what the panel has a place for since step
 * 14.634 and nobody had written. It reads database/data/editorial_ar_step14_656.json and writes
 *
 *   - the texts of the home page and of the mail frame, as settings «key@ar»;
 *   - the title and body of the fixed pages and the texts of the home page's items, as translations;
 *   - each post as a row of its own in Arabic, tied to the Persian one (translation_of_id), with a copy of its cover;
 *   - each slide of the home page as an Arabic slide of its own that leads to the Arabic post, with a copy of its
 *     picture, and the Persian slide kept to Persian pages.
 *
 * Without --write nothing is written: the run says what it would do. It never replaces Arabic that is already there
 * (a translation, a setting, a post or a slide somebody wrote or changed in the panel): such an item is reported as
 * «kept». A Persian text that no longer matches the one the Arabic was written from is reported as «changed», and
 * its Arabic is still written: the panel is where it is brought up to date. The Persian content is only read, but for the
 * phrases a page lists in `fa_replace`: corrections of the Persian text the user asked for.
 */
class ArabicEditorialCommand extends Command
{
    protected $signature = 'editorial:arabic {--write} {--file=database/data/editorial_ar_step14_656.json}';

    protected $description = 'Write the Arabic of the pages, home page texts, mail frame and posts from the data file';

    private const LOCALE = 'ar';

    /** @var array<string, int> */
    private array $counts = ['written' => 0, 'kept' => 0, 'missing' => 0, 'changed' => 0];

    public function handle(): int
    {
        $path = base_path($this->option('file'));
        $data = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        if (! is_array($data)) {
            $this->error("No data in {$path}");

            return self::FAILURE;
        }
        // the Arabic slides lead to Arabic addresses, which exist only where the language is on (beta or public)
        if (! isset(Locales::active()[self::LOCALE])) {
            $this->error('Arabic is off here (LOCALE_AR_STATUS): its addresses do not exist.');

            return self::FAILURE;
        }
        $write = (bool) $this->option('write');
        $this->counts = array_fill_keys(array_keys($this->counts), 0);

        foreach ($data['settings'] ?? [] as $key => $value) {
            $this->setting($key, $value, $write);
        }
        foreach ($data['pages'] ?? [] as $slug => $texts) {
            $this->page($slug, $texts, $write);
        }
        foreach ($data['home_items'] ?? [] as $item) {
            $this->homeItem($item, $write);
        }
        $posts = [];
        foreach ($data['posts'] ?? [] as $post) {
            $posts[$post['of']] = $this->post($post, $write);
        }
        foreach ($data['slides'] ?? [] as $slide) {
            $this->slide($slide, $posts[$slide['post'] ?? 0] ?? null, $write);
        }

        $this->line(($write ? 'written' : 'would write') . ": {$this->counts['written']}, kept: {$this->counts['kept']}, "
            . "missing: {$this->counts['missing']}, Persian changed since: {$this->counts['changed']}");

        return self::SUCCESS;
    }

    private function note(string $state, string $what): void
    {
        $this->counts[$state]++;
        $this->line(str_pad($state, 8) . $what);
    }

    private function setting(string $key, string $value, bool $write): void
    {
        if (filled(SiteSetting::get($key))) {
            $this->note('kept', "setting {$key}");

            return;
        }
        if ($write) {
            SiteSetting::put($key, $value);
        }
        $this->note('written', "setting {$key}");
    }

    /** One field of a record with translations (a fixed page, an item of the home page). */
    private function translate($record, string $field, ?string $value, string $label, bool $write): void
    {
        if (blank($value)) {
            return;
        }
        if ($record->translations()->where('field', $field)->where('locale', self::LOCALE)->exists()) {
            $this->note('kept', $label);

            return;
        }
        if ($write) {
            $record->setTranslation($field, self::LOCALE, $value);
        }
        $this->note('written', $label);
    }

    private function page(string $slug, array $texts, bool $write): void
    {
        $page = Page::where('slug', $slug)->first();
        if (! $page) {
            $this->note('missing', "page {$slug}");

            return;
        }
        // corrections of the Persian text itself, asked for by the user: each is one phrase, found once
        foreach ($texts['fa_replace'] ?? [] as [$old, $new]) {
            if (mb_substr_count((string) $page->body, $old) === 1) {
                $page->body = str_replace($old, $new, $page->body);
                $this->note('written', "page {$slug}: Persian «" . mb_substr($old, 0, 30) . '…»');
            } else {
                $this->note(str_contains((string) $page->body, $new) ? 'kept' : 'missing', "page {$slug}: Persian «" . mb_substr($old, 0, 30) . '…»');
            }
        }
        if ($write && $page->isDirty('body')) {
            $page->save();
        }
        if (isset($texts['fa_sha1']) && sha1($this->plain($page->body)) !== $texts['fa_sha1']) {
            $this->note('changed', "page {$slug}: the Persian body");
        }
        $this->translate($page, 'title', $texts['title'] ?? null, "page {$slug}: title", $write);
        $this->translate($page, 'body', $texts['body'] ?? null, "page {$slug}: body", $write);
    }

    private function homeItem(array $item, bool $write): void
    {
        $record = HomeItem::find($item['id']);
        if (! $record || $record->title !== $item['fa']) {
            $this->note('missing', "home item {$item['id']} «{$item['fa']}»");

            return;
        }
        foreach (HomeItem::TRANSLATABLE as $field) {
            $this->translate($record, $field, $item[$field] ?? null, "home item {$item['id']}: {$field}", $write);
        }
    }

    /** The Arabic row of a Persian post; the one already there is kept as it is. */
    private function post(array $data, bool $write): ?Post
    {
        $of = Post::where('locale', config('locales.default'))->find($data['of']);
        if (! $of || $of->title !== $data['fa']) {
            $this->note('missing', "post {$data['of']} «{$data['fa']}»");

            return null;
        }
        if ($there = Post::where('translation_of_id', $of->id)->where('locale', self::LOCALE)->first()) {
            $this->note('kept', "post {$of->id} → {$there->id}");

            return $there;
        }
        if (isset($data['fa_sha1']) && sha1($this->plain($of->body)) !== $data['fa_sha1']) {
            $this->note('changed', "post {$of->id}: the Persian body");
        }
        $this->note('written', "post {$of->id}: «{$data['title']}»");
        if (! $write) {
            return null;
        }
        $post = Post::create([
            'locale' => self::LOCALE,
            'translation_of_id' => $of->id,
            'title' => $data['title'],
            'byline' => $data['byline'] ?? null,
            'summary' => $data['summary'] ?? null,
            'body' => $data['body'],
            'body_format' => $of->body_format,
            'cover_caption' => $data['cover_caption'] ?? null,
            'published_at' => $of->published_at,
            'user_id' => $of->user_id,
        ]);
        // a cover of its own: the panel deletes a post's cover with the post
        if ($cover = $this->copy($of->cover_path, "posts/{$post->id}/cover")) {
            $post->update(['cover_path' => $cover]);
        }

        return $post;
    }

    /** The Arabic slide of a Persian slide, leading to the Arabic post; the Persian one stays on Persian pages. */
    private function slide(array $data, ?Post $post, bool $write): void
    {
        $of = HomeItem::where('section', 'slides')->find($data['of']);
        if (! $of || $of->title !== $data['fa']) {
            $this->note('missing', "slide {$data['of']} «{$data['fa']}»");

            return;
        }
        $there = HomeItem::where('section', 'slides')->where('locales', self::LOCALE)->where('title', $data['title'])->exists();
        if ($there || filled($of->locales)) {
            $this->note('kept', "slide {$of->id}");

            return;
        }
        $this->note('written', "slide {$of->id}: «{$data['title']}»");
        if (! $write) {
            return;
        }
        HomeItem::create([
            'section' => 'slides',
            'title' => $data['title'],
            'link_url' => $post ? Locales::route(self::LOCALE, 'posts.show', ['id' => $post->getRouteKey()]) : null,
            'image_path' => $this->copy($of->image_path, 'home/slides') ?? $of->image_path,
            'show_caption' => $of->show_caption,
            'sort_order' => $of->sort_order,
            'is_active' => $of->is_active,
            'locales' => self::LOCALE,
        ]);
        $of->update(['locales' => config('locales.default')]);
    }

    /** A copy of a picture on the public disk under a new name; null when there is none to copy. */
    private function copy(?string $path, string $directory): ?string
    {
        $disk = Storage::disk('public');
        if (blank($path) || ! $disk->exists($path)) {
            return null;
        }
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $copy = $directory . '/' . Str::random(40) . ($extension !== '' ? ".{$extension}" : '');

        return $disk->copy($path, $copy) ? $copy : null;
    }

    /** The text with one kind of line end, as the data file's checksum was taken */
    private function plain(?string $text): string
    {
        return trim(str_replace("\r\n", "\n", (string) $text));
    }
}
