<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A person or institution thanked on the «سپاس‌گزاری» page (step 14.499). The admin enters each one in the panel;
 * only visible ones are shown, so a name waits there until its owner has agreed to be named.
 * Within a category the order is the admin's: a new one goes to the top.
 */
class Acknowledgment extends Model
{
    public const CATEGORIES = [
        'sources' => 'منابع و تصویر نسخه‌ها',
        'institutions' => 'کتابخانه‌ها و مؤسسه‌ها',
        'data' => 'اصلاح و تکمیل داده‌ها',
        'scholarly' => 'مشاورۀ علمی',
        'technical' => 'یاری فنی',
        'support' => 'حمایت',
        'other' => 'دیگر یاری‌ها',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'helped_on' => 'date',
            'is_visible' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderByDesc('id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_visible', true);
    }

    public function getCategoryLabelAttribute(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }
}
