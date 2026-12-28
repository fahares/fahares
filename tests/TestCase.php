<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Pages render without a frontend build (public/build/manifest.json)
        $this->withoutVite();

        // In a parallel run (scripts/dev/test-suite, ParaTest) every process has its own buffers of page views and site
        // metrics, as it has its own database: no process reads or clears the files another one writes.
        if ($token = \Illuminate\Support\Facades\ParallelTesting::token()) {
            config([
                'visits.buffer' => config('visits.buffer') . '-' . $token,
                'visits.metrics_buffer' => config('visits.metrics_buffer') . '-' . $token,
            ]);
        }
    }

    /**
     * Suggestions come only from signed-in users (backlog item 76): sends one as a researcher account,
     * then returns to whoever was signed in before (or to a guest).
     */
    protected function suggestJson(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->asResearcher(fn () => $this->postJson('/suggestions', $data));
    }

    protected function suggestPost(array $data, array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->asResearcher(fn () => $this->post('/suggestions', $data, $headers));
    }

    /** The hidden fields of a form a person has had open for a minute (App\Support\FormGuard) */
    protected function openedForm(): array
    {
        return ['website' => '', 'started' => encrypt(now()->subMinute()->timestamp)];
    }

    protected function suggestingUser(): \App\Models\User
    {
        $user = \App\Models\User::firstOrCreate(
            ['email' => 'test-researcher@fahares.net'],
            ['name' => 'پژوهشگر آزمون', 'password' => 'password123', 'role' => 'user']
        );
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    /**
     * The statistics of a scope as one response: the hub and every topic page (backlog item 153), each of which
     * must answer 200, so a test of a chart need not know which page has it.
     */
    protected function insightsPages(array $query = []): \Illuminate\Testing\TestResponse
    {
        $html = $this->get(route('insights', $query))->assertOk()->getContent();
        foreach (array_keys(config('insights.topics')) as $topic) {
            $html .= $this->get(route('insights.topic', ['topic' => $topic] + $query))->assertOk()->getContent();
        }

        return \Illuminate\Testing\TestResponse::fromBaseResponse(new \Illuminate\Http\Response($html));
    }

    private function asResearcher(callable $send): \Illuminate\Testing\TestResponse
    {
        $previous = auth()->user();
        if (! $previous) {
            $this->actingAs($this->suggestingUser());
        }
        $response = $send();
        if (! $previous) {
            $this->app['auth']->forgetGuards();
        }

        return $response;
    }

    /**
     * RefreshDatabase drops every table, so refuse to run unless the connection
     * really points at a dedicated test database (e.g. a cached config or a
     * missing force="true" in phpunit.xml would otherwise hit fahares_db).
     * A parallel run's process uses fahares_test_test_N (Laravel's TestDatabases).
     */
    /**
     * A work with its two texts of related works, «related_work» and «commentaries_and_glosses», which are rows of
     * work_text_relations and no longer columns of the work (WorkCatalogueEntries, step 14.285).
     */
    protected function workWithTexts(array $attributes): \App\Models\Work
    {
        $work = \App\Models\Work::create(array_diff_key($attributes, ['related_work' => 0, 'commentaries_and_glosses' => 0]));
        \App\Support\WorkCatalogueEntries::sync($work, $attributes['related_work'] ?? null, $attributes['commentaries_and_glosses'] ?? []);

        return $work;
    }

    /** A record's Fankha entry values, in the order of the keys asked for (source_id, volume_number, page_start, page_end, entry_number, text). */
    protected function fankhaOf(\Illuminate\Database\Eloquent\Model $record, string ...$keys): array
    {
        $held = \App\Sources\RecordEntries::fankhaOf($record);

        return array_map(fn ($key) => $held[$key], $keys);
    }

    /** A work's bibliography as its entries hold it (step 14.407: the column is gone). */
    protected function bibliographyOf(\App\Models\Work $work): array
    {
        return \App\Sources\RecordEntries::bibliographyOf($work);
    }

    protected function beforeRefreshingDatabase()
    {
        $database = DB::connection()->getDatabaseName();

        if (! preg_match('/_test(_test_\d+)?$/', $database)) {
            throw new RuntimeException("Refusing to run tests against non-test database [{$database}].");
        }
    }
}
