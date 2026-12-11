<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A name has a form of its own in each language (backlog item 138, step 14.657, docs/plans/i18n-suggestions.md): on a
 * page of a language the suggestion form shows that form, the suggestion is about it, and approving it leaves the
 * other language's form as it is.
 */
class SuggestionLocalFormsTest extends TestCase
{
    private Person $person;

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['locales.supported.ar.status' => 'public']);
        Notification::fake();
        $this->person = Person::create(['name' => 'شریف رضی آزمون', 'normalized_name' => 'شریف رضی آزمون', 'slug' => 'lf-' . uniqid(),
            'aliases' => ['سید رضی آزمون'], 'name_ar' => 'الشريف الرضي', 'name_ar_source' => Person::NAME_RULE,
            'aliases_ar' => ['سید رضی آزمون' => 'السيد الرضي']]);
        $this->member = User::create(['name' => 'باحث', 'email' => 'lf-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $this->member->markEmailAsVerified();
        $this->admin = User::create(['name' => 'داور', 'email' => 'lf-admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->markEmailAsVerified();
    }

    private function suggest(string $prefix, string $field, string $value, ?Person $person = null): FieldSuggestion
    {
        $person ??= $this->person;
        $this->actingAs($this->member)->postJson($prefix . '/suggestions', ['type' => 'person', 'id' => $person->id, 'kind' => 'field',
            'field_name' => $field, 'suggested_value' => $value, 'rationale_citation' => 'الأعلام للزركلي، ج ٦'])->assertOk();

        return FieldSuggestion::latest('id')->first();
    }

    /** What the page hands the suggestion form: @js writes it as JSON.parse('…') in the x-data attribute. */
    private function deskConfig(string $path): array
    {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match("/suggestDesk\\(JSON\\.parse\\('(.*?)'\\)\\)/s", $html, $m);

        return json_decode((string) json_decode('"' . html_entity_decode($m[1] ?? '', ENT_QUOTES) . '"'), true) ?? [];
    }

    public function test_the_form_of_an_arabic_page_holds_the_arabic_name_and_not_the_persian_one(): void
    {
        $config = $this->deskConfig('/ar/people/' . rawurlencode($this->person->getRouteKey()));
        $name = $config['fields']['name'] ?? null;

        $this->assertNotNull($name, 'the desk config of the page');
        $this->assertSame('الشريف الرضي', $name['current']);
        $this->assertSame('الشريف الرضي', $name['prefill']);
        $alias = collect($config['fields'])->first(fn ($f, $key) => str_starts_with($key, 'alias_') && $key !== 'alias_new');
        $this->assertSame('السيد الرضي', $alias['prefill']);
        $this->assertStringContainsString('السيد الرضي', $alias['label']);
        $this->assertStringNotContainsString('سید رضی', json_encode($config['fields'], JSON_UNESCAPED_UNICODE));

        // ...and the Persian page the Persian one, as before
        $this->assertSame('شریف رضی آزمون', $this->deskConfig('/people/' . rawurlencode($this->person->getRouteKey()))['fields']['name']['prefill']);
    }

    public function test_a_suggestion_keeps_its_language_and_both_forms(): void
    {
        $s = $this->suggest('/ar', 'name', 'الشريف الرضي الموسوي');

        $this->assertSame('ar', $s->locale);
        $this->assertSame('الشريف الرضي', $s->current_value);
        $this->assertSame('شریف رضی آزمون', $s->payload['other_current']);

        $fa = $this->suggest('', 'name', 'شریف رضی موسوی');
        $this->assertNull($fa->locale);
        $this->assertSame('شریف رضی آزمون', $fa->current_value);
        $this->assertArrayNotHasKey('other_current', (array) $fa->payload);
    }

    public function test_approving_an_arabic_suggestion_writes_the_arabic_form_alone_and_can_be_taken_back(): void
    {
        $s = $this->suggest('/ar', 'name', 'الشريف الرضي الموسوي');

        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk()
            ->assertSee('نوشته در صفحۀ', false)->assertSee('شریف رضی آزمون');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => 'الشريف الرضي الموسوي', 'outcome' => 'adopt'])
            ->assertSessionHasNoErrors();

        $person = $this->person->fresh();
        $this->assertSame('شریف رضی آزمون', $person->name);
        $this->assertSame('الشريف الرضي الموسوي', $person->name_ar);
        $this->assertSame(Person::NAME_MANUAL, $person->name_ar_source);
        $this->assertSame(['ar'], $s->fresh()->resolution['forms']);

        // the correction is of the Arabic page's history, not of the Persian one
        app()->setLocale('ar');
        $this->assertTrue(FieldSuggestion::ofThisLanguage()->whereKey($s->id)->exists());
        app()->setLocale('fa');
        $this->assertFalse(FieldSuggestion::ofThisLanguage()->whereKey($s->id)->exists());

        $log = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->latest('id')->first();
        $this->actingAs($this->admin)->post(route('admin.audit-logs.rollback', $log))->assertSessionHasNoErrors();
        $person->refresh();
        $this->assertSame('الشريف الرضي', $person->name_ar);
        $this->assertSame(Person::NAME_RULE, $person->name_ar_source);
    }

    public function test_another_name_is_corrected_in_arabic_under_its_persian_key(): void
    {
        $field = \App\Suggestions\SuggestionRegistry::aliasName('سید رضی آزمون');
        $s = $this->suggest('/ar', $field, 'السيد الشريف الرضي');
        $this->assertSame('السيد الرضي', $s->current_value);

        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => 'السيد الشريف الرضي', 'outcome' => 'adopt'])
            ->assertSessionHasNoErrors();

        $person = $this->person->fresh();
        $this->assertSame(['سید رضی آزمون'], $person->aliases);
        $this->assertSame(['سید رضی آزمون' => 'السيد الشريف الرضي'], $person->aliases_ar);

        // the whole list: its writing changes, the names themselves do not
        $list = $this->suggest('/ar', 'aliases', "السيد الرضي\nأبو الحسن");
        $this->assertSame('السيد الشريف الرضي', $list->current_value);
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $list), ['applied_value' => "السيد الرضي\nأبو الحسن", 'outcome' => 'adopt'])
            ->assertSessionHasErrors('applied_value');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $list), ['applied_value' => 'السيد الرضي', 'outcome' => 'adopt'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['سید رضی آزمون' => 'السيد الرضي'], $this->person->fresh()->aliases_ar);
        $this->assertSame(['سید رضی آزمون'], $this->person->fresh()->aliases);
    }

    public function test_a_library_full_name_is_corrected_in_arabic_as_its_translation(): void
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمون صورت', 'full_name' => 'کتابخانۀ بزرگ آزمون صورت', 'slug' => 'lf-lib-' . uniqid(), 'city' => 'قم']);
        $this->actingAs($this->member)->postJson('/ar/suggestions', ['type' => 'library', 'id' => $library->id, 'kind' => 'field',
            'field_name' => 'full_name', 'suggested_value' => 'المكتبة الكبرى', 'rationale_citation' => 'موقع المكتبة'])->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame('ar', $s->locale);

        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => 'المكتبة الكبرى', 'outcome' => 'adopt'])
            ->assertSessionHasNoErrors();
        \App\Support\Translations::forget();
        $library->refresh();
        $this->assertSame('کتابخانۀ بزرگ آزمون صورت', $library->full_name);
        $this->assertSame('المكتبة الكبرى', $library->tr('full_name', 'ar'));

        $log = AuditLog::where('auditable_type', Library::class)->where('auditable_id', $library->id)->latest('id')->first();
        $this->actingAs($this->admin)->post(route('admin.audit-logs.rollback', $log))->assertSessionHasNoErrors();
        \App\Support\Translations::forget();
        $this->assertNull($library->fresh()->written('full_name', 'ar'));
    }

    public function test_a_field_with_one_form_is_written_as_before_and_the_picker_names_people_in_the_page_language(): void
    {
        $s = $this->suggest('/ar', 'bio_notes', 'من أعلام القرن الرابع');
        $this->assertSame('ar', $s->locale);
        $this->assertArrayNotHasKey('other_current', (array) $s->payload);
        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk()->assertSee('باید به زبان خودِ این فیلد باشد', false);

        $names = fn (string $url) => collect($this->actingAs($this->member)->getJson($url)->assertOk()->json())->pluck('name')->all();
        $this->assertContains('الشريف الرضي', $names('/ar/api/suggestions/people?q=' . urlencode('شریف رضی')));
        $this->assertContains('شریف رضی آزمون', $names('/api/suggestions/people?q=' . urlencode('شریف رضی')));
    }

    public function test_a_reviewer_direct_edit_on_an_arabic_page_edits_the_arabic_form(): void
    {
        $this->actingAs($this->admin)->postJson(route('admin.suggestions.direct-edit'), ['type' => 'person', 'id' => $this->person->id,
            'field_name' => 'name', 'suggested_value' => 'الشريف الرضي البغدادي', 'locale' => 'ar'])
            ->assertOk()->assertJsonPath('field.prefill', 'الشريف الرضي البغدادي');

        $person = $this->person->fresh();
        $this->assertSame('شریف رضی آزمون', $person->name);
        $this->assertSame('الشريف الرضي البغدادي', $person->name_ar);
        $this->assertSame(Person::NAME_MANUAL, $person->name_ar_source);

        // ...and on a Persian page the Persian one, as before
        $this->actingAs($this->admin)->postJson(route('admin.suggestions.direct-edit'), ['type' => 'person', 'id' => $this->person->id,
            'field_name' => 'name', 'suggested_value' => 'شریف رضی بغدادی', 'locale' => 'fa'])->assertOk();
        $this->assertSame('شریف رضی بغدادی', $this->person->fresh()->name);
        $this->assertSame('الشريف الرضي البغدادي', $this->person->fresh()->name_ar);
    }
}
