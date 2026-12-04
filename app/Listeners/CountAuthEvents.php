<?php

namespace App\Listeners;

use App\Support\SiteMetrics;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;

/** The day's counts of account events, without names (step 14.535) */
class CountAuthEvents
{
    public function handleLogin(Login $event): void
    {
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            SiteMetrics::countAuth($event->remember && ! request()->isMethod('POST') ? 'remember' : 'login');
        }
    }

    public function handleFailed(Failed $event): void
    {
        SiteMetrics::countAuth('failed');
    }

    public function handleLockout(Lockout $event): void
    {
        SiteMetrics::countAuth('lockout');
    }

    public function handleRegistered(Registered $event): void
    {
        SiteMetrics::countAuth('register');
    }

    public function handleVerified(Verified $event): void
    {
        SiteMetrics::countAuth('verified');
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        SiteMetrics::countAuth('reset');
    }

    public function handleLogout(Logout $event): void
    {
        SiteMetrics::countAuth('logout');
    }
}
