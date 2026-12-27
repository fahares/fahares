<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Step 14.794 (backlog item 206): the statement model's tables are written through App\Statements\Gateway and by
 * nothing else in `app/`, so every write is checked against the registry and marks its subject as changed. (The
 * rebuild, which computes statements, lives in App\Statements too.) A file that must write them some other way says
 * why in a comment with `@statements-ok <why>`.
 */
class StatementGatewayGuardTest extends TestCase
{
    private const TABLES = ['attestations', 'attestation_qualifiers', 'statements', 'statement_qualifiers', 'judgements',
        'judgement_attestations', 'judgement_suggestions', 'entities', 'statement_shadow_differences', 'statement_review_items'];

    private const MODELS = ['Attestation', 'Statement', 'Judgement', 'Entity'];

    public function test_nothing_outside_the_gateway_writes_the_statement_tables(): void
    {
        $tables = implode('|', self::TABLES);
        $models = implode('|', self::MODELS);
        $write = '(?:create|insert|insertOrIgnore|insertGetId|update|upsert|delete|forceCreate|firstOrCreate|updateOrCreate|increment|decrement|truncate)';
        $patterns = [
            "/DB::table\\(\\s*['\"](?:{$tables})['\"]\\s*\\)(?:(?!;).)*?->{$write}\\(/s",
            "/\\b(?:{$models})::(?:query\\(\\)(?:(?!;).)*?->)?{$write}\\(/s",
            "/new\\s+(?:{$models})\\s*\\(/",
        ];

        // the patterns do find a write
        foreach (["DB::table('attestations')->where('id', 1)->update(['x' => 1]);", 'Judgement::create([]);',
            'Statement::query()->where("id", 1)->delete();', '$a = new Attestation();'] as $sample) {
            $this->assertTrue((bool) array_filter($patterns, fn ($p) => preg_match($p, $sample)), $sample);
        }
        $this->assertSame([], array_filter($patterns, fn ($p) => preg_match($p, 'Statement::query()->where("id", 1)->get();')));

        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace(app_path() . '/', '', $file->getPathname());
            if ($file->getExtension() !== 'php' || str_starts_with($path, 'Statements/') || in_array($path, ['Models/Entity.php'], true)) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            if (str_contains($code, '@statements-ok')) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $code, $m)) {
                    $offenders[] = $path . ': ' . mb_substr(preg_replace('/\s+/', ' ', $m[0]), 0, 80);
                }
            }
        }

        $this->assertSame([], $offenders, 'Write the statement model through App\Statements\Gateway.');
    }
}
