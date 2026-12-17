<?php

namespace Tests\Feature;

use App\Suggestions\ContributeChoices;
use App\Suggestions\SuggestionRegistry;
use Tests\TestCase;

/** Step 14.603: «مشارکت در این صفحه» asks what the reader wants to say, with the record's relations as short cards */
class ContributeChoicesTest extends TestCase
{
    public function test_every_relation_of_every_record_type_is_in_one_card()
    {
        foreach (array_keys(SuggestionRegistry::RELATIONS) as $type) {
            $cards = ContributeChoices::cards($type);
            $inCards = array_merge(...array_map(fn ($card) => array_column($card['relations'], 'key'), $cards));

            $this->assertSame(count($inCards), count(array_unique($inCards)), "$type: a relation twice");
            // a relation sent from one row of the page (from_row, step 14.689) has no card
            $this->assertEqualsCanonicalizing(array_keys(array_filter(SuggestionRegistry::RELATIONS[$type], fn ($r) => empty($r['from_row']))), $inCards, "$type: a relation left out");

            foreach ($cards as $card) {
                $this->assertNotSame('', $card['title']);
                // the card is named after its first relation, which the form opens with
                $this->assertSame($card['relations'][0]['key'], $card['key']);
                // a card of several relations asks which, each in its own words
                if (count($card['relations']) > 1) {
                    $labels = array_column($card['relations'], 'label');
                    $this->assertSame($labels, array_unique($labels));
                }
            }
            $this->assertNotSame('', ContributeChoices::heading($type));
            $this->assertNotSame('', ContributeChoices::noteExample($type));
        }
    }

    public function test_the_scribe_card_holds_both_scribe_relations()
    {
        $scribe = collect(ContributeChoices::cards('manuscript'))->firstWhere('key', 'scribe_is');

        $this->assertSame('دربارۀ کاتب', $scribe['title']);
        $this->assertSame(['scribe_is', 'scribe_also'], array_column($scribe['relations'], 'key'));
        // the long labels of the registry stay out of the cards' titles
        $this->assertSame('در فهارس دو بار آمده است', ContributeChoices::cards('manuscript')[0]['title']);
    }

    public function test_work_cards_hold_their_pairs_and_leave_out_queue_answers()
    {
        $cards = ContributeChoices::cards('work');
        $keys = array_column($cards, 'key');

        $this->assertContains('duplicate', $keys);
        $this->assertNotContains('person_role_removed', $keys, 'held by the card of person_role');
        $this->assertNotContains('author_not', array_merge(...array_map(fn ($c) => array_column($c['relations'], 'key'), $cards)), 'queue answers stay out');
    }
}
