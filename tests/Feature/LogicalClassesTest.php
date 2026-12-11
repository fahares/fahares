<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Step 14.654: the public templates name a side by the reading direction (ms-, pe-, start-, text-end, border-s,
 * rounded-e), not by left and right, so a left-to-right language of the site mirrors by itself. On a right-to-left
 * page «start» is the right and «end» the left: ml-2 is me-2, text-left is text-end, right-0 is start-0.
 */
class LogicalClassesTest extends TestCase
{
    /** A class of a physical side: ml-2, sm:pr-4, -left-1, text-left, border-r, rounded-tl-lg */
    private const PHYSICAL = '/(?<![\w\-.\/$>])(?:[a-z0-9\-\[\]&:>*]+:)*!?-?(?:'
        . '(?:m|p|scroll-m|scroll-p)[lr]-(?:\d[\w.\/]*|\[[^\]\s]+\]|px|auto)'
        . '|(?:left|right)-(?:\d[\w.\/]*|\[[^\]\s]+\]|px|full|auto)'
        . '|text-(?:left|right)|float-(?:left|right)'
        . '|border-[lr](?:-[\w.\/\[\]#%]+)?|rounded-(?:[lr]|[tb][lr])(?:-[\w.\[\]]+)?'
        . ')!?(?![\w\-\/.\[(])/';

    /**
     * Where a physical side is meant:
     * - a thing centred by left-1/2 with -translate-x-1/2 (the shift has no logical form);
     * - the eye button of a password field and the room kept for it (pl-11): the field is always left-to-right, and
     *   its own direction, not the page's, would decide a logical padding.
     */
    private static function meant(string $path, string $line, string $class): bool
    {
        return (str_contains($class, 'left-1/2') && str_contains($line, '-translate-x-1/2'))
            || ($path === 'components/password-toggle.blade.php' && $class === 'left-2')
            || ($class === 'pl-11' && (str_starts_with($path, 'auth/') || str_contains($line, 'password')));
    }

    public function test_public_templates_name_sides_by_the_reading_direction(): void
    {
        $left = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            $path = str_replace(resource_path('views') . '/', '', (string) $file);
            if (! str_ends_with($path, '.blade.php') || $path === 'welcome.blade.php'
                || preg_match('#^(admin/|components/admin/|vendor/|layouts/admin\.)#', $path)) {
                continue;
            }
            foreach (explode("\n", file_get_contents((string) $file)) as $n => $line) {
                preg_match_all(self::PHYSICAL, $line, $m);
                foreach ($m[0] as $class) {
                    if (! self::meant($path, $line, $class)) {
                        $left[] = $path . ':' . ($n + 1) . ' ' . $class;
                    }
                }
            }
        }

        $this->assertSame([], $left, 'Write the logical class: ml→me, mr→ms, pl→pe, pr→ps, left→end, right→start, '
            . 'text-left→text-end, text-right→text-start, border-l→border-e, border-r→border-s, rounded-l→rounded-e, '
            . 'rounded-r→rounded-s (on an element with dir="ltr" the other way round)');
    }

    /** A heading cell under a logical alignment takes its table's side instead of centring itself */
    public function test_the_stylesheet_keeps_heading_cells_on_their_tables_side(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression('/@layer base \{\s*:where\(\.text-start, \.text-end\) th \{ text-align: inherit; \}/', $css);
        $this->assertStringContainsString('html[dir="ltr"] body { direction: ltr; text-align: left; }', $css);
    }
}
