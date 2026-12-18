<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Cataloger;
use App\Models\FieldSuggestion;
use App\Models\Subject;
use App\Models\User;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Step 14.689 (backlog item 193, docs/plans/suggest-everything.md): a subject's page and a cataloger's page, which had no
 * suggestion at all, take them like the other record pages. For each field: the button is on the page, a suggestion is
 * stored, the approval changes the data, the page shows it, and the audit log's rollback puts the earlier value back.
 */
class SubjectCatalogerSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->member = User::create(['name' => 'پژوهشگر', 'email' => 'sc-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $this->member->markEmailAsVerified();
        $this->admin = User::create(['name' => 'داور', 'email' => 'sc-admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->markEmailAsVerified();
    }

    private function subject(array $attributes = []): Subject
    {
        return Subject::create($attributes + ['name' => 'موضوع آزمون ' . uniqid(), 'slug' => 'sc-s-' . uniqid()]);
    }

    private function cataloger(array $attributes = []): Cataloger
    {
        $name = $attributes['name'] ?? 'فهرست‌نگار آزمون ' . uniqid();

        return Cataloger::create($attributes + ['name' => $name, 'slug' => Cataloger::uniqueSlug($name)]);
    }

    private function suggest(Model $record, string $field, ?string $value, string $prefix = '')
    {
        return $this->actingAs($this->member)->postJson($prefix . '/suggestions', ['type' => SuggestionRegistry::typeKey($record::class), 'id' => $record->id,
            'kind' => 'field', 'field_name' => $field, 'suggested_value' => $value, 'rationale_citation' => 'مأخذ آزمون']);
    }

    private function approve(Model $record): FieldSuggestion
    {
        $s = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->id)->where('status', 'pending')->latest('id')->firstOrFail();
        // the reviewer's page shows it
        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => $s->suggested_value, 'revision_category' => 'scholarly_correction'])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('approved', $s->fresh()->status);

        return $s;
    }

    private function rollback(Model $record): void
    {
        $log = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->id)->where('action', 'verify')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
    }

    private function button(string $field): string
    {
        return 'data-suggest-field="' . $field . '"';
    }

    /** What the page hands the suggestion form: @js writes it as JSON.parse('…') in the x-data attribute. */
    private function deskConfig(string $path): array
    {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match("/suggestDesk\\(JSON\\.parse\\('(.*?)'\\)\\)/s", $html, $m);

        return json_decode((string) json_decode('"' . html_entity_decode($m[1] ?? '', ENT_QUOTES) . '"'), true) ?? [];
    }

    public function test_a_subjects_name_and_description_are_fields(): void
    {
        $subject = $this->subject(['name' => 'کلام آزمون']);
        $url = route('subjects.show', $subject);
        $this->get($url)->assertOk()->assertSee($this->button('name'), false)->assertSee($this->button('description'), false)
            ->assertSee('suggestDesk', false);

        $this->suggest($subject, 'description', 'دانش عقاید دینی.')->assertOk();
        $this->assertNull(FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($subject);
        $this->assertSame('دانش عقاید دینی.', $subject->fresh()->description);
        $this->get($url)->assertSee('دانش عقاید دینی.');
        $this->rollback($subject);
        $this->assertNull($subject->fresh()->description);

        $this->suggest($subject, 'name', 'علم کلام آزمون')->assertOk();
        $this->assertSame('کلام آزمون', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($subject);
        $this->assertSame('علم کلام آزمون', $subject->fresh()->name);
        $this->get(route('subjects.show', $subject->fresh()))->assertSee('علم کلام آزمون');
        $this->rollback($subject);
        $this->assertSame('کلام آزمون', $subject->fresh()->name);

        // the name may not be emptied
        $this->suggest($subject, 'name', '')->assertStatus(422);
    }

    public function test_on_the_arabic_page_a_subjects_name_is_its_arabic_form(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $subject = $this->subject(['name' => 'تفسیر آزمون']);
        $subject->setTranslation('name', 'ar', 'التفسير التجريبي');

        $config = $this->deskConfig('/ar/subjects/' . rawurlencode($subject->getRouteKey()));
        $this->assertSame('التفسير التجريبي', $config['fields']['name']['prefill'] ?? null);

        $s = $this->suggest($subject, 'name', 'علم التفسير', '/ar')->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame('ar', $s->locale);
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => 'علم التفسير', 'outcome' => 'adopt'])
            ->assertSessionHasNoErrors();

        // the Persian name stays; the Arabic page shows the approved form
        $subject = $subject->fresh();
        $this->assertSame('تفسیر آزمون', $subject->name);
        $this->assertSame('علم التفسير', $subject->written('name', 'ar'));
        $this->rollback($subject);
        $this->assertSame('التفسير التجريبي', $subject->fresh()->written('name', 'ar'));
    }

    /** Step 14.696's Arabic writing of the name is what a suggestion on the Arabic page is about. */
    public function test_on_the_arabic_page_a_catalogers_name_is_its_arabic_writing(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $cataloger = $this->cataloger(['name' => 'عبدالله آزمون‌پژوه', 'name_ar' => 'عبد الله آزمون بژوه', 'name_ar_source' => 'manual']);

        $config = $this->deskConfig('/ar/catalogers/' . rawurlencode($cataloger->getRouteKey()));
        $this->assertSame('عبد الله آزمون بژوه', $config['fields']['name']['prefill'] ?? null);

        $this->suggest($cataloger, 'name', 'عبدالله آزمون بجوه', '/ar')->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame('ar', $s->locale);
        $this->assertSame('عبد الله آزمون بژوه', $s->current_value);
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => 'عبدالله آزمون بجوه', 'outcome' => 'adopt'])
            ->assertSessionHasNoErrors();

        // the Persian name stays; the Arabic page shows the approved writing
        $cataloger = $cataloger->fresh();
        $this->assertSame('عبدالله آزمون‌پژوه', $cataloger->name);
        $this->assertSame('عبدالله آزمون بجوه', $cataloger->name_ar);
        $this->assertSame('manual', $cataloger->name_ar_source);
        $this->rollback($cataloger);
        $this->assertSame('عبد الله آزمون بژوه', $cataloger->fresh()->name_ar);

        // a suggestion on the Persian page is about the Persian name, and leaves the Arabic one
        $this->suggest($cataloger, 'name', 'عبدالله آزمون‌پژوه تهرانی')->assertOk();
        $this->approve($cataloger);
        $this->assertSame('عبدالله آزمون‌پژوه تهرانی', $cataloger->fresh()->name);
        $this->assertSame('عبد الله آزمون بژوه', $cataloger->fresh()->name_ar);
    }

    public function test_a_catalogers_name_years_and_bio_are_fields(): void
    {
        $cataloger = $this->cataloger(['name' => 'عبدالله آزمون', 'bio' => 'زندگی‌نامۀ کوتاه.', 'death_year_solar' => 1390]);
        $url = route('catalogers.show', $cataloger);
        $page = $this->get($url)->assertOk();
        foreach (['name', 'bio', 'birth_year_solar', 'death_year_solar', 'birth_year_hijri', 'death_year_hijri', 'specialty', 'birth_place',
            'death_place', 'resting_place', 'sources', 'institutions', 'major_catalogs', 'links'] as $field) {
            $page->assertSee($this->button($field), false);
        }

        $this->suggest($cataloger, 'death_year_solar', '۱۳۹۱')->assertOk();
        $this->assertSame('1390', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($cataloger);
        $this->assertSame(1391, $cataloger->fresh()->death_year_solar);
        $this->get($url)->assertSee('۱۳۹۱');
        $this->rollback($cataloger);
        $this->assertSame(1390, $cataloger->fresh()->death_year_solar);

        $this->suggest($cataloger, 'bio', 'زندگی‌نامۀ کامل‌تر.')->assertOk();
        $this->approve($cataloger);
        $this->get($url)->assertSee('زندگی‌نامۀ کامل‌تر.');
        $this->rollback($cataloger);
        $this->assertSame('زندگی‌نامۀ کوتاه.', $cataloger->fresh()->bio);

        $this->suggest($cataloger, 'name', '')->assertStatus(422);
    }

    public function test_a_catalogers_profile_in_metadata_is_corrected_key_by_key(): void
    {
        $cataloger = $this->cataloger(['bio' => 'زندگی‌نامه.', 'metadata' => ['specialty' => 'نسخه‌شناسی', 'institutions' => ['کتابخانۀ آزمون'],
            'sources' => ['رکورد آزمون', ['title' => 'ویکی‌نور', 'url' => 'https://example.org/a']], 'made_by' => 'import']]);
        $url = route('catalogers.show', $cataloger);

        // a text key of metadata
        $this->suggest($cataloger, 'birth_place', 'اصفهان')->assertOk();
        $this->approve($cataloger);
        $this->assertSame('اصفهان', $cataloger->fresh()->metadata['birth_place']);
        $this->get($url)->assertSee('اصفهان');
        $this->rollback($cataloger);
        $this->assertArrayNotHasKey('birth_place', $cataloger->fresh()->metadata);

        // a list, while the other keys stay
        $this->suggest($cataloger, 'institutions', "کتابخانۀ آزمون\nدانشگاه آزمون")->assertOk();
        $this->assertSame('کتابخانۀ آزمون', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($cataloger);
        $meta = $cataloger->fresh()->metadata;
        $this->assertSame(['کتابخانۀ آزمون', 'دانشگاه آزمون'], $meta['institutions']);
        $this->assertSame(['نسخه‌شناسی', 'import'], [$meta['specialty'], $meta['made_by']]);
        $this->get($url)->assertSee('دانشگاه آزمون');
        $this->rollback($cataloger);
        $this->assertSame(['کتابخانۀ آزمون'], $cataloger->fresh()->metadata['institutions']);

        // the sources, a link after «|» as the panel's form writes them
        $this->suggest($cataloger, 'sources', "رکورد آزمون\nویکی‌نور | https://example.org/a\nhttps://example.org/b")->assertOk();
        $this->assertSame("رکورد آزمون\nویکی‌نور | https://example.org/a", FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($cataloger);
        $this->assertSame(['رکورد آزمون', ['title' => 'ویکی‌نور', 'url' => 'https://example.org/a'], ['title' => 'https://example.org/b', 'url' => 'https://example.org/b']],
            $cataloger->fresh()->metadata['sources']);
        $this->get($url)->assertSee('https://example.org/b', false);

        $this->rollback($cataloger);
        $this->assertSame(['رکورد آزمون', ['title' => 'ویکی‌نور', 'url' => 'https://example.org/a']], $cataloger->fresh()->metadata['sources']);
        $this->assertSame('نسخه‌شناسی', $cataloger->fresh()->metadata['specialty']);
    }

    public function test_the_links_of_a_cataloger_are_a_field_one_to_a_line(): void
    {
        $cataloger = $this->cataloger();
        $this->suggest($cataloger, 'links', 'وبگاه شخصی: https://example.org/me')->assertOk();
        $this->approve($cataloger);
        $this->assertSame('https://example.org/me', $cataloger->fresh()->links[0]['url'] ?? null);
        $this->get(route('catalogers.show', $cataloger))->assertSee('https://example.org/me', false);
        $this->rollback($cataloger);
        $this->assertEmpty($cataloger->fresh()->links);
    }

    public function test_a_note_and_a_general_suggestion_reach_both_pages(): void
    {
        foreach ([$this->subject(), $this->cataloger()] as $record) {
            $this->actingAs($this->member)->postJson('/suggestions', ['type' => SuggestionRegistry::typeKey($record::class), 'id' => $record->id,
                'kind' => 'general', 'suggested_value' => 'دربارۀ کل این صفحه', 'rationale_citation' => 'مأخذ آزمون'])->assertOk();
            $s = FieldSuggestion::latest('id')->first();
            $this->assertSame($record::class, $s->suggestable_type);
            $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk();
        }
        // the reviewer's convert form and the record picker find them by their page links
        $this->assertSame(12, \App\Http\Controllers\Admin\SuggestionController::recordId('subject', 'https://fahares.net/subjects/12-کلام'));
        $subject = $this->subject(['name' => 'منطق آزمون']);
        $this->getJson('/fa/api/suggestions/lookup?type=subject&q=' . urlencode('منطق آزمون'))->assertOk()->assertJsonFragment(['id' => $subject->id]);
    }
}
