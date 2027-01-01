<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\AuditLog;
use App\Models\Entity;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Statement;
use App\Models\User;
use App\Models\Work;
use App\Statements\Projector;
use App\Statements\Readers\ReviewedFill;
use App\Statements\Refresh;
use App\Statements\Registry;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.873 (backlog item 206, step 7 of the phase 2 plan): a reviewer's decision about a copy's scribe is in the
 * statements in the same request, and with the scribe at the stage «live» the copy's page shows it at once, with the
 * columns laid out from the statements.
 */
class StatementDecidedTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->admin = User::firstOrCreate(['email' => 'sd-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->forceFill(['role' => 'admin', 'email_verified_at' => now()])->save();
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name . ' ' . uniqid(), 'normalized_name' => $name, 'slug' => 'sd-' . uniqid(), 'is_scribe' => true]);
    }

    private function copy(array $columns = []): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر تصمیم ' . uniqid(), 'clean_title' => 'اثر تصمیم', 'slug' => 'sd-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create($columns + ['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        // the statements as the nightly sweep left them before the decision
        (new \App\Statements\Readers\RecordFill())->scribes([$copy->id]);
        (new Refresh())->entity(Entity::for($copy));

        return $copy;
    }

    private function approveScribe(Manuscript $copy, string $name, ?Person $person = null, ?string $pick = null): void
    {
        $this->suggestJson(['type' => SuggestionRegistry::typeKey(Manuscript::class), 'id' => $copy->id, 'kind' => 'field', 'field_name' => 'scribe_name',
            'suggested_value' => $name, 'rationale_citation' => 'ترقیمه'] + ($person ? ['person_id' => $person->id] : []))->assertOk();
        $suggestion = FieldSuggestion::where('suggestable_type', Manuscript::class)->where('suggestable_id', $copy->id)->where('status', 'pending')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/suggestions/{$suggestion->id}/approve", ['applied_value' => $name,
            'revision_category' => 'scholarly_correction', 'previous_standing' => 'superseded', 'public_note' => 'ترقیمه چنین می‌گوید', 'person_pick' => $pick ?? ($person ? 'p:' . $person->id : 'text')])->assertRedirect('/admin/suggestions');
    }

    /** What the copy's page shows beside «کاتب» (the page also lists the suggestion's history, with the old name). */
    private function scribeOnPage(Manuscript $copy): string
    {
        $html = $this->get(route('manuscripts.show', $copy))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<dt[^>]*>کاتب</dt>\s*<dd[^>]*>(.*?)<button~su', $html, $m));

        return trim(strip_tags($m[1]));
    }

    private function inEffect(Manuscript $copy): array
    {
        return Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->where('status', Statement::STATUS_ACCEPTED)->pluck('value_key')->all();
    }

    public function test_an_approved_scribe_is_in_the_statements_before_the_request_ends(): void
    {
        $old = $this->person('کاتب پیشین');
        $new = $this->person('محمد کاتب');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);

        $this->approveScribe($copy, $new->name, $new);

        // today's writer wrote the columns (the stage «shadow»), and the statements already say the same
        $this->assertSame($new->id, $copy->fresh()->scribe_id);
        $this->assertSame(['e:' . Entity::for($new)->id], $this->inEffect($copy));
        $this->assertSame(1, Attestation::query()->standing()->where('method', ReviewedFill::MANUAL)->where('subject_entity_id', Entity::for($copy)->id)->count());
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
        $this->assertSame(0, AuditLog::query()->where('action', 'projection')->count());
    }

    public function test_with_the_scribe_live_the_copys_page_shows_the_decision_at_once(): void
    {
        config(['statements.live' => ['scribe']]);
        $old = $this->person('کاتب پیشین');
        $new = $this->person('محمد کاتب');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);

        $this->approveScribe($copy, $new->name, $new);

        $this->assertSame(['e:' . Entity::for($new)->id], $this->inEffect($copy));
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
        $this->assertSame([$new->id], DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', 'scribe')->pluck('person_id')->all());
        $shown = $this->scribeOnPage($copy->fresh());
        $this->assertStringContainsString($new->name, $shown);
        // the name the source wrote is no longer the scribe of the row; it stays under it as the source's own words (step 14.977)
        $this->assertStringNotContainsString($old->name, \Illuminate\Support\Str::before($shown, 'در مأخذ:'));
        $this->assertStringContainsString($old->name, \Illuminate\Support\Str::after($shown, 'در مأخذ:'));

        // a second decision, another person: the first one gives way
        $third = $this->person('عبدالله تفرشی');
        $this->approveScribe($copy, $third->name, $third);

        $this->assertSame($third->id, $copy->fresh()->scribe_id);
        $this->assertSame(['e:' . Entity::for($third)->id], $this->inEffect($copy));
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
        $shown = $this->scribeOnPage($copy->fresh());
        $this->assertStringContainsString($third->name, $shown);
        $this->assertStringNotContainsString($new->name, $shown);
    }

    private function rollBack(Manuscript $copy): void
    {
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)->where('action', 'verify')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
    }

    public function test_a_rolled_back_decision_leaves_the_statements_in_the_same_request(): void
    {
        $old = $this->person('کاتب پیشین');
        $new = $this->person('محمد کاتب');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        $this->approveScribe($copy, $new->name, $new);

        $this->rollBack($copy);

        $this->assertSame($old->id, $copy->fresh()->scribe_id);
        // nothing is accepted any more: the source's saying is in effect as before the decision
        $this->assertSame([], $this->inEffect($copy));
        $this->assertSame(0, Attestation::query()->standing()->where('method', ReviewedFill::MANUAL)->where('subject_entity_id', Entity::for($copy)->id)->count());
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
    }

    public function test_with_the_scribe_live_a_rollback_shows_on_the_page_at_once(): void
    {
        config(['statements.live' => ['scribe']]);
        $old = $this->person('کاتب پیشین');
        $new = $this->person('محمد کاتب');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        $this->approveScribe($copy, $new->name, $new);
        $this->assertStringContainsString($new->name, $this->scribeOnPage($copy->fresh()));

        $this->rollBack($copy);

        $this->assertSame($old->id, $copy->fresh()->scribe_id);
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
        $shown = $this->scribeOnPage($copy->fresh());
        $this->assertStringContainsString($old->name, $shown);
        $this->assertStringNotContainsString($new->name, $shown);
    }

    public function test_a_name_kept_without_its_link_names_no_person_on_the_record_or_in_the_statements(): void
    {
        config(['statements.live' => ['scribe']]);
        $old = $this->person('کاتب پیشین');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        $old->recountContributions();

        // «text» corrects the record's wording and keeps the person
        $this->approveScribe($copy, 'کاتب پیشین اصفهانی');
        $this->assertSame([$old->id, 'کاتب پیشین اصفهانی'], [$copy->fresh()->scribe_id, $copy->fresh()->scribe_name]);

        // «unlink» says the scribe is this name and no person of the table
        $this->approveScribe($copy, 'عبدالله بن حسین تفرشی', pick: 'unlink');

        $copy->refresh();
        $this->assertSame([null, 'عبدالله بن حسین تفرشی'], [$copy->scribe_id, $copy->scribe_name]);
        $this->assertSame(0, DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', 'scribe')->whereNotNull('person_id')->count());
        $this->assertSame(0, $old->fresh()->manuscripts_count);
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
        $this->assertSame(1, Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->where('status', Statement::STATUS_ACCEPTED)
            ->where('value_key', 'like', 'n:%')->count());
        $shown = $this->scribeOnPage($copy);
        $this->assertStringContainsString('عبدالله بن حسین تفرشی', $shown);
        $this->assertStringNotContainsString('کاتب پیشین', \Illuminate\Support\Str::before($shown, 'در مأخذ:'));

        // and its rollback brings the person back
        $this->rollBack($copy);
        $this->assertSame($old->id, $copy->fresh()->scribe_id);
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
    }

    public function test_a_suggestion_kept_as_another_opinion_is_in_the_statements_at_once_and_leaves_them_when_adopted(): void
    {
        $old = $this->person('کاتب پیشین');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        $this->suggestJson(['type' => SuggestionRegistry::typeKey(Manuscript::class), 'id' => $copy->id, 'kind' => 'field', 'field_name' => 'scribe_name',
            'suggested_value' => 'عبدالله تفرشی', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $suggestion = FieldSuggestion::where('suggestable_id', $copy->id)->where('status', 'pending')->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->post("/admin/suggestions/{$suggestion->id}/approve", ['applied_value' => 'عبدالله تفرشی', 'outcome' => 'alternative',
            'public_note' => 'با سپاس؛ به‌عنوان قول دیگر ثبت شد.'])->assertSessionHasNoErrors();

        // the record is as it was, and the other opinion stands beside it
        $this->assertSame('alternative', $suggestion->fresh()->standing);
        $this->assertSame($old->id, $copy->fresh()->scribe_id);
        $entity = Entity::for($copy);
        $said = Attestation::query()->standing()->where('method', ReviewedFill::SUGGESTED)->where('subject_entity_id', $entity->id)->sole();
        $this->assertSame([Attestation::KIND_USER, $suggestion->id], [$said->kind, $said->suggestion_id]);
        $this->assertSame(Statement::STATUS_ALTERNATIVE, Statement::query()->findOrFail($said->statement_id)->status);
        $this->assertSame([], (new Projector())->differences($entity));

        // a second reading writes nothing
        $tally = (new ReviewedFill())->readings();
        $this->assertSame([0, 0, 0], [$tally['attested'], $tally['judged'], $tally['withdrawn']]);

        // no longer «قول دیگر»: its saying and the verdict on it go
        $suggestion->fresh()->update(['standing' => 'superseded']);
        $this->assertSame(0, Attestation::query()->standing()->where('method', ReviewedFill::SUGGESTED)->count());
        $this->assertSame(0, Statement::query()->where('subject_entity_id', $entity->id)->where('status', Statement::STATUS_ALTERNATIVE)->count());
        $this->assertSame($old->id, $copy->fresh()->scribe_id);
    }
}
