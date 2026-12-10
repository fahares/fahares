<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A person or institution thanked on the «سپاس‌گزاری» page (step 14.499). The admin enters each one in the panel;
 * only visible ones are shown, so a name waits there until its owner has agreed to be named.
 * One may belong to several categories (step 14.501); the page shows it once, with them as labels (step 14.503). The order is the admin's, one
 * order for the whole list: a new one goes to the top.
 */
class Acknowledgment extends Model
{
    /** @i18n */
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
            'categories' => 'array',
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

    public function inCategory(string $category): bool
    {
        return in_array($category, $this->categories ?? [], true);
    }

    /** @return list<string> the labels of its categories, in the page's order */
    public function getCategoryLabelsAttribute(): array
    {
        return array_map(fn ($label) => __($label), array_values(array_filter(self::CATEGORIES, fn ($key) => $this->inCategory($key), ARRAY_FILTER_USE_KEY)));
    }
}
