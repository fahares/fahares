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
            ['list-open-suggestions', 'show-suggestion', 'show-record', 'find-records', 'rehearse-review-action', 'commit-review-action'],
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
}
