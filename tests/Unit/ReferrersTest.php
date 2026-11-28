<?php

namespace Tests\Unit;

use App\Support\PageViews;
use App\Support\Referrers;
use PHPUnit\Framework\TestCase;

class ReferrersTest extends TestCase
{
    public function test_referring_domains_fall_in_their_groups(): void
    {
        $groups = [
            'google.com' => 'google',
            'google.co.uk' => 'google',
            'scholar.google.com' => 'google',
            'com.google.android.googlequicksearchbox' => 'google',
            'accounts.google.com' => 'sign_in',
            'mail.google.com' => 'messaging',
            'com.google.android.gm' => 'messaging',
            'org.telegram.messenger' => 'messaging',
            't.me' => 'messaging',
            'mail.yahoo.com' => 'messaging',
            'mail.yahoo.co.jp' => 'messaging',
            'org.telegram.gold' => 'messaging',
            'the.best.gram' => 'messaging',
            'l.splus.ir' => 'messaging',
            'yandex.net' => 'engines',
            'fahares.net' => 'self',
            'bing.com' => 'engines',
            'search.yahoo.com' => 'engines',
            'translate.google.com' => 'sites',
            'w3schools.com' => 'sites',
            'ntp.msn.com' => 'sites',
            '' => 'direct',
            PageViews::SELF => 'self',
        ];
        foreach ($groups as $host => $group) {
            $this->assertSame($group, Referrers::group($host), $host);
        }
    }

    public function test_apps_are_shown_by_name_and_sites_by_domain(): void
    {
        $this->assertSame('Gmail (برنامه)', Referrers::label('com.google.android.gm'));
        $this->assertSame('تلگرام (برنامه)', Referrers::label('org.telegram.messenger'));
        $this->assertSame('برنامۀ Google', Referrers::label('com.google.android.googlequicksearchbox'));
        $this->assertSame('w3schools.com', Referrers::label('w3schools.com'));
    }
}
