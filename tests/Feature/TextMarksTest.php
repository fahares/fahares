<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\TextMark;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\TextMarks;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** An adopted correction of a record marks the sources' text of its entries (step 14.762, backlog 205 part D). */
class TextMarksTest extends TestCase
{
    private string $tag;

    private Source $source;

    private SourceVolume $volume;

    private Manuscript $copy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = 'حاشیه' . random_int(10000, 99999);
        $this->source = Source::create(['code' => 'tmk-' . uniqid(), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => "فهرستوارۀ {$this->tag}", 'short_name' => "فح {$this->tag}", 'language' => 'fa', 'unit' => 'صفحه', 'volumes_count' => 1,
            'metadata' => ['images' => false]]);
        $this->volume = SourceVolume::create(['source_id' => $this->source->id, 'volume_number' => 2]);
        $work = Work::create(['primary_title' => "اثر {$this->tag}", 'clean_title' => 'اثر', 'slug' => 'tmk-' . uniqid()]);
        $this->copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => '۱۲۳', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'copy_date_raw' => 'جمادی الاول 1205ق', 'copy_date_hijri_year' => 1205]);
    }

    private function entry(string $text, int $page = 41): SourceEntry
    {
        DB::table('source_pages')->insertOrIgnore(['source_volume_id' => $this->volume->id, 'page' => $page, 'text' => "سرصفحه {$this->tag}\n" . $text]);

        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $this->copy->id, 'source_id' => $this->source->id,
            'source_volume_id' => $this->volume->id, 'volume_number' => 2, 'page_start' => $page, 'origin' => SourceEntry::ORIGIN_MATCH,
            'confidence' => 90, 'copy_text' => $text, 'text_status' => SourceEntry::TEXT_AUTO]);
    }

    private function suggest(string $value, string $field = 'copy_date_raw'): FieldSuggestion
    {
        return FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $this->copy->id, 'kind' => 'field',
            'field_name' => $field, 'current_value' => $this->copy->fresh()->$field, 'suggested_value' => $value, 'status' => 'pending',
            'guest_name' => 'مهمان', 'credit_name' => "نامدار {$this->tag}", 'rationale_citation' => 'در برگۀ چاپی چنین است.']);
    }

    private function admin(): User
    {
        $admin = User::create(['name' => 'داور', 'email' => 'tmk-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['email_verified_at' => now()])->save();

        return $admin;
    }

    public function test_the_three_cases_of_an_entry_text(): void
    {
        $corrected = TextMarks::decide('copy_date_raw', 'جمادی الاول 1205ق', '1296ق', 'خط: نسخ، کا: محمد، تا: جمادی الاول ۱۲۰۵ق؛ ۱۲۰ گ');
        $this->assertSame([TextMark::CORRECTED, '۱۲۰۵'], [$corrected['kind'], $corrected['quote']]);
        $this->assertSame('خطنسخکامحمدتاجمادیالاول', $corrected['prefix']);
        $this->assertNull(TextMarks::decide('copy_date_raw', 'جمادی الاول 1205ق', '1296ق', 'تا: ۱۲۹۶ق'));
        $added = TextMarks::decide('copy_date_raw', '', '1296ق', '3. تهران؛ مجلس؛ شماره نسخه: 15091 خط: نسخ');
        $this->assertSame([TextMark::ADDED, '3. تهران؛ مجلس؛ شماره نسخه: 15091 خط:'], [$added['kind'], $added['quote']]);
        // a name: the new one inside the old one is the old one; a list's «surname, name» found by its part
        $this->assertSame(TextMark::CORRECTED, TextMarks::decide('scribe_name', 'محمد صالح جهرمی کاشانی', 'محمد صالح جهرمی', 'کا: محمد صالح جهرمی کاشانی')['kind']);
        $this->assertSame('مجد الدّین بغدادی', TextMarks::decide('author_name', 'مجدالدین بغدادی، محمد', 'نجم الدین رازی', 'السیر و الطیر. از مجد الدّین بغدادی')['quote']);
    }

    public function test_an_approval_marks_each_entry_a_later_one_takes_its_place_and_a_rollback_removes_it(): void
    {
        $old = $this->entry("کا: محمد، تا: جمادی الاول ۱۲۰۵ق {$this->tag}");
        $new = $this->entry("تا: ۱۲۹۶ق {$this->tag}", 42);
        $neither = $this->entry("۶۹) نسخه شماره: ۷۷۹۹ آغاز: بسمله {$this->tag}", 43);
        $empty = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $this->copy->id, 'source_id' => $this->source->id,
            'origin' => SourceEntry::ORIGIN_MATCH, 'confidence' => 90]);
        $admin = $this->admin();
        $first = $this->suggest('1296ق');
        $this->actingAs($admin)->post(route('admin.suggestions.approve', $first), ['applied_value' => '1296ق', 'outcome' => 'adopt'])->assertSessionHasNoErrors();

        $marks = TextMark::where('field_suggestion_id', $first->id)->get()->keyBy('source_entry_id');
        $this->assertEqualsCanonicalizing([$old->id, $neither->id], $marks->keys()->all());
        $this->assertSame([TextMark::CORRECTED, '۱۲۰۵', 41], [$marks[$old->id]->kind, $marks[$old->id]->quote, $marks[$old->id]->page]);
        $this->assertSame([TextMark::ADDED, 43, 'جمادی الاول 1205ق', '1296ق'],
            [$marks[$neither->id]->kind, $marks[$neither->id]->page, $marks[$neither->id]->old_value, $marks[$neither->id]->new_value]);

        // the source's page shows it in the margin under «فهارس», the copy's page under its entry
        $this->get(route('source-pages.show', [$this->source->code, 2, 41]))->assertOk()
            ->assertSee('در فهارس اصلاح شد')->assertSee("به پیشنهاد نامدار {$this->tag}");
        $this->get(route('manuscripts.show', $this->copy))->assertOk()->assertSee('data-text-mark="corrected"', false)->assertSee('data-text-mark="added"', false);

        // a later adopted correction of the field takes the marks' place; an «edit» (a typo) leaves no mark
        $second = $this->suggest('1297ق');
        $this->actingAs($admin)->post(route('admin.suggestions.approve', $second),
            ['applied_value' => '1297ق', 'outcome' => 'adopt', 'previous_standing' => 'superseded', 'public_note' => 'تاریخ درست‌تر.'])->assertSessionHasNoErrors();
        $this->assertSame(0, TextMark::where('field_suggestion_id', $first->id)->count());
        $this->assertSame(3, TextMark::where('field_suggestion_id', $second->id)->count());

        // its rollback removes its marks and gives the demoted one its marks back
        $log = AuditLog::where('action', 'verify')->where('new_values->suggestion_id', $second->id)->sole();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertSame(0, TextMark::where('field_suggestion_id', $second->id)->count());
        $this->assertSame(2, TextMark::where('field_suggestion_id', $first->id)->count());
    }

    public function test_the_command_marks_past_corrections_and_a_dry_run_writes_nothing(): void
    {
        $this->entry("تا: جمادی الاول ۱۲۰۵ق {$this->tag}");
        $s = $this->suggest('1296ق');
        $s->update(['status' => 'approved', 'standing' => 'adopted', 'applied_value' => '1296ق', 'resolution' => ['applied' => true], 'reviewed_at' => now()]);
        // a measure is not a thing a source tells of
        $folios = $this->suggest('۱۲۰', 'folios');
        $folios->update(['status' => 'approved', 'standing' => 'adopted', 'applied_value' => '۱۲۰', 'resolution' => ['applied' => true]]);

        $this->artisan('text-marks:sync')->expectsOutputToContain('1 corrected')->assertSuccessful();
        $this->assertSame(0, TextMark::count());
        $this->artisan('text-marks:sync', ['--write' => true])->assertSuccessful();
        $this->assertSame(1, TextMark::where('field_suggestion_id', $s->id)->count());
        $this->assertSame(0, TextMark::where('field_suggestion_id', $folios->id)->count());
    }
}
