<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\TextCorrection;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\Contributions;
use Tests\TestCase;

/** The readers' notes and corrections of the sources' text in «اصلاحات و تعلیقات» (backlog item 205, step 14.753). */
class TextContributionsTest extends TestCase
{
    private string $tag;

    private SourceVolume $volume;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = 'تعلیقک' . random_int(10000, 99999);
        $source = Source::create(['code' => 'tcn-' . uniqid(), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => "فهرستوارۀ تعلیق {$this->tag}", 'short_name' => "فتع {$this->tag}", 'language' => 'fa', 'unit' => 'صفحه', 'volumes_count' => 1,
            'metadata' => ['images' => false]]);
        $this->volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3]);
    }

    private function user(string $role = 'researcher'): User
    {
        $user = User::create(['name' => 'خوانندۀ ' . uniqid(), 'email' => 'tcn-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function note(User $user, array $attributes = [], int $page = 41): Note
    {
        $note = Note::create($attributes + ['user_id' => $user->id, 'body' => "این تاریخ نادرست است {$this->tag} " . uniqid(),
            'public_status' => 'published', 'published_at' => now()]);
        NoteLink::create(['note_id' => $note->id, 'user_id' => $user->id, 'linkable_type' => SourceVolume::class, 'linkable_id' => $this->volume->id,
            'page' => $page, 'origin' => 'manual', 'title' => 'x', 'quote' => "سنۀ ۷۲۳ {$this->tag}"]);

        return $note;
    }

    private function correction(User $user, array $attributes = []): TextCorrection
    {
        return TextCorrection::create($attributes + ['user_id' => $user->id, 'linkable_type' => SourceVolume::class, 'linkable_id' => $this->volume->id,
            'page' => 42, 'quote' => "الغراء فی ۱۲ {$this->tag}", 'replacement' => "الغراء فی ۱۳ {$this->tag}", 'kind' => 'typo',
            'status' => 'applied', 'reviewed_at' => now()]);
    }

    public function test_published_notes_and_accepted_corrections_are_listed_beside_the_suggestions(): void
    {
        $reader = $this->user();
        $named = $this->note($reader, ['credit_name' => "نامدار {$this->tag}"]);
        $anonymous = $this->note($this->user());
        $pending = $this->note($reader, ['public_status' => 'pending', 'published_at' => null]);
        $private = $this->note($reader, ['public_status' => null, 'published_at' => null]);
        $unanchored = Note::create(['user_id' => $reader->id, 'body' => "بی‌تکه {$this->tag}", 'public_status' => 'published', 'published_at' => now()]);
        $applied = $this->correction($reader, ['credit_name' => "نامدار {$this->tag}"]);
        $waiting = $this->correction($reader, ['status' => 'pending', 'reviewed_at' => null]);
        $rejected = $this->correction($reader, ['status' => 'rejected']);
        $work = Work::create(['primary_title' => "اثر {$this->tag}", 'clean_title' => 'اثر', 'slug' => 'tcn-' . uniqid()]);
        $suggestion = FieldSuggestion::create(['suggestable_type' => Work::class, 'suggestable_id' => $work->id, 'user_id' => $reader->id,
            'field_name' => 'primary_title', 'current_value' => 'الف', 'suggested_value' => 'ب', 'status' => 'approved', 'standing' => 'adopted',
            'kind' => 'field', 'reviewed_at' => now()->subDay(), 'guest_name' => $reader->name, 'guest_email' => $reader->email]);

        $page = $this->get(route('contributions.index'))->assertOk()
            ->assertSee('data-contribution-note="' . $named->id . '"', false)
            ->assertSee('data-contribution-note="' . $anonymous->id . '"', false)
            ->assertSee('data-contribution-correction="' . $applied->id . '"', false)
            ->assertSee('data-contribution="' . $suggestion->id . '"', false)
            // the note's piece of text, its words, its place with the way to the note, and the correction's two readings
            ->assertSee("سنۀ ۷۲۳ {$this->tag}")->assertSee($named->body)
            ->assertSee("فتع {$this->tag}")->assertSee('#note-' . $named->id, false)
            ->assertSee("الغراء فی ۱۳ {$this->tag}")
            // a name only by permission
            ->assertSee("نامدار {$this->tag}")->assertSee(Contributions::ANONYMOUS_LABEL)->assertDontSee($reader->name)
            ->assertSee(route('contributors.show', $reader), false);
        foreach ([$pending, $private, $unanchored] as $hidden) {
            $page->assertDontSee('data-contribution-note="' . $hidden->id . '"', false);
        }
        foreach ([$waiting, $rejected] as $hidden) {
            $page->assertDontSee('data-contribution-correction="' . $hidden->id . '"', false);
        }

        // the kind of the filter lists only these; a kind of suggestion or a record type other than a source, none of them
        $this->get(route('contributions.index', ['kind' => 'text']))->assertOk()
            ->assertSee('data-contribution-note="' . $named->id . '"', false)
            ->assertDontSee('data-contribution="' . $suggestion->id . '"', false);
        $this->get(route('contributions.index', ['kind' => 'field']))->assertOk()
            ->assertSee('data-contribution="' . $suggestion->id . '"', false)
            ->assertDontSee('data-contribution-note="' . $named->id . '"', false);
        $this->get(route('contributions.index', ['type' => 'work', 'kind' => 'text']))->assertOk()
            ->assertDontSee('data-contribution-note=', false);
    }

    public function test_they_count_in_the_figures_the_thanks_and_the_researchers_page(): void
    {
        $reader = $this->user();
        $other = $this->user();
        $this->note($reader, ['credit_name' => "نامدار {$this->tag}"]);
        $this->note($reader, ['credit_name' => "نامدار {$this->tag}"], 43);
        $this->correction($reader, ['credit_name' => "نامدار {$this->tag}"]);
        $anonymous = $this->note($reader);

        $this->get(route('contributions.index'))->assertOk()
            ->assertSee("نامدار {$this->tag}")
            // the thanks strip counts all three of the named
            ->assertSee(trans_choice(':count مشارکت', 3, ['count' => \App\Support\Num::num(3)]));

        // the page of one who wrote only notes and corrections, with their share; the anonymous note stays off it
        $this->get(route('contributors.show', $reader))->assertOk()
            ->assertSee("نامدار {$this->tag}")
            ->assertSee('data-researcher-notes', false)->assertSee('data-researcher-corrections', false)
            ->assertDontSee('data-contribution-note="' . $anonymous->id . '"', false);

        // one with only an anonymous note has no page
        $this->note($other);
        $this->get(route('contributors.show', $other))->assertNotFound();
    }

    public function test_the_arabic_page_lists_them_in_its_own_words(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $note = $this->note($this->user(), ['credit_name' => "نامدار {$this->tag}"]);

        $this->get('/ar/contributions?kind=text')->assertOk()
            ->assertSee('data-contribution-note="' . $note->id . '"', false)
            ->assertSee('تعليق على نص المصدر')
            // the source's own text says its language on a page of another
            ->assertSee('lang="fa"', false);
    }

    public function test_the_source_page_counts_them_and_their_list_follows_the_pages(): void
    {
        $source = $this->volume->source;
        $this->get(route('sources.show', $source->code))->assertOk()->assertDontSee('data-source-annotations-line', false);
        $this->get(route('sources.annotations', $source->code))->assertNotFound();

        $reader = $this->user();
        $later = $this->note($reader, ['credit_name' => "نامدار {$this->tag}"], 90);
        $earlier = $this->note($reader, [], 12);
        $this->correction($reader);

        $this->get(route('sources.show', $source->code))->assertOk()
            ->assertSee('data-source-annotations-line', false)
            ->assertSee(route('sources.annotations', $source->code), false)
            // two notes and one correction, on three pages
            ->assertSee(trans_choice(':count تعلیق', 2, ['count' => \App\Support\Num::num(2)]))
            ->assertSee(trans_choice(':count صفحه', 3, ['count' => \App\Support\Num::num(3)]));

        $this->get(route('sources.annotations', $source->code))->assertOk()
            ->assertSee('data-contribution-correction=', false)
            ->assertSeeInOrder(['data-contribution-note="' . $earlier->id . '"', 'data-contribution-correction=', 'data-contribution-note="' . $later->id . '"'], false)
            ->assertSee(\App\Support\Num::digits('ج 3، ص 12'));
    }

    public function test_a_copy_page_shows_the_notes_on_the_text_of_its_entry_only(): void
    {
        $work = Work::create(['primary_title' => "اثر {$this->tag}", 'clean_title' => 'اثر', 'slug' => 'tcn-' . uniqid()]);
        $copy = \App\Models\Manuscript::create(['work_id' => $work->id, 'shelfmark' => '۱۲۳', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        \App\Models\SourceEntry::create(['citable_type' => \App\Models\Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $this->volume->source_id,
            'source_volume_id' => $this->volume->id, 'volume_number' => 3, 'page_start' => 41, 'origin' => \App\Models\SourceEntry::ORIGIN_MATCH,
            'confidence' => 90, 'entry_text' => "نسخۀ نستعلیق، کاتب محمد، سنۀ ۷۲۳ {$this->tag}، ۱۲۰ برگ", 'text_status' => \App\Models\SourceEntry::TEXT_AUTO]);
        $reader = $this->user();
        $mine = $this->note($reader, ['credit_name' => "نامدار {$this->tag}"]);
        // another entry of the same page: its piece is not in this copy's text
        $other = Note::create(['user_id' => $reader->id, 'body' => "دربارۀ نسخۀ دیگر {$this->tag}", 'public_status' => 'published', 'published_at' => now()]);
        NoteLink::create(['note_id' => $other->id, 'user_id' => $reader->id, 'linkable_type' => SourceVolume::class, 'linkable_id' => $this->volume->id,
            'page' => 41, 'origin' => 'manual', 'title' => 'x', 'quote' => 'نسخۀ دیگری در همین صفحه']);

        $this->get(route('manuscripts.show', $copy))->assertOk()
            ->assertSee('data-reader-notes', false)
            ->assertSee('data-reader-note="' . $mine->id . '"', false)
            ->assertSee($mine->body)
            ->assertSee('#note-' . $mine->id, false)
            ->assertDontSee('data-reader-note="' . $other->id . '"', false);
    }
}
