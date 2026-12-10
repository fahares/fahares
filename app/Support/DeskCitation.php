<?php

namespace App\Support;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use Illuminate\Database\Eloquent\Model;

/**
 * The bibliography of a desk project (step 14.564): one record as a line of text, a BibTeX entry and a RIS record. A
 * source page and a source entry are cited as the citation page cites them (`SourceReference`); a manuscript, work,
 * person or library as its page on Fahares, by its short address (/works/12).
 */
final class DeskCitation
{
    private function __construct(
        private readonly string $key,
        private readonly string $type,
        private readonly array $parts,
        private readonly ?SourceReference $reference = null,
    ) {}

    public static function for(?Model $record, int $page = 0): ?self
    {
        return match (true) {
            $record instanceof SourceVolume && $page > 0 && $record->source => new self('', '', [], new SourceReference($record->source, $record, $page)),
            $record instanceof SourceItem && $record->source => new self('', '', [], SourceReference::forItem($record)),
            $record instanceof Manuscript => new self('fahares-manuscript-' . $record->id, 'MANSCPT', [
                'author' => $record->work?->author?->name ?? $record->work?->author_name,
                'title' => $record->work?->primary_title ?? 'نسخۀ خطی',
                'kind' => 'نسخۀ خطی',
                'library' => $record->libraryRecord?->name ?? (is_string($record->library) ? $record->library : null),
                'city' => $record->city,
                'shelfmark' => $record->shelfmark ? 'ش ' . $record->shelfmark : null,
                'url' => route('manuscripts.show', $record->id),
            ]),
            $record instanceof Work => new self('fahares-work-' . $record->id, 'GEN', [
                'author' => $record->author?->name ?? $record->author_name,
                'title' => $record->primary_title,
                'kind' => 'شناسنامۀ اثر',
                'url' => route('works.show', $record->id),
            ]),
            $record instanceof Person => new self('fahares-person-' . $record->id, 'GEN', [
                'title' => $record->name, 'kind' => 'شناسنامۀ شخص', 'url' => route('people.show', $record->id),
            ]),
            $record instanceof Library => new self('fahares-library-' . $record->id, 'GEN', [
                'title' => $record->raw_display_name, 'kind' => 'کتابخانه', 'city' => $record->city, 'url' => route('libraries.show', $record->id),
            ]),
            default => null,
        };
    }

    /** The line of the bibliography: a source as the Chicago form of the citation page, a record with its address. */
    public function text(): string
    {
        if ($this->reference) {
            return $this->reference->chicago() . ' ' . $this->reference->url();
        }
        $p = $this->parts;

        return Fa::digits(implode('، ', array_filter([$p['author'] ?? null, $p['title'], $p['kind'], $p['library'] ?? null,
            $p['city'] ?? null, $p['shelfmark'] ?? null, 'فهارس']))) . '، ' . $p['url'];
    }

    public function bibtex(): string
    {
        if ($this->reference) {
            return $this->reference->bibtex();
        }
        $p = $this->parts;
        $fields = array_filter([
            'author' => $p['author'] ?? null,
            'title' => $p['title'],
            'howpublished' => 'فهارس',
            'note' => implode('، ', array_filter([$p['kind'], $p['library'] ?? null, $p['city'] ?? null, $p['shelfmark'] ?? null])),
            'url' => $p['url'],
            'urldate' => now()->toDateString(),
        ], fn ($v) => $v !== null && $v !== '');
        $lines = collect($fields)->map(fn ($v, $k) => '  ' . $k . ' = {' . str_replace(['{', '}'], ['\\{', '\\}'], SourceReference::latin((string) $v)) . '}');

        return '@misc{' . $this->key . ",\n" . $lines->implode(",\n") . "\n}\n";
    }

    /** The record as a CSL-JSON item (step 14.596). */
    public function csl(): array
    {
        if ($this->reference) {
            return $this->reference->csl();
        }
        $p = $this->parts;

        return array_filter([
            'id' => $this->key,
            'type' => $this->type === 'MANSCPT' ? 'manuscript' : 'webpage',
            'title' => $p['title'],
            'author' => isset($p['author']) && $p['author'] !== '' ? [['literal' => $p['author']]] : null,
            'genre' => $p['kind'],
            'archive' => $p['library'] ?? null,
            'archive-place' => $p['city'] ?? null,
            'archive_location' => $p['shelfmark'] ?? null,
            'container-title' => 'فهارس',
            'URL' => $p['url'],
            'accessed' => ['date-parts' => [array_map('intval', explode('-', now()->toDateString()))]],
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function ris(): string
    {
        if ($this->reference) {
            return $this->reference->ris();
        }
        $p = $this->parts;
        $tags = [['TY', $this->type], ['AU', $p['author'] ?? null], ['TI', $p['title']], ['PB', $p['library'] ?? null],
            ['CY', $p['city'] ?? null], ['CN', $p['shelfmark'] ?? null], ['N1', $p['kind']], ['UR', $p['url']],
            ['Y2', now()->toDateString()], ['DB', 'فهارس'], ['ER', '']];

        return collect($tags)->filter(fn ($t) => $t[0] === 'ER' || ($t[1] !== null && $t[1] !== ''))
            ->map(fn ($t) => $t[0] . '  - ' . SourceReference::latin((string) $t[1]))->implode("\r\n") . "\r\n";
    }
}
