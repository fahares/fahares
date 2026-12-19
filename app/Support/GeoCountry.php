<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MaxMind\Db\Reader;

/**
 * The visitor's country (step 14.748): the ISO code of the country of the request's address, or null when it is not
 * known. It is read from the host's shared IP-to-country database (DB-IP «IP to Country Lite», CC BY 4.0), a file
 * that scripts/server/geoip-update.sh keeps fresh in ~/geoip on fahares-server and Coolify mounts at /geoip; one
 * lookup is a few reads of a local file, with no request to anyone. While Cloudflare proxies the site its own
 * CF-IPCountry header is taken instead (CloudflareClientIp). Without the file, as in tests and on a laptop, the
 * country is null and nothing else changes. The address itself is never stored.
 */
final class GeoCountry
{
    private static ?Reader $reader = null;

    private static ?string $openedPath = null;

    private static ?int $openedAt = null;

    /** @var (callable(string): ?string)|null a lookup that stands in for the file, for tests */
    private static $fake = null;

    /** The country of a request: Cloudflare's header when it came through Cloudflare, else the database's */
    public static function of(Request $request): ?string
    {
        if ($request->attributes->get('via_cloudflare')) {
            $header = strtoupper(trim((string) $request->headers->get('CF-IPCountry')));
            // XX: unknown, T1: Tor
            if (preg_match('/^[A-Z]{2}$/', $header) && ! in_array($header, ['XX', 'T1'], true)) {
                return $header;
            }
        }

        return self::ofIp((string) $request->ip());
    }

    /** The country of an address, null for a private or reserved one or when the database is not there */
    public static function ofIp(string $ip): ?string
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        if (self::$fake) {
            return (self::$fake)($ip);
        }
        try {
            $record = self::reader()?->get($ip);
        } catch (\Throwable $e) {
            Log::warning('GeoIP lookup failed: ' . $e->getMessage());
            self::$reader = null;

            return null;
        }
        $code = is_array($record) ? ($record['country']['iso_code'] ?? null) : null;

        return is_string($code) && preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    /** Whether the database file can be read (for the stats page's note) */
    public static function available(): bool
    {
        return self::$fake !== null || self::reader() !== null;
    }

    /** The database month, from the VERSION file beside it (e.g. «2026-12»), or null */
    public static function version(): ?string
    {
        $file = dirname((string) config('services.geoip.database')) . '/VERSION';
        $version = is_readable($file) ? trim((string) file_get_contents($file)) : '';

        return $version !== '' ? $version : null;
    }

    /** A lookup in place of the file, for tests; null to drop it */
    public static function fake(?callable $lookup): void
    {
        self::$fake = $lookup;
        self::$reader = null;
    }

    /**
     * The open database. A php-fpm worker lives for many requests, so the file is reopened when the weekly update
     * has put a new one in its place (a new modification time).
     */
    private static function reader(): ?Reader
    {
        $path = (string) config('services.geoip.database');
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($path === '' || $mtime === false || ! is_readable($path)) {
            return self::$reader = null;
        }
        if (self::$reader && self::$openedPath === $path && self::$openedAt === $mtime) {
            return self::$reader;
        }
        try {
            self::$reader?->close();
        } catch (\Throwable) {
        }
        try {
            self::$reader = new Reader($path);
            [self::$openedPath, self::$openedAt] = [$path, $mtime];
        } catch (\Throwable $e) {
            Log::warning('GeoIP database not readable: ' . $e->getMessage());
            self::$reader = null;
        }

        return self::$reader;
    }
}
