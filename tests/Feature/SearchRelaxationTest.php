<?php

namespace Tests\Feature;

use App\Helpers\TextNormalizer;
use App\Http\Controllers\SearchController;
use App\Models\SearchLog;
use App\Models\User;
use Meilisearch\Client as MeiliClient;
use Tests\TestCase;

/** A search that finds nothing with every word, and the cleaning of the search stats (step 14.534) */
class SearchRelaxationTest extends TestCase
{
    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0'];

    /**
     * The steps the controller tries, with an engine that finds hits only for the given query and strategy
     * («query|strategy» => hits, «query|strategy|score» => the top match's ranking score), and counts the exact
     * phrases of a multi-search as given («"زاد المعاد"» => hits)
     */
    private function relax(string $query, array $found, string $type = 'works', array $phrases = []): ?array
    {
        $tried = [];
        $index = \Mockery::mock(\Meilisearch\Endpoints\Indexes::class);
        $index->shouldReceive('search')->andReturnUsing(function (string $q, array $options) use ($found, &$tried) {
            $tried[] = [$q, $options['matchingStrategy']];
            $key = "{$q}|{$options['matchingStrategy']}";
            $hits = $found[$key] ?? 0;
            $list = $hits && $options['limit'] > 0 ? [['id' => 1, '_rankingScore' => $found["{$key}|score"] ?? 0.5]] : [];

            return new \Meilisearch\Search\SearchResult(['hits' => $list, 'estimatedTotalHits' => $hits, 'processingTimeMs' => 0, 'query' => $q, 'limit' => $options['limit'], 'offset' => 0]);
        });
        $meili = \Mockery::mock(MeiliClient::class);
        $meili->shouldReceive('index')->andReturn($index);
        $meili->shouldReceive('multiSearch')->andReturnUsing(fn (array $queries) => ['results' => array_map(
            fn ($q) => ['estimatedTotalHits' => $phrases[$q->toArray()['q']] ?? 0], $queries)]);
        $this->app->instance(MeiliClient::class, $meili);

        $controller = new class extends SearchController
        {
            public function run(...$args)
            {
                return $this->relaxation(...$args);
            }
        };
        $result = $controller->run($type, SearchController::phraseQuotes(TextNormalizer::normalize($query)), ['title'], null);
        $this->tried = $tried;

        return $result;
    }

    private array $tried = [];

    public function test_the_steps_are_tried_in_order_and_the_first_that_finds_is_taken(): void
    {
        // «کتاب» and «اثر» go, and then some of the words are dropped, the commonest first (step 14.714)
        $this->assertSame(['strategy' => 'frequency', 'query' => 'مرجان جادو شیخ بهایی', 'kind' => 'partial'],
            $this->relax('کتاب مرجان جادو اثر شیخ بهایی', ['مرجان جادو شیخ بهایی|frequency' => 3]));
        $this->assertSame([['مرجان جادو شیخ بهایی', 'all'], ['مرجان جادو شیخ بهایی', 'frequency'], ['مرجان جادو شیخ بهایی', 'last']], $this->tried);

        // the quotes first, and nothing further once that finds
        $this->assertSame(['query' => 'کاظم بن صالح', 'strategy' => 'all', 'kind' => 'quotes'], $this->relax('"کاظم بن صالح"', ['کاظم بن صالح|all' => 2]));
        $this->assertCount(1, $this->tried);

        // «و» off an Arabic word with its article, and a number parted
        $this->assertSame('split', $this->relax('الجدری والحصبه', ['الجدری الحصبه|all' => 1])['kind']);
        $this->assertSame('حکمت 239', $this->relax('حکمت239', ['حکمت 239|all' => 1])['query']);

        // nothing anywhere; one word is not dropped to nothing
        $this->assertNull($this->relax('ژرمینال', []));
        $this->assertSame([], $this->tried);
    }

    public function test_the_rare_word_is_kept_unless_the_last_words_dropped_match_clearly_better(): void
    {
        // «بلیانی» names the man; «امین الدین» alone found 915
        $this->assertSame('frequency', $this->relax('امین الدین بلیانی', ['امین الدین بلیانی|frequency' => 17, 'امین الدین بلیانی|frequency|score' => 0.6,
            'امین الدین بلیانی|last' => 915, 'امین الدین بلیانی|last|score' => 0.62], phrases: ['"الدین"' => 900, '"بلیانی"' => 9])['strategy']);
        // a title typed with one word too many keeps the title
        $this->assertSame('last', $this->relax('کلیله و دمنه بایسنقری', ['کلیله و دمنه بایسنقری|frequency' => 15, 'کلیله و دمنه بایسنقری|frequency|score' => 0.4,
            'کلیله و دمنه بایسنقری|last' => 551, 'کلیله و دمنه بایسنقری|last|score' => 0.9], phrases: ['"کلیله"' => 30, '"بایسنقری"' => 15])['strategy']);
    }

    public function test_a_glued_word_is_split_where_the_index_holds_its_parts(): void
    {
        // the exact phrase the index holds
        $this->assertSame(['query' => 'زاد المعاد', 'strategy' => 'all', 'kind' => 'split'],
            $this->relax('زادالمعاد', ['زاد المعاد|all' => 23], phrases: ['"زاد المعاد"' => 23, '"زادال معاد"' => 0]));

        // no phrase, but two words of the index: then some of the words
        $this->assertSame(['strategy' => 'frequency', 'query' => 'عطر سازی', 'kind' => 'partial'],
            $this->relax('عطرسازی', ['عطر سازی|frequency' => 54], phrases: ['"عطر"' => 54, '"سازی"' => 12, '"عطرس"' => 0]));

        // a word the index holds stays whole, beside one that is split
        $this->assertSame('حیاه القلوب علامه مجلسی', $this->relax('حیاه القلوب علامهمجلسی', ['حیاه القلوب علامه مجلسی|all' => 2],
            phrases: ['"القلوب"' => 40, '"علامه مجلسی"' => 120])['query']);

        // nothing to go by: the word stays
        $this->assertNull($this->relax('ژرمینال', [], phrases: ['"ژرمین"' => 1, '"ینال"' => 0]));
    }

    public function test_a_search_with_no_match_in_its_tab_opens_the_tab_that_has_every_word(): void
    {
        config(['scout.driver' => 'null']);
        $index = fn (int $hits) => tap(\Mockery::mock(\Meilisearch\Endpoints\Indexes::class), fn ($i) => $i->shouldReceive('search')->andReturn(
            new \Meilisearch\Search\SearchResult(['hits' => [], 'estimatedTotalHits' => $hits, 'facetDistribution' => [], 'processingTimeMs' => 0, 'query' => '', 'limit' => 0, 'offset' => 0])));
        $indexes = ['works_index' => $index(8), 'manuscripts_index' => $index(0), 'people_index' => $index(0), 'source_items_index' => $index(0)];
        $meili = \Mockery::mock(MeiliClient::class);
        $meili->shouldReceive('index')->andReturnUsing(fn ($uid) => $indexes[$uid] ?? $index(0));
        $meili->shouldReceive('multiSearch')->andReturn(['results' => []]);
        $this->app->instance(MeiliClient::class, $meili);

        $this->withHeaders(self::BROWSER)->get(route('search', ['q' => 'حیاه القلوب', 'type' => 'authors']))
            ->assertRedirect(route('search', ['q' => 'حیاه القلوب', 'type' => 'works', 'scope' => 'titles_names', 'from' => 'authors']));
        // sent there, it is not sent on again, and is counted as found in another tab
        $this->withHeaders(self::BROWSER)->get(route('search', ['q' => 'حیاه القلوب', 'type' => 'works', 'scope' => 'titles_names', 'from' => 'authors']))->assertOk();
        $this->assertSame('tab', SearchLog::sole()->relaxed);
    }

    public function test_glued_words_and_close_suggestions(): void
    {
        $this->assertSame('الجدری الحصبه', SearchController::unglued('الجدری والحصبه'));
        // «والده» and «وصایا» are words of their own
        $this->assertSame('والده وصایا', SearchController::unglued('والده وصایا'));
        $this->assertSame('جنگ 900 مجلس', SearchController::unglued('جنگ 900مجلس'));

        $this->assertGreaterThanOrEqual(SearchController::SUGGESTION_CLOSENESS, SearchController::closeness('ایها الوالد', 'ایها الولد'));
        $this->assertLessThan(SearchController::SUGGESTION_CLOSENESS, SearchController::closeness('ایها الوالد', 'صلاه الجمعه'));
        // beside results of fewer words, a near spelling only (step 14.714)
        $this->assertGreaterThanOrEqual(SearchController::RELAXED_SUGGESTION_CLOSENESS, SearchController::closeness('ایها الوالد', 'ایها الولد'));
        $this->assertLessThan(SearchController::RELAXED_SUGGESTION_CLOSENESS, SearchController::closeness('تحفه الزهرا', 'تحفه الزایر'));
        $this->assertLessThan(SearchController::SUGGESTION_CLOSENESS, SearchController::closeness('خاتم اولیا', 'شرح القصیده اللامیه'));
    }

    public function test_the_urdu_and_ottoman_forms_of_heh_are_plain_heh(): void
    {
        $this->assertSame('غایه الامکان فی معرفه الزمان', TextNormalizer::normalize('غایۃ الامکان فی معرفۃ الزمان'));
        $this->assertSame('اسدالله', TextNormalizer::normalize('اسداللہ'));
        $this->assertSame('ڈهونڈ', TextNormalizer::normalize('ڈھونڈ'));
    }

    public function test_examples_are_counted_apart_and_scanner_probes_not_at_all(): void
    {
        config(['scout.driver' => 'null']);
        $this->withHeaders(self::BROWSER)->get(route('search', ['q' => 'دیوان -حافظ', 'type' => 'works', 'ex' => 1]))->assertOk();
        $this->assertSame(SearchLog::KIND_EXAMPLE, SearchLog::sole()->kind);

        foreach (["'><asdf alt=\"\">-f3f3", '%27%3E%3Casdf', '&#x27;&gt;', '\\x27\\x3e', '＇＞＜asdf'] as $probe) {
            $this->assertTrue(SearchLog::isProbe($probe), $probe);
            $this->withHeaders(self::BROWSER)->get(route('search', ['q' => $probe]))->assertOk();
        }
        $this->assertSame(1, SearchLog::count());
        $this->assertFalse(SearchLog::isProbe('مجلس 1189'));
        $this->assertFalse(SearchLog::isProbe('"شرح لمعه" -حاشیه'));

        // the home page's examples carry the mark
        $this->get(route('home'))->assertOk()->assertSee('ex=1', false);
    }

    public function test_the_stats_list_the_searches_answered_with_fewer_words_and_the_examples(): void
    {
        $admin = User::create(['name' => 'مدیر آمار', 'email' => 'relax-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        SearchLog::create(['query' => 'کلیله و دمنه بایسنقری', 'type' => 'works', 'scope' => 'titles_names', 'results_count' => 27, 'relaxed' => 'partial']);
        SearchLog::create(['query' => 'مجلس 1189', 'type' => 'manuscripts', 'scope' => 'titles_names', 'results_count' => 1, 'kind' => SearchLog::KIND_EXAMPLE]);

        $this->actingAs($admin)->get(route('admin.search-stats.index'))->assertOk()
            ->assertSeeInOrder(['با واژه‌های کمتر پاسخ داده شد', 'کلیله و دمنه بایسنقری', 'با بخشی از واژه‌ها'])
            ->assertSee('نمونه‌های صفحۀ خانه')->assertSee('مجلس 1189')
            // an example is not one of the searches
            ->assertViewHas('top', fn ($rows) => ! $rows->pluck('query')->contains('مجلس 1189'));
    }
}
