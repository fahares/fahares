<?php

namespace Tests\Feature;

use App\Auth\HeldCredit;
use App\Models\FieldSuggestion;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
use App\Support\TextAnchor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Readers' public notes on pieces of a source's text, and their review (step 14.582, backlog item 118). */
class PublicTextNotesTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $role = 'researcher', bool $verified = true): User
    {
        $user = User::create(['name' => 'نویسندۀ یادداشت', 'email' => 'pn-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
        if ($verified) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    private function page(): array
    {
        $source = Source::create(['code' => 'pn-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ یادداشت عمومی', 'unit' => 'صفحه', 'volumes_count' => 2, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 2]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 41, 'text' => 'کشف الغطاء عن مبهمات الشریعة الغراء، نسخة بخط المؤلف']);

        return [route('source-pages.show', [$source->code, 2, 41]), ['type' => 'source-page', 'id' => $volume->id, 'page' => 41]];
    }

    private function write(array $link, bool $public, ?string $name = 'ع. پژوهشگر'): array
    {
        return $this->postJson(route('desk.notes.store'), [
            'body' => 'این نسخه به خط مؤلف نیست', 'link' => $link, 'public' => $public, 'credit_name' => $name,
            'anchor' => ['quote' => 'نسخة بخط المؤلف', 'prefix' => 'الغراء', 'suffix' => ''],
        ])->assertOk()->json();
    }

    public function test_a_researchers_public_note_waits_for_review_and_then_shows_to_every_reader(): void
    {
        [$url, $link] = $this->page();
        $writer = $this->user();
        $this->actingAs($writer);
        $note = $this->write($link, true);
        $this->assertSame(['pending', 'ع. پژوهشگر'], [$note['public'], $note['credit_name']]);

        // not yet public
        auth()->logout();
        $this->get($url)->assertOk()->assertSee('data-text-notes', false)->assertDontSee('این نسخه به خط مؤلف نیست');
        $this->actingAs($this->user())->get(route('admin.notes.index'))->assertForbidden();

        // the reviewer publishes it; the writer is told
        $reviewer = $this->user('admin');
        $this->actingAs($reviewer)->get(route('admin.notes.index'))->assertOk()->assertSee('این نسخه به خط مؤلف نیست')->assertSee('نسخة بخط المؤلف');
        $this->post(route('admin.notes.review', $note['id']), ['decision' => 'publish'])->assertRedirect();
        $this->assertSame('published', Note::find($note['id'])->public_status);
        $this->assertSame(1, $writer->notifications()->count());

        auth()->logout();
        $this->get($url)->assertOk()->assertSee('این نسخه به خط مؤلف نیست')->assertSee('ع. پژوهشگر');
        $other = $this->user();
        $this->actingAs($other)->get($url)->assertSee('این نسخه به خط مؤلف نیست');

        // edited, it waits again; another cannot touch it; made private, it is gone
        $this->actingAs($writer)->patchJson(route('desk.notes.update', $note['id']), ['body' => 'به خط مؤلف نیست؛ خط شاگرد اوست'])->assertOk()->assertJson(['public' => 'pending']);
        $this->actingAs($other)->patchJson(route('desk.notes.public', $note['id']), ['public' => true])->assertNotFound();
        $this->actingAs($writer)->patchJson(route('desk.notes.public', $note['id']), ['public' => false])->assertOk()->assertJson(['public' => null]);
        auth()->logout();
        $this->get($url)->assertDontSee('خط شاگرد اوست');

        // the reviewer may reject, with a word for the writer
        $this->actingAs($writer)->patchJson(route('desk.notes.public', $note['id']), ['public' => true, 'credit_name' => ''])->assertOk()->assertJson(['public' => 'pending', 'credit_name' => null]);
        $this->actingAs($reviewer)->post(route('admin.notes.review', $note['id']), ['decision' => 'reject', 'review_note' => 'منبع را بیاورید'])->assertRedirect();
        $this->actingAs($writer)->get(route('desk', ['tab' => 'notes']))->assertSee('منبع را بیاورید');
    }

    public function test_a_page_with_notes_opens_with_room_for_their_margin(): void
    {
        [$url, $link] = $this->page();
        $margin = 'note-margin-on';
        $this->get($url)->assertOk()->assertSee('data-note-rail', false)->assertDontSee($margin);

        // a private note: its writer's page has the margin, a guest's has not
        $writer = $this->user();
        $this->actingAs($writer);
        $note = $this->write($link, false);
        $this->get($url)->assertSee($margin)->assertSee('data-note-margin-toggle', false)
            // written and edited in the margin's cards (step 14.684): the writer's own text comes with the note
            ->assertSee('data-rail-draft', false)->assertSee('data-rail-edit-button', false)->assertSee('این نسخه به خط مؤلف نیست');
        auth()->logout();
        $this->get($url)->assertDontSee($margin);

        // published, every reader's page has it; its piece lost, no longer
        Note::find($note['id'])->update(['public_status' => 'published', 'published_at' => now()]);
        $this->get($url)->assertSee($margin);
        NoteLink::where('note_id', $note['id'])->update(['lost' => true]);
        $this->get($url)->assertDontSee($margin);
    }

    public function test_a_note_on_a_page_shows_on_its_entry_and_one_on_the_entry_on_its_page(): void
    {
        // one printed text under two addresses (step 14.687): the page and the entry printed on it
        [$url, $link] = $this->page();
        $volume = SourceVolume::find($link['id']);
        $item = \App\Models\SourceItem::create(['source_id' => $volume->source_id, 'source_volume_id' => $volume->id, 'volume_number' => 2,
            'item_key' => (string) random_int(10000, 99999), 'position' => 1, 'kind' => 'entry', 'page_start' => 41, 'page_end' => 41, 'title' => 'کشف الغطاء',
            'title_normalized' => 'کشف الغطاء', 'text' => 'کشف الغطاء عن مبهمات الشریعة الغراء، نسخة بخط المؤلف', 'text_status' => 'auto']);
        // as the page's Js::from writes it, its quotes as \u0022
        $elsewhere = fn ($response) => str_contains($response->getContent(), 'elsewhere\\u0022:true');

        $writer = $this->user();
        $this->actingAs($writer);
        $this->write($link, false);
        $entry = $this->get($item->url())->assertOk()->assertSee('note-margin-on')->assertSee('data-note-rail', false)->assertSee('این نسخه به خط مؤلف نیست');
        $this->assertTrue($elsewhere($entry));
        $page = $this->get($url)->assertSee('این نسخه به خط مؤلف نیست');
        $this->assertFalse($elsewhere($page));

        // and the other way: written on the entry, shown on its page; another page of the volume has neither
        $this->postJson(route('desk.notes.store'), ['body' => 'عنوان در نسخه‌ها دیگر است', 'link' => ['type' => 'source-item', 'id' => $item->id],
            'anchor' => ['quote' => 'مبهمات الشریعة', 'prefix' => 'عن', 'suffix' => '']])->assertOk();
        $this->get($url)->assertSee('عنوان در نسخه‌ها دیگر است');
        $this->assertSame(1, NoteLink::onText(NoteLink::textTargets($volume, 41))->where('linkable_type', \App\Models\SourceItem::class)->count());
        $this->assertSame([[SourceVolume::class, $volume->id, 42]], NoteLink::textTargets($volume, 42));
    }

    public function test_a_page_and_an_entry_say_the_language_of_their_printed_text(): void
    {
        // the source's language on a page of another (step 14.691); none on a page of its own
        [$url, $link] = $this->page();
        $volume = SourceVolume::find($link['id']);
        $volume->source->update(['language' => 'ar']);
        $item = \App\Models\SourceItem::create(['source_id' => $volume->source_id, 'source_volume_id' => $volume->id, 'volume_number' => 2,
            'item_key' => (string) random_int(10000, 99999), 'position' => 1, 'kind' => 'entry', 'page_start' => 41, 'page_end' => 41, 'title' => 'کشف الغطاء',
            'title_normalized' => 'کشف الغطاء', 'text' => 'کشف الغطاء عن مبهمات الشریعة الغراء', 'text_status' => 'auto']);
        $this->get($url)->assertSee('class="book-sheet__body" x-ref="sheet" lang="ar"', false);
        $entry = $this->get($item->url())->assertSee('text-balance" lang="ar">کشف الغطاء</h1>', false)->getContent();
        $this->assertMatchesRegularExpression('/x-ref="text" lang="ar"/', $entry);

        // the paths taken first: once a page of the prefix is open, route() writes its addresses with it
        [$pagePath, $entryPath] = [parse_url($url, PHP_URL_PATH), parse_url($item->url(), PHP_URL_PATH)];
        config(['locales.supported.ar.status' => 'public']);
        $this->get(preg_replace('#^/fa/#', '/ar/', $pagePath))->assertOk()->assertSee('x-ref="sheet">', false);
        $this->get(preg_replace('#^/fa/#', '/ar/', $entryPath))->assertOk()->assertSee('text-balance">کشف الغطاء</h1>', false)->assertDontSee('x-ref="text" lang="ar"', false);
    }

    public function test_a_public_note_under_a_name_leads_to_its_writer_and_an_unnamed_one_does_not(): void
    {
        [$url, $link] = $this->page();
        $writer = $this->user('admin');
        // as the page's Js::from writes it inside JSON.parse('…')
        $page = str_replace('/', '\\\\\\/', route('contributors.show', $writer));
        $this->actingAs($writer);
        $note = $this->write($link, true, 'ع. پژوهشگر');
        auth()->logout();
        $this->get($url)->assertSee($page, false);

        // «یک پژوهشگر»: neither the writer's page nor their name
        Note::find($note['id'])->update(['credit_name' => null]);
        $this->get($url)->assertDontSee($page, false)->assertDontSee($writer->name)->assertSee('یک پژوهشگر');
    }

    public function test_one_who_may_publish_publishes_at_once_and_a_held_name_waits_for_the_email(): void
    {
        [$url, $link] = $this->page();
        $this->actingAs($this->user('admin'));
        $this->assertSame('published', $this->write($link, true, 'ویراستار')['public']);
        auth()->logout();
        $this->get($url)->assertSee('ویراستار');

        // a note on no piece of text cannot be public
        $plain = $this->actingAs($this->user())->postJson(route('desk.notes.store'), ['body' => 'یادداشت آزاد'])->json('id');
        $this->patchJson(route('desk.notes.public', $plain), ['public' => true])->assertStatus(422);

        // an unverified account's name is held, and the note shows as «یک پژوهشگر» until the email is verified
        $unverified = $this->user('researcher', false);
        $this->actingAs($unverified);
        $note = Note::find($this->write($link, true, 'نام نگه‌داشته')['id']);
        $this->assertSame([null, 'نام نگه‌داشته'], [$note->credit_name, $note->held_credit_name]);
        $this->assertSame('یک پژوهشگر', $note->publicName());
        $unverified->forceFill(['email_verified_at' => now()])->save();
        HeldCredit::release($unverified);
        $this->assertSame('نام نگه‌داشته', $note->fresh()->credit_name);
    }

    public function test_a_quote_a_little_changed_is_found_and_a_lost_one_takes_a_new_place(): void
    {
        $text = 'کشف الغطاء عن مبهمات الشریعة الغراء، نسخة بخط المؤلف فی سنة ۱۲۰۷ و علیها حواش کثیرة';
        // a letter changed in the quote's words, as a new reading of the print would
        $this->assertSame(true, TextAnchor::found('نسخه بخط مؤلفه فی سنة ۱۲۰۷', $text));
        // what lies between its context, though the words changed more
        $this->assertTrue(TextAnchor::found('نسخة بقلم کاتب مجهول', $text, TextAnchor::fold('عن مبهمات الشریعة الغراء'), TextAnchor::fold('و علیها حواش کثیرة')));
        $this->assertFalse(TextAnchor::found('رسالة فی علم الکلام للمحقق', $text));
        $this->assertFalse(TextAnchor::found('نسخة', 'متن دیگری بی آن کلمه'));

        [$url, $link] = $this->page();
        $writer = $this->user();
        $this->actingAs($writer);
        $note = $this->write($link, true);
        $noteLink = NoteLink::where('note_id', $note['id'])->sole();
        DB::table('source_pages')->where('source_volume_id', $link['id'])->update(['text' => 'متن تازه‌ای که آن تکه را ندارد، ولی جملۀ دیگری دارد']);
        $this->artisan('desk:check-anchors')->assertSuccessful();
        $this->assertTrue($noteLink->fresh()->lost);

        // the writer chooses the new place; a public note waits for review again
        $this->patchJson(route('desk.notes.reanchor', [$note['id'], $noteLink->id]), ['anchor' => ['quote' => 'جملۀ دیگری دارد', 'prefix' => 'ولی', 'suffix' => '']])
            ->assertOk()->assertJson(['public' => 'pending']);
        $this->assertSame(['جملۀ دیگری دارد', false], [$noteLink->fresh()->quote, $noteLink->fresh()->lost]);
        $this->actingAs($this->user())->patchJson(route('desk.notes.reanchor', [$note['id'], $noteLink->id]), ['anchor' => ['quote' => 'متن']])->assertNotFound();
    }

    public function test_a_reviewer_makes_a_public_note_a_suggestion_in_its_writers_name(): void
    {
        [$url, $link] = $this->page();
        $writer = $this->user();
        $note = $this->actingAs($writer)->write($link, true);
        $code = \App\Models\SourceVolume::find($link['id'])->source->code;

        $reviewer = $this->user('admin');
        $this->actingAs($reviewer)->get(route('admin.notes.index'))->assertSee('data-note-suggest', false)->assertSee('value="' . $code . '"', false);
        $this->post(route('admin.notes.suggest', $note['id']), ['type' => 'manuscript', 'ref' => '/manuscripts/999999999'])->assertSessionHasErrors('ref');
        $this->post(route('admin.notes.suggest', $note['id']), ['type' => 'source', 'ref' => $code])->assertRedirect();

        $suggestion = FieldSuggestion::where('payload->from_note', $note['id'])->sole();
        $this->assertSame([\App\Models\Source::class, $writer->id, 'note', 'observation', 'pending', 'ع. پژوهشگر'],
            [$suggestion->suggestable_type, $suggestion->user_id, $suggestion->kind, $suggestion->field_name, $suggestion->status, $suggestion->credit_name]);
        $this->assertStringContainsString('نسخة بخط المؤلف', $suggestion->payload['text']);
        $this->assertStringContainsString('ص ۴۱', (string) $suggestion->rationale_citation);
        $this->get(route('admin.notes.index'))->assertSee(route('admin.suggestions.show', $suggestion->id), false);

        // one who may review notes but not suggestions cannot
        $this->actingAs($writer)->post(route('admin.notes.suggest', $note['id']), ['type' => 'source', 'ref' => $code])->assertForbidden();
    }
}
