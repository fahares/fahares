<?php

namespace Tests\Feature;

use App\Auth\HeldCredit;
use App\Models\Note;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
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
}
