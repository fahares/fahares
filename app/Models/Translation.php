<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One field of one record in one language (App\Models\Concerns\HasTranslations). */
class Translation extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // the tables read once a request (App\Support\Translations) are stale after a change
        static::saved(fn () => \App\Support\Translations::forget());
        static::deleted(fn () => \App\Support\Translations::forget());
    }
}
