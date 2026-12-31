<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The web server's configuration (step 14.948): on 31 Dec 2026 a wave of requests filled php-fpm's queue, the health
 * check timed out in the same queue, and the proxy dropped the only container. These hold what keeps that from
 * happening again; the wave itself was run against both configurations by hand (docs/TECHNICAL_APPENDIX.md).
 */
class WebServerConfigTest extends TestCase
{
    /** @return array<string, array<string, string>> */
    private function pools(): array
    {
        return parse_ini_file(__DIR__ . '/../../docker/php-fpm.conf', true, INI_SCANNER_RAW);
    }

    /** nginx.conf without its comments */
    private function nginx(): string
    {
        return preg_replace('/^\s*#.*$/m', '', file_get_contents(__DIR__ . '/../../docker/nginx.conf'));
    }

    public function test_health_check_has_a_worker_of_its_own(): void
    {
        $pools = $this->pools();
        $this->assertNotSame($pools['www']['listen'], $pools['health']['listen']);

        $nginx = $this->nginx();
        $this->assertMatchesRegularExpression('~map \$http_x_forwarded_for \$up_pool \{\s*"" unix:' . preg_quote($pools['health']['listen'])
            . ';\s*default unix:' . preg_quote($pools['www']['listen']) . ';\s*\}~', $nginx);
        $this->assertMatchesRegularExpression('~location = /up \{\s*fastcgi_pass \$up_pool;~', $nginx);
    }

    public function test_pages_queue_is_short_and_a_full_one_is_answered_at_once(): void
    {
        $www = $this->pools()['www'];
        // Only a unix socket refuses at once when its backlog is full; over TCP the connection hangs
        $this->assertStringStartsWith('/', $www['listen']);
        // Up to 79 requests were in flight in normal hours; hundreds are minutes of work for clients that left
        $this->assertGreaterThanOrEqual(100, (int) $www['listen.backlog']);
        $this->assertLessThanOrEqual(256, (int) $www['listen.backlog']);

        $nginx = $this->nginx();
        $this->assertStringContainsString('fastcgi_pass unix:' . $www['listen'] . ';', $nginx);
        $this->assertStringContainsString('error_page 502 = @busy;', $nginx);
        $this->assertMatchesRegularExpression('~location @busy \{[^}]*Retry-After[^}]*return 503 ~', $nginx);
    }

    public function test_status_page_is_open_only_inside_the_container(): void
    {
        $www = $this->pools()['www'];
        $nginx = $this->nginx();
        $this->assertSame(1, substr_count($nginx, 'unix:' . $www['pm.status_listen']));
        $this->assertGreaterThan(strpos($nginx, 'listen 127.0.0.1:8081;'), strpos($nginx, 'unix:' . $www['pm.status_listen']));
    }
}
