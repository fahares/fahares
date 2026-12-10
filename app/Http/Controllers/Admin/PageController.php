<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Page;
use Illuminate\Http\Request;

/**
 * Editing the fixed pages of the site, such as «درباره ما».
 */
class PageController extends Controller
{
    public function edit(Page $page)
    {
        return view('admin.pages.edit', compact('page'));
    }

    public function update(Request $request, Page $page)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'body' => 'nullable|string|max:200000',
            'translations' => 'nullable|array',
            'translations.*' => 'nullable|array',
            'translations.*.title' => 'nullable|string|max:255',
            'translations.*.body' => 'nullable|string|max:200000',
        ]);
        $translations = (array) ($data['translations'] ?? []);
        unset($data['translations']);

        $old = $page->only(['title', 'body']);
        $page->fill($data);

        if ($page->isDirty()) {
            $page->user_id = auth()->id();
            $page->save();

            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => Page::class,
                'auditable_id' => $page->id,
                'action' => 'update',
                'old_values' => $old,
                'new_values' => $page->only(['title', 'body']),
                'ip_address' => $request->ip(),
            ]);
        }

        // The page's texts for the other languages; an empty one is removed (the Persian text shows there)
        $locales = array_diff(array_keys(config('locales.supported')), [config('locales.default')]);
        foreach ($translations as $locale => $fields) {
            if (! in_array($locale, $locales, true)) {
                continue;
            }
            foreach (Page::TRANSLATABLE as $field) {
                if (array_key_exists($field, $fields)) {
                    $page->setTranslation($field, $locale, $fields[$field], auth()->id());
                }
            }
        }

        return back()->with('success', "صفحۀ «{$page->title}» ذخیره شد.");
    }
}
