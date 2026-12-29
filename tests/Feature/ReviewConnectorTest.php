<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The review connector (step 14.892): the MCP server at /mcp/review answers a signed-in reviewer only, reads freely,
 * and writes only what a rehearsal went through, by its code.
 */
class ReviewConnectorTest extends TestCase
{
    private User $admin;

    private User $researcher;

    private Work $work;

    private FieldSuggestion $suggestion;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->admin = User::create(['name' => 'داور اتصال', 'email' => uniqid('rc-admin-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
        $this->researcher = User::create(['name' => 'پژوهشگر', 'email' => uniqid('rc-') . '@example.test', 'password' => 'password123', 'role' => 'user']);
        $this->work = Work::create(['primary_title' => 'اثر اتصال داوری', 'clean_title' => 'اثر اتصال داوری', 'slug' => 'rc-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $this->suggestion = FieldSuggestion::create(['suggestable_type' => Work::class, 'suggestable_id' => $this->work->id, 'kind' => 'field',
            'field_name' => 'primary_title', 'current_value' => $this->work->primary_title, 'suggested_value' => 'اثر اتصال داوری نو',
            'user_id' => $this->researcher->id, 'guest_name' => 'پژوهشگر', 'status' => 'pending']);
    }

    /** One tools/call over HTTP, as an assistant sends it; the tool's text answer decoded */
    private function tool(string $tool, array $arguments = []): array
    {
        $response = $this->postJson('/mcp/review', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]],
            ['Accept' => 'application/json, text/event-stream']);
        $response->assertOk();
        $result = $response->json('result');
        $this->assertNotNull($result, $response->getContent());

        return ['error' => (bool) ($result['isError'] ?? false), 'text' => $result['content'][0]['text'] ?? '',
            'data' => json_decode($result['content'][0]['text'] ?? '', true)];
    }

    public function test_a_stranger_is_turned_away_and_told_where_to_sign_in(): void
    {
        $this->postJson('/mcp/review', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

        $metadata = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
        $this->assertStringEndsWith('/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertStringEndsWith('/oauth/token', $metadata['token_endpoint']);
        $this->assertStringEndsWith('/oauth/register', $metadata['registration_endpoint']);
    }

    public function test_a_signed_in_user_who_is_no_reviewer_is_refused(): void
    {
        Passport::actingAs($this->researcher, ['mcp:use'], 'api');

        $this->postJson('/mcp/review', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Accept' => 'application/json, text/event-stream'])
            ->assertStatus(403);
    }

    public function test_only_the_listed_hosts_may_register_as_a_client(): void
    {
        $this->postJson('/oauth/register', ['client_name' => 'Elsewhere', 'redirect_uris' => ['https://elsewhere.example/callback']])
            ->assertStatus(400);
        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])
            ->assertSuccessful();
    }

    public function test_the_sign_in_addresses_carry_no_language_prefix(): void
    {
        $this->assertStringEndsWith('/oauth/authorize', (string) route('passport.authorizations.authorize'));
        $uris = array_map(fn ($route) => $route->uri(), app('router')->getRoutes()->getRoutes());
        $this->assertSame([], array_values(preg_grep('#^[a-z]{2}/(oauth|mcp|\\.well-known)/#', $uris)));
    }

    public function test_a_reviewer_lists_reads_and_searches(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');

        $tools = $this->postJson('/mcp/review', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Accept' => 'application/json, text/event-stream'])
            ->assertOk()->json('result.tools');
        $this->assertEqualsCanonicalizing(
            ['list-open-suggestions', 'show-suggestion', 'show-record', 'find-records', 'list-sources', 'read-source-pages',
                'show-source-page-image', 'search-source-text', 'rehearse-review-action', 'commit-review-action'],
            array_column($tools, 'name'));

        $this->assertContains($this->suggestion->id, array_column($this->tool('list-open-suggestions')['data'], 'id'));
        $shown = $this->tool('show-suggestion', ['id' => $this->suggestion->id])['data'];
        $this->assertSame('اثر اتصال داوری', $shown['record']['title']);
        $this->assertSame($this->work->id, $this->tool('show-record', ['type' => 'work', 'id' => $this->work->id])['data']['id']);
        $this->assertContains($this->work->id, array_column($this->tool('find-records', ['type' => 'work', 'query' => 'اتصال داوری'])['data'], 'id'));
        $this->assertTrue($this->tool('show-suggestion', ['id' => 999999999])['error']);
    }

    public function test_a_change_is_rehearsed_and_written_only_with_its_code_once(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $arguments = ['action' => 'approve', 'suggestion_id' => $this->suggestion->id, 'input' => ['applied_value' => 'اثر اتصال داوری نو', 'revision' => 0]];

        $rehearsal = $this->tool('rehearse-review-action', $arguments)['data'];
        $this->assertTrue($rehearsal['ok']);
        $this->assertFalse($rehearsal['committed']);
        $this->assertSame('approved', $rehearsal['suggestion']['after']['status']);
        $this->assertSame('pending', $this->suggestion->fresh()->status);
        $this->assertSame('اثر اتصال داوری', $this->work->fresh()->primary_title);

        $this->assertTrue($this->tool('commit-review-action', ['commit_code' => 'no-such-code'])['error']);

        $done = $this->tool('commit-review-action', ['commit_code' => $rehearsal['commit_code']])['data'];
        $this->assertTrue($done['committed']);
        $this->assertSame('اثر اتصال داوری نو', $this->work->fresh()->primary_title);
        $this->assertSame('approved', $this->suggestion->fresh()->status);

        // spent
        $this->assertTrue($this->tool('commit-review-action', ['commit_code' => $rehearsal['commit_code']])['error']);
    }

    public function test_a_refused_rehearsal_gives_no_code_and_another_reviewers_code_is_not_taken(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $refused = $this->tool('rehearse-review-action', ['action' => 'approve', 'suggestion_id' => $this->suggestion->id,
            'input' => ['applied_value' => 'اثر اتصال داوری نو', 'revision' => 7]])['data'];
        $this->assertFalse($refused['ok']);
        $this->assertArrayNotHasKey('commit_code', $refused);

        $rehearsal = $this->tool('rehearse-review-action', ['action' => 'reject', 'suggestion_id' => $this->suggestion->id, 'input' => ['revision' => 0]])['data'];
        $this->assertTrue($rehearsal['ok'], json_encode($rehearsal, JSON_UNESCAPED_UNICODE));
        $other = User::create(['name' => 'داور دیگر', 'email' => uniqid('rc-other-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
        Passport::actingAs($other, ['mcp:use'], 'api');
        $this->assertTrue($this->tool('commit-review-action', ['commit_code' => $rehearsal['commit_code']])['error']);
        $this->assertSame('pending', $this->suggestion->fresh()->status);
    }

    /** Any page of any source, cited by a record or not: its text, its scan, and where a phrase stands */
    public function test_a_reviewer_reads_any_page_of_any_source(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $code = 'rc-src-' . uniqid();
        $source = \App\Models\Source::create(['code' => $code, 'kind' => \App\Models\Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست اتصال داوری']);
        $volume = \App\Models\SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'title' => 'جلد سوم', 'facsimile_code' => $code]);
        \App\Models\SourcePage::create(['source_volume_id' => $volume->id, 'page' => 41, 'text' => 'صفحۀ چهل و یک']);
        \App\Models\SourcePage::create(['source_volume_id' => $volume->id, 'page' => 42, 'text' => "سطر نخست\nنسخۀ شمارۀ ۱۲۳۴ از کتاب نمونه\nسطر پایان"]);
        $dir = storage_path("app/public/catalogs/{$code}/v03");
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/p0042.webp', 'RIFF-not-a-real-scan');

        try {
            $this->assertContains($code, array_column($this->tool('list-sources', ['query' => 'اتصال داوری'])['data'], 'code'));
            $listed = $this->tool('list-sources', ['code' => $code])['data'];
            $this->assertSame(['first' => 41, 'last' => 42, 'count' => 2], $listed['volumes'][0]['text_pages']);
            $this->assertSame([[42, 42]], $listed['volumes'][0]['image_pages']);

            $read = $this->tool('read-source-pages', ['code' => $code, 'volume' => 3, 'page' => 41, 'count' => 3])['data'];
            $this->assertSame(['صفحۀ چهل و یک', "سطر نخست\nنسخۀ شمارۀ ۱۲۳۴ از کتاب نمونه\nسطر پایان", null], array_column($read['pages'], 'text'));
            $this->assertSame([false, true, false], array_column($read['pages'], 'has_image'));

            $found = $this->tool('search-source-text', ['code' => $code, 'query' => 'شمارۀ ۱۲۳۴'])['data']['found'];
            $this->assertSame([3, 42], [$found[0]['volume'], $found[0]['page']]);
            $this->assertStringContainsString('کتاب نمونه', $found[0]['around']);

            $image = $this->postJson('/mcp/review', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'show-source-page-image', 'arguments' => ['code' => $code, 'volume' => 3, 'page' => 42]]],
                ['Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.content');
            $picture = collect($image)->firstWhere('type', 'image');
            $this->assertSame('image/webp', $picture['mimeType']);
            $this->assertSame('RIFF-not-a-real-scan', base64_decode($picture['data']));

            $this->assertTrue($this->tool('show-source-page-image', ['code' => $code, 'volume' => 3, 'page' => 41])['error']);
            $this->assertTrue($this->tool('read-source-pages', ['code' => 'no-such-source', 'volume' => 1, 'page' => 1])['error']);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory(storage_path("app/public/catalogs/{$code}"));
        }
    }

    public function test_a_record_names_the_pages_that_describe_it(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $source = \App\Models\Source::create(['code' => 'rc-cite-' . uniqid(), 'kind' => \App\Models\Source::KIND_UNION_CATALOGUE, 'title' => 'فهرستگان اتصال']);
        \App\Models\SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $this->work->id, 'source_id' => $source->id,
            'volume_number' => 5, 'page_start' => 204, 'page_end' => 205, 'role' => 'primary', 'origin' => 'test']);

        $citations = $this->tool('show-record', ['type' => 'work', 'id' => $this->work->id])['data']['citations'];

        // beside the Fankha entry every work is given
        $own = collect($citations)->firstWhere('source', $source->code);
        $this->assertSame([5, 204, 205], [$own['volume'], $own['page_start'], $own['page_end']]);
    }
}
