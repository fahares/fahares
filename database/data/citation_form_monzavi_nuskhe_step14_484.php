<?php
// step 14.484, backlog item 123: Monzavi's «فهرست نسخه‌های خطی فارسی» (monzavi-nuskhe) is also read where Fankha writes
// «منزوی» alone or «فهرست منزوی»: the form of no citing source in the bibliographies takes config/bibliography.php's
// pattern, as the panel's «ویرایش الگو» would (CitationFormController::run): the works whose strings read otherwise get
// their entries again, and the change is logged with a snapshot, so the panel's history undoes it.
// Run with «php artisan tinker database/data/citation_form_monzavi_nuskhe_step14_484.php < /dev/null»; with
// PREVIEW=1 in the environment it only reports. Run again, it changes nothing.
use App\Models\AuditLog;
use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Sources\CitationFormEditor;
use App\Sources\CitationForms;
use App\Sources\SourceMerger;

$source = Source::where('code', 'monzavi-nuskhe')->firstOrFail();
$form = SourceCitationForm::where('cited_source_id', $source->id)->whereNull('citing_source_id')->where('context', 'bibliography')->firstOrFail();
$regex = config('bibliography.sources.monzavi-nuskhe.pattern');
if ($form->regex === $regex) {
    echo "form #{$form->id} already has the pattern\n";

    return;
}
$editor = app(CitationFormEditor::class);
$patterns = [$form->pattern(), CitationForms::pattern($regex, [])];
$state = fn (SourceCitationForm $f) => collect($f->only(['cited_source_id', 'citing_source_id', 'context', 'names', 'regex', 'options', 'notes', 'examples']))
    ->map(fn ($v, $k) => in_array($k, ['cited_source_id', 'citing_source_id'], true) && $v !== null ? (int) $v : $v)->all();
$show = fn (array $effect) => print(json_encode(collect($effect)->except(['works', 'samples'])->all() + ['works' => count($effect['works'])], JSON_UNESCAPED_UNICODE) . "\n");

if (getenv('PREVIEW')) {
    $effect = $editor->run($source, fn () => $form->update(['regex' => $regex]), $patterns, 'bibliography', 'fankha', dry: true);
    $show($effect);
    foreach ($effect['samples'] as $kind => $rows) {
        foreach (array_slice($rows, 0, 6) as $row) {
            echo "  {$kind}: " . mb_substr($row['text'], 0, 120) . ' → ' . json_encode($row['cite'], JSON_UNESCAPED_UNICODE) . "\n";
        }
    }
    echo "preview: nothing saved\n";

    return;
}

DB::transaction(function () use ($editor, $source, $form, $regex, $patterns, $state, $show) {
    $old = $state($form);
    $effect = $editor->run($source, fn () => $form->update(['regex' => $regex]), $patterns, 'bibliography', 'fankha', dry: false);
    $snapshot = CitationFormEditor::snapshot($effect['works']);
    $effect['queued'] = $effect['works'] ? $editor->sync($effect['works']) : false;
    AuditLog::create([
        'user_id' => null,
        'auditable_type' => SourceCitationForm::class,
        'auditable_id' => $form->id,
        'action' => 'update',
        'old_values' => $old + ($snapshot ? ['snapshot' => SourceMerger::pack($snapshot)] : []),
        'new_values' => $state($form->fresh()) + ['effect' => collect($effect)->only(['read', 'gained', 'taken', 'lost', 'moved', 'other', 'unread', 'queued'])->all()
            + ['works' => count($effect['works'])], 'command' => 'citation_form_monzavi_nuskhe_step14_484'],
    ]);
    $show($effect);
});
SourceMerger::forget([$source->id]);
CitationForms::forget();
