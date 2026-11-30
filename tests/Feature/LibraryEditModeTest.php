<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A library's short name, other names and logo in the edit mode of its page (step 14.476), with the permission of the
 * panel's library section.
 */
class LibraryEditModeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function library(array $attributes = []): Library
    {
        return Library::create($attributes + ['name' => 'آزمایشی' . uniqid(), 'full_name' => 'کتابخانۀ آزمایشی ویرایش', 'city' => 'شهر آزمایشی', 'slug' => 'lib-edit-' . uniqid()]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
    }

    /** A real PNG of $w×$h: fake()->image() needs GD, which the app image does not have. */
    private function png(int $w = 1, int $h = 1): UploadedFile
    {
        $chunk = fn ($type, $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $raw = str_repeat("\0" . str_repeat("\0\0\0\0", $w), $h);
        $bytes = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('logo.png', $bytes);
    }

    public function test_the_names_and_logo_pencils_are_for_the_library_section_only()
    {
        $library = $this->library(['aliases' => ['نام دیگر یک']]);
        $this->actingAs($this->user('editor'))->get(route('libraries.show', $library))->assertOk()
            ->assertSee('data-inline-key="library.' . $library->id . '.name+aliases"', false)
            ->assertSee('data-inline-key="library.' . $library->id . '.logo+logo_on_dark"', false);
        $this->actingAs($this->user('user'))->get(route('libraries.show', $library))->assertOk()
            ->assertDontSee('data-inline-key="library.', false);
    }

    public function test_other_names_are_saved_one_per_line_and_a_rename_reaches_the_copies()
    {
        $library = $this->library(['aliases' => ['کهنه']]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی ویرایش کتابخانه', 'clean_title' => 'اثر آزمایشی ویرایش کتابخانه', 'slug' => 'work-lib-edit-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'library' => $library->name, 'city' => $library->city, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        $this->actingAs($this->user('editor'));

        $res = $this->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => [
            'name' => 'نام تازه' . uniqid(), 'aliases' => " یکم \n\nدوم\nیکم\r\nسوم ",
        ]])->assertOk()->assertJsonPath('values.aliases', "یکم\nدوم\nسوم");

        $library->refresh();
        $this->assertSame(['یکم', 'دوم', 'سوم'], $library->aliases);
        $this->assertSame($library->name, $copy->fresh()->library);

        // emptied, the list is none; taken back, the old names and name return
        $this->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['aliases' => '  ']])->assertOk();
        $this->assertNull($library->fresh()->aliases);
        $this->postJson(route('admin.suggestions.direct-edit.undo', AuditLog::latest('id')->first()))->assertOk();
        $this->postJson(route('admin.suggestions.direct-edit.undo', $res->json('log_id')))->assertOk();
        $this->assertSame(['کهنه'], $library->fresh()->aliases);
        $this->assertSame($library->fresh()->name, $copy->fresh()->library);
    }

    public function test_a_logo_is_uploaded_replaced_and_taken_back_in_place()
    {
        $library = $this->library();
        $this->actingAs($this->user('editor'));

        $first = $this->post(route('admin.inline.logo'), ['id' => $library->id, 'logo' => $this->png(4, 2), 'logo_on_dark' => '1'], ['Accept' => 'application/json'])
            ->assertOk()->json('log_id');
        $library->refresh();
        $this->assertNotNull($library->logo_url);
        $this->assertSame([4, 2, true], [$library->logo_width, $library->logo_height, $library->logo_on_dark]);
        $firstPath = $library->logo_path;

        // a new image keeps the old file, so the change can be taken back
        $second = $this->post(route('admin.inline.logo'), ['id' => $library->id, 'logo' => $this->png(), 'logo_on_dark' => '1'], ['Accept' => 'application/json'])
            ->assertOk()->json('log_id');
        $this->assertNotSame($firstPath, $library->fresh()->logo_path);
        Storage::disk('public')->assertExists($firstPath);
        $this->postJson(route('admin.suggestions.direct-edit.undo', $second))->assertOk();
        $this->assertSame($firstPath, $library->fresh()->logo_path);
        $this->assertNotNull($library->fresh()->logo_url);

        // removed
        $this->post(route('admin.inline.logo'), ['id' => $library->id, 'remove_logo' => '1', 'logo_on_dark' => '0'], ['Accept' => 'application/json'])->assertOk();
        $this->assertNull($library->fresh()->logo_url);
        $this->assertNotNull($first);
    }

    public function test_svg_and_strangers_are_refused()
    {
        $library = $this->library();
        $this->actingAs($this->user('editor'))
            ->post(route('admin.inline.logo'), ['id' => $library->id, 'logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('logo');
        $this->actingAs($this->user('user'))
            ->post(route('admin.inline.logo'), ['id' => $library->id, 'logo' => $this->png()], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->actingAs($this->user('user'))
            ->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['aliases' => 'x']])
            ->assertForbidden();
        $this->assertNull($library->fresh()->logo_path);
    }
}
