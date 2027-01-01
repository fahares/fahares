<?php

namespace App\Statements\Readers;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Manuscript;
use App\Models\Property;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Refused;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;

/**
 * The decisions about the scribe made before the statement model, as attestations and judgements (backlog item 206,
 * step 14.804; docs/plans/statement-model-phase2.md, step 2).
 *
 * `decisions`: where a reviewer changed the scribe, the record's entry keeps what the record held before (RecordFill,
 * through ScribeRecord), what the record holds now is the saying of the user or reviewer, and a judgement accepts it;
 * where the reviewer emptied the scribe, a judgement rejects what the entry says.
 *
 * `alternatives`: the scribe of a record that was merged away and kept as «قول دیگر» is the saying of that record's
 * own entry, now an entry of the record that stayed, with the judgement «alternative» (the user's decision of 30 Azar
 * 1405).
 *
 * Both run again without writing anything twice.
 */
final class ReviewedFill
{
    public const MANUAL = 'manual';

    public const MERGED = 'merged_record';

    /** A researcher's suggestion that a reviewer kept as another opinion beside the record's value (step 14.906). */
    public const SUGGESTED = 'suggestion';

    public function __construct(private readonly Gateway $gateway = new Gateway(), private readonly ScribeRecord $reader = new ScribeRecord(),
        private readonly Rebuild $rebuild = new Rebuild())
    {
    }

    /**
     * @param  list<int>|null  $ids  only these copies (a decision just made, `Decided`); null for every copy with one
     * @return array{copies: int, attested: int, judged: int, withdrawn: int, refused: array<int, string>}
     */
    public function decisions(bool $dry = false, ?array $ids = null): array
    {
        $tally = ['copies' => 0, 'attested' => 0, 'judged' => 0, 'refused' => []];
        $property = Property::byKey('scribe')->id;
        $decisions = ScribeDecisions::of($ids);
        $tally['withdrawn'] = $dry ? 0 : $this->withdrawn($ids, array_keys($decisions));
        foreach ($decisions as $id => $decision) {
            $copy = Manuscript::query()->find($id);
            if (! $copy) {
                continue;
            }
            $tally['copies']++;
            $now = $this->reader->many([$id], asFirstSaid: false)[$id]['drafts'];
            $entity = Entity::for($copy);
            $standing = Attestation::query()->standing()->where('property_id', $property)->where('subject_entity_id', $entity->id)
                ->where('method', self::MANUAL)->get();
            $people = DB::table('entities')->where('type', Entity::PERSON)->whereIn('record_id', array_filter(array_column($now, 'person_id')) ?: [0])
                ->pluck('id', 'record_id');
            $have = $standing->map(fn (Attestation $a) => RecordFill::signature($a->stance, $a->value_entity_id, $a->value_text, $a->raw_text, $a->certainty,
                $a->hedge_raw, null, null, true))->all();
            $new = array_values(array_filter($now, fn (array $d) => ! in_array(RecordFill::ofDraft(['order' => null, 'named_as' => null] + $d, $people), $have, true)));
            // what an earlier decision said and the record no longer holds: a later decision replaced it (step 14.873)
            $said = array_map(fn (array $d) => RecordFill::ofDraft(['order' => null, 'named_as' => null] + $d, $people), $now);
            $gone = $standing->filter(fn (Attestation $a) => ! in_array(RecordFill::signature($a->stance, $a->value_entity_id, $a->value_text, $a->raw_text,
                $a->certainty, $a->hedge_raw, null, null, true), $said, true));
            if ($dry) {
                $tally['attested'] += count($new);

                continue;
            }
            try {
                DB::transaction(function () use ($id, $copy, $entity, $decision, $now, $new, $gone, $property, &$tally) {
                    $this->replaced($gone, $entity, $decision);
                    (new RecordFill($this->gateway, $this->reader))->scribes([$id]);
                    foreach ($new as $draft) {
                        $arguments = $this->reader->arguments(['order' => null, 'named_as' => null] + $draft, ['entry_id' => null], $id);
                        $arguments['kind'] = $decision['suggestion_id'] ? Attestation::KIND_USER : Attestation::KIND_REVIEWER;
                        $arguments['method'] = self::MANUAL;
                        $arguments['more'] = array_filter(['suggestion_id' => $decision['suggestion_id'], 'reason' => $decision['why']]
                            + array_diff_key($arguments['more'], ['citation_raw' => 0]));
                        $this->gateway->attest(...$arguments);
                        $tally['attested']++;
                    }
                    $this->rebuild->of($entity);
                    $statements = Statement::query()->where('subject_entity_id', $entity->id)->where('property_id', $property)->get();
                    $by = fn (string $method) => Attestation::query()->standing()->whereIn('statement_id', $statements->pluck('id'))
                        ->where('method', $method)->pluck('statement_id')->unique();
                    // what the record holds now is accepted; a scribe the reviewer took away is rejected
                    [$ids, $verdict, $status] = $now !== [] ? [$by(self::MANUAL), Judgement::ACCEPT, Statement::STATUS_ACCEPTED]
                        : [$by(ScribeRecord::METHOD), Judgement::REJECT, Statement::STATUS_REJECTED];
                    foreach ($statements->whereIn('id', $ids)->where('status', '!=', $status) as $statement) {
                        $this->gateway->judge($statement, $verdict, $decision['user_id'], array_filter(['suggestion_id' => $decision['suggestion_id'],
                            'reason' => $decision['why'], 'decided_at' => $decision['decided_at']]));
                        $tally['judged']++;
                    }
                    $this->rebuild->of($entity->fresh());
                });
            } catch (Refused $e) {
                $tally['refused'][$id] = $e->getMessage();
            }
        }

        return $tally;
    }

    /**
     * The copies that hold a reviewer's saying or verdict from a decision and have no decision any more (it was rolled
     * back in the panel, step 14.878): the saying is withdrawn and the verdicts taken back, so the sources speak again.
     * A verdict given on the panel's review page (`via`) is not a decision of the record's columns and stays.
     *
     * @param  list<int>|null  $ids  only these copies; null for every copy
     * @param  list<int>  $decided  the copies that still have a decision
     * @return int how many copies
     */
    private function withdrawn(?array $ids, array $decided): int
    {
        $property = Property::byKey('scribe')->id;
        $entities = Entity::query()->where('type', Entity::MANUSCRIPT)->whereNull('merged_into_id')
            ->when($ids !== null, fn ($q) => $q->whereIn('record_id', $ids ?: [0]))
            ->whereNotIn('record_id', $decided ?: [0])
            ->where(fn ($q) => $q
                ->whereIn('id', Attestation::query()->standing()->where('property_id', $property)->where('method', self::MANUAL)->select('subject_entity_id'))
                // a decision that emptied the scribe left no saying, only the rejection of the source's
                ->orWhereIn('id', Statement::query()->where('property_id', $property)->whereIn('id', Judgement::query()->where('verdict', Judgement::REJECT)
                    ->whereNull('via')->whereNotNull('statement_id')->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))
                    ->select('statement_id'))->select('subject_entity_id')))
            ->get();
        foreach ($entities as $entity) {
            DB::transaction(function () use ($entity, $property) {
                $statements = Statement::query()->where('subject_entity_id', $entity->id)->where('property_id', $property)->pluck('id');
                $verdicts = Judgement::query()->whereIn('statement_id', $statements)->whereIn('verdict', [Judgement::ACCEPT, Judgement::REJECT, Judgement::ALTERNATIVE])
                    ->whereNull('via')->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->get()
                    // the «قول دیگر» of a merged record is the merge's, not the rolled-back decision's
                    ->reject(fn (Judgement $j) => $j->verdict === Judgement::ALTERNATIVE
                        && Attestation::query()->where('statement_id', $j->statement_id)->where('method', self::MERGED)->exists());
                foreach ($verdicts as $judgement) {
                    $this->gateway->takeBack($judgement, $entity, auth()->id(), 'تصمیم بازبین بازگردانده شد');
                }
                foreach (Attestation::query()->standing()->where('property_id', $property)->where('subject_entity_id', $entity->id)
                    ->where('method', self::MANUAL)->get() as $attestation) {
                    $this->gateway->retract($attestation);
                }
                // the record's columns are the source's again
                (new RecordFill($this->gateway, $this->reader))->scribes([$entity->record_id]);
                $this->rebuild->of($entity->fresh());
            });
        }

        return $entities->count();
    }

    /**
     * The sayings of earlier decisions that a later one replaced: the acceptance is taken back, and the saying stays as
     * «قول دیگر» where the reviewer kept it so (the suggestion's standing), else it is withdrawn.
     *
     * @param  \Illuminate\Support\Collection<int, Attestation>  $gone
     */
    private function replaced($gone, Entity $entity, array $decision): void
    {
        foreach ($gone as $attestation) {
            $kept = $attestation->suggestion_id
                && DB::table('field_suggestions')->where('id', $attestation->suggestion_id)->value('standing') === 'alternative';
            $accepted = $attestation->statement_id ? Judgement::query()->where('statement_id', $attestation->statement_id)->where('verdict', Judgement::ACCEPT)
                ->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->get() : collect();
            foreach ($accepted as $judgement) {
                $this->gateway->takeBack($judgement, $entity, $decision['user_id'], 'تصمیم تازۀ بازبین جای آن را گرفت');
            }
            if (! $kept) {
                $this->gateway->retract($attestation);

                continue;
            }
            $this->rebuild->of($entity->fresh());
            $statement = Statement::query()->find($attestation->fresh()->statement_id);
            if ($statement && $statement->status !== Statement::STATUS_ALTERNATIVE) {
                $this->gateway->judge($statement, Judgement::ALTERNATIVE, $decision['user_id'], array_filter(['suggestion_id' => $attestation->suggestion_id,
                    'decided_at' => $decision['decided_at']]));
            }
        }
    }

    /**
     * A merged record that was the author's own hand and named no scribe left no «قول دیگر» behind: only its flag and
     * the author's row came to the record that stayed, which says «بی‌کا» itself. Its saying, «the scribe is the
     * author», is attested on its entry (step 14.985); which of the two holds is the reviewer's to decide.
     *
     * @return array{copies: int, attested: int, refused: array<int, string>}
     */
    public function autographs(bool $dry = false): array
    {
        $tally = ['copies' => 0, 'attested' => 0, 'refused' => []];
        $property = Property::byKey('scribe')->id;
        $copies = Manuscript::query()->join('works', 'works.id', '=', 'manuscripts.work_id')
            ->where('manuscripts.is_autograph', true)->whereNull('manuscripts.scribe_id')->whereNotNull('works.author_id')
            ->whereExists(fn ($q) => $q->from('manuscript_people as mp')->whereColumn('mp.manuscript_id', 'manuscripts.id')
                ->where('mp.role', 'scribe')->whereColumn('mp.person_id', 'works.author_id'))
            ->orderBy('manuscripts.id')->get(['manuscripts.*', 'works.author_id as author_id']);

        foreach ($copies as $copy) {
            // only what a merge brought: the removed record's snapshot names the author as its scribe
            $merged = DB::table('audit_logs')->where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)
                ->where('action', 'merge')->pluck('old_values')
                ->contains(fn ($old) => (int) (json_decode((string) $old, true)['source_snapshot']['attributes']['scribe_id'] ?? 0) === (int) $copy->author_id);
            $author = \App\Models\Person::query()->find($copy->author_id);
            if (! $merged || ! $author) {
                continue;
            }
            $tally['copies']++;
            $entity = Entity::for($copy);
            $named = Entity::for($author)->id;
            if (Attestation::query()->standing()->where('property_id', $property)->where('method', self::MERGED)->where('value_entity_id', $named)
                ->whereIn('statement_id', Statement::query()->where('subject_entity_id', $entity->id)->select('id'))->exists()) {
                continue;
            }
            $tally['attested']++;
            if ($dry) {
                continue;
            }
            $entries = SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)
                ->where('origin', SourceEntry::ORIGIN_FANKHA)->where('is_primary', 0)->get();
            $entry = $entries->count() === 1 ? $entries->first() : null;
            try {
                DB::transaction(function () use ($entry, $entity, $author, $named) {
                    $this->gateway->attest('scribe', Attestation::KIND_SOURCE, self::MERGED, Value::name($author->name, $named),
                        entry: $entry, subject: $entry ? null : $entity, qualifiers: ['named_as' => ['value_term' => 'author']],
                        more: $entry ? [] : ['citation_raw' => 'merged record']);
                    $this->rebuild->of($entity);
                });
            } catch (Refused $e) {
                $tally['attested']--;
                $tally['refused'][$copy->id] = $e->getMessage();
            }
        }

        return $tally;
    }

    /**
     * The person of a merged record's scribe: a scribe's row of the copy that names a person the copy's own column does
     * not. Where the copy has one such row and one kept scribe, it is his; otherwise the one whose name is the wording.
     */
    private function mergedPerson(Manuscript $copy, string $wording, int $kept): ?\App\Models\Person
    {
        $extra = \App\Models\Person::query()->whereIn('id', DB::table('manuscript_people')->where('manuscript_id', $copy->id)
            ->where('role', 'scribe')->whereNotNull('person_id')->when($copy->scribe_id, fn ($q) => $q->where('person_id', '!=', $copy->scribe_id))
            ->select('person_id'))->get();
        // a person the copy's own sayings name is its own scribe (the second of two), not the merged record's
        $own = DB::table('statements as s')->join('entities as named', 'named.id', '=', 's.value_entity_id')
            ->where('s.subject_entity_id', Entity::for($copy)->id)->where('s.property_id', Property::byKey('scribe')->id)
            ->where('named.type', Entity::PERSON)->pluck('named.record_id')->all();
        $extra = $extra->reject(fn (\App\Models\Person $p) => in_array($p->id, $own, false))->values();
        if ($extra->count() === 1 && $kept === 1) {
            return $extra->first();
        }
        $named = $extra->filter(fn (\App\Models\Person $p) => \App\Statements\NameForm::key($p->name) === \App\Statements\NameForm::key($wording));

        return $named->count() === 1 ? $named->first() : null;
    }

    /** @return array{suggestions: int, attested: int, judged: int, same_as_record: int, taken_back: int, named: int, says_nothing: int, without_entry: int, refused: array<int, string>} */
    public function alternatives(bool $dry = false): array
    {
        $tally = ['suggestions' => 0, 'attested' => 0, 'judged' => 0, 'same_as_record' => 0, 'taken_back' => 0, 'named' => 0, 'says_nothing' => 0, 'without_entry' => 0, 'refused' => []];
        $property = Property::byKey('scribe')->id;
        $suggestions = DB::table('field_suggestions')->where('suggestable_type', Manuscript::class)->where('field_name', 'scribe_name')
            ->where('status', 'approved')->where('standing', 'alternative')->where('resolution', 'like', '%"origin":"%merge"%')
            ->whereNotNull('suggested_value')->where('suggested_value', '!=', '')->orderBy('id')
            ->get(['id', 'suggestable_id', 'suggested_value', 'reviewed_by', 'reviewed_at', 'created_at']);

        foreach ($suggestions as $suggestion) {
            $copy = Manuscript::query()->find($suggestion->suggestable_id);
            if (! $copy) {
                continue;
            }
            $tally['suggestions']++;
            // the merged record's own entry came along to the record that stayed
            $entries = SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)
                ->where('origin', SourceEntry::ORIGIN_FANKHA)->where('is_primary', 0)->get();
            $entry = $entries->count() === 1 ? $entries->first() : null;
            $tally['without_entry'] += $entry ? 0 : 1;
            $entity = Entity::for($copy);
            $attestation = Attestation::query()->standing()->where('property_id', $property)->where('method', self::MERGED)
                ->where('suggestion_id', $suggestion->id)->first();
            // «نامشخص» in the merged record's column is no scribe and no other opinion (the user's decision of 6 Dey 1405,
            // step 14.851): nothing is attested, and what an earlier run attested and judged is taken back
            if (ScribeRecord::saysNothing((string) $suggestion->suggested_value)) {
                $tally['says_nothing']++;
                $kept = Judgement::query()->where('suggestion_id', $suggestion->id)->where('verdict', Judgement::ALTERNATIVE)
                    ->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->get();
                if (! $dry && ($attestation || $kept->isNotEmpty())) {
                    DB::transaction(function () use ($attestation, $kept, $entity) {
                        foreach ($kept as $judgement) {
                            $this->gateway->takeBack($judgement, $entity, null, '«نامشخص» نام کاتب نیست');
                        }
                        if ($attestation) {
                            $this->gateway->retract($attestation);
                        }
                        $this->rebuild->of($entity->fresh());
                    });
                }

                continue;
            }
            if ($dry) {
                $tally['attested'] += $attestation ? 0 : 1;

                continue;
            }
            // the merged record's scribe was a person of the table: his row came along to the record that stayed, and
            // the saying names him, so the copy stays on his page as another saying once the row is gone (step 14.984)
            $person = $this->mergedPerson($copy, (string) $suggestion->suggested_value, $suggestions->where('suggestable_id', $copy->id)->count());
            try {
                DB::transaction(function () use ($suggestion, $entry, $entity, $property, $person, &$attestation, &$tally) {
                    // a bare name that was recognised as a person's wording already stands with his statement
                    if ($attestation && $person && $attestation->value_entity_id === null
                        && Statement::query()->whereKey($attestation->statement_id)->value('value_entity_id') === null) {
                        // read before as a bare name: said again with its person, and the verdict follows it below
                        foreach (Judgement::query()->where('suggestion_id', $suggestion->id)->where('verdict', Judgement::ALTERNATIVE)
                            ->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->get() as $judgement) {
                            $this->gateway->takeBack($judgement, $entity, null, 'گفتۀ رکورد ادغام‌شده با شخصش دوباره خوانده شد');
                        }
                        $this->gateway->retract($attestation);
                        $this->rebuild->of($entity->fresh());
                        $attestation = null;
                        $tally['named']++;
                    }
                    if (! $attestation) {
                        $attestation = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, self::MERGED,
                            Value::name((string) $suggestion->suggested_value, $person ? Entity::for($person)->id : null),
                            entry: $entry, subject: $entry ? null : $entity,
                            more: ['suggestion_id' => $suggestion->id, 'raw_text' => $suggestion->suggested_value] + ($entry ? [] : ['citation_raw' => 'merged record']));
                        $tally['attested']++;
                    }
                    $this->rebuild->of($entity);
                    $statement = Statement::query()->find($attestation->fresh()->statement_id);
                    // the same scribe as the record's own is no other opinion: nothing to decide
                    if ($statement && Attestation::query()->standing()->where('statement_id', $statement->id)->where('id', '!=', $attestation->id)->exists()) {
                        $tally['same_as_record']++;
                        // decided as another opinion before the two wordings were known for one scribe (the two records'
                        // persons were merged afterwards): that decision is taken back (the user's decision of 10 Dey 1405,
                        // step 14.951), or the record's own wording would count as new support against it for ever
                        $stale = Judgement::query()->where('statement_id', $statement->id)->where('suggestion_id', $suggestion->id)
                            ->where('verdict', Judgement::ALTERNATIVE)
                            ->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->get();
                        foreach ($stale as $judgement) {
                            $this->gateway->takeBack($judgement, $entity, null, 'همان کاتبِ رکورد است، با عبارتی دیگر');
                            $tally['taken_back']++;
                        }
                        if ($stale->isNotEmpty()) {
                            $this->rebuild->of($entity->fresh());
                        }
                    } elseif ($statement && $statement->status !== Statement::STATUS_ALTERNATIVE) {
                        $this->gateway->judge($statement, Judgement::ALTERNATIVE, $suggestion->reviewed_by, ['suggestion_id' => $suggestion->id,
                            'decided_at' => $suggestion->reviewed_at ?? $suggestion->created_at]);
                        $tally['judged']++;
                        $this->rebuild->of($entity->fresh());
                    }
                });
            } catch (Refused $e) {
                $tally['refused'][$suggestion->id] = $e->getMessage();
            }
        }

        return $tally;
    }

    /**
     * The suggestions about a copy's scribe that a reviewer kept as «قول دیگر» without changing the record (step
     * 14.906): the suggestion is its submitter's saying, and the reviewer's verdict on it is «alternative». One that is
     * no longer so (adopted since, or its approval rolled back) is withdrawn with its verdict. The scribes kept from
     * merged records are `alternatives()`.
     *
     * @param  list<int>|null  $ids  only these copies; null for every copy
     * @return array{suggestions: int, attested: int, judged: int, same_as_record: int, withdrawn: int, refused: array<int, string>}
     */
    public function readings(bool $dry = false, ?array $ids = null): array
    {
        $tally = ['suggestions' => 0, 'attested' => 0, 'judged' => 0, 'same_as_record' => 0, 'withdrawn' => 0, 'refused' => []];
        $property = Property::byKey('scribe')->id;
        $suggestions = DB::table('field_suggestions')->where('suggestable_type', Manuscript::class)->where('field_name', 'scribe_name')
            ->where('status', 'approved')->where('standing', 'alternative')
            ->where(fn ($q) => $q->whereNull('resolution')->orWhere('resolution', 'not like', '%"origin":"%merge"%'))
            ->whereNotNull('suggested_value')->where('suggested_value', '!=', '')
            ->when($ids !== null, fn ($q) => $q->whereIn('suggestable_id', $ids ?: [0]))->orderBy('id')
            ->get(['id', 'suggestable_id', 'suggested_value', 'payload', 'user_id', 'reviewed_by', 'reviewed_at', 'created_at'])
            ->reject(fn ($suggestion) => ScribeRecord::saysNothing((string) $suggestion->suggested_value))->keyBy('id');

        // what was read from a suggestion that is no «قول دیگر» any more
        $standing = Attestation::query()->standing()->where('property_id', $property)->where('method', self::SUGGESTED)
            ->when($ids !== null, fn ($q) => $q->whereIn('subject_entity_id',
                Entity::query()->where('type', Entity::MANUSCRIPT)->whereIn('record_id', $ids ?: [0])->select('id')))->get();
        foreach ($standing->reject(fn (Attestation $a) => $suggestions->has($a->suggestion_id)) as $attestation) {
            $tally['withdrawn']++;
            if ($dry) {
                continue;
            }
            DB::transaction(function () use ($attestation) {
                $entity = $this->gateway->subjectOf($attestation);
                foreach (Judgement::query()->where('suggestion_id', $attestation->suggestion_id)->where('verdict', Judgement::ALTERNATIVE)
                    ->whereNotIn('id', Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->get() as $judgement) {
                    $this->gateway->takeBack($judgement, $entity, auth()->id(), 'پیشنهاد دیگر «قول دیگر» نیست');
                }
                $this->gateway->retract($attestation);
                $this->rebuild->of($entity->fresh());
            });
        }

        foreach ($suggestions as $suggestion) {
            $copy = Manuscript::query()->find($suggestion->suggestable_id);
            if (! $copy) {
                continue;
            }
            $tally['suggestions']++;
            $attestation = $standing->firstWhere('suggestion_id', $suggestion->id);
            if ($dry) {
                $tally['attested'] += $attestation ? 0 : 1;

                continue;
            }
            try {
                DB::transaction(function () use ($suggestion, $copy, &$attestation, &$tally) {
                    $entity = Entity::for($copy);
                    if (! $attestation) {
                        $person = \App\Models\Person::query()->find((int) data_get(json_decode((string) $suggestion->payload, true), 'person_id'));
                        $attestation = $this->gateway->attest('scribe', Attestation::KIND_USER, self::SUGGESTED,
                            Value::name((string) $suggestion->suggested_value, $person ? Entity::for($person)->id : null), subject: $entity,
                            more: ['suggestion_id' => $suggestion->id, 'raw_text' => $suggestion->suggested_value]);
                        $tally['attested']++;
                    }
                    $this->rebuild->of($entity);
                    $statement = Statement::query()->find($attestation->fresh()->statement_id);
                    // the same scribe as a source names is no other opinion: nothing to decide
                    if ($statement && Attestation::query()->standing()->where('statement_id', $statement->id)->where('id', '!=', $attestation->id)->exists()) {
                        $tally['same_as_record']++;
                    } elseif ($statement && $statement->status !== Statement::STATUS_ALTERNATIVE) {
                        $this->gateway->judge($statement, Judgement::ALTERNATIVE, $suggestion->reviewed_by, ['suggestion_id' => $suggestion->id,
                            'decided_at' => $suggestion->reviewed_at ?? $suggestion->created_at]);
                        $tally['judged']++;
                        $this->rebuild->of($entity->fresh());
                    }
                });
            } catch (Refused $e) {
                $tally['refused'][$suggestion->id] = $e->getMessage();
            }
        }

        return $tally;
    }
}
