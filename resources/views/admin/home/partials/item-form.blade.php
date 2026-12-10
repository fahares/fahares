@php
    $key = $item ? "item{$item->id}" : "new_{$section}";
    $input = 'admin-field w-full';
    $label = 'block font-bold text-ink mb-1';
    $otherLocales = array_diff_key(config('locales.supported'), [config('locales.default') => true]);
    $shownIn = $item ? ($item->locales === null || $item->locales === '' ? array_keys(config('locales.supported')) : explode(',', $item->locales)) : array_keys(config('locales.supported'));
@endphp
<form action="{{ $item ? route('admin.home.items.update', $item) : route('admin.home.items.store') }}" method="POST" enctype="multipart/form-data" class="grid gap-3 sm:grid-cols-2">
    @csrf
    @if($item) @method('PUT') @else <input type="hidden" name="section" value="{{ $section }}"> @endif

    <div>
        <label for="{{ $key }}_title" class="{{ $label }}">عنوان</label>
        <input type="text" name="title" id="{{ $key }}_title" value="{{ $item?->title }}" class="{{ $input }}" placeholder="{{ in_array($section, ['slides', 'hero']) ? 'متن جایگزین تصویر، برای نابینایان و موتورهای جست‌وجو' : 'مثلاً: ترقیمه' }}">
    </div>
    <div>
        <label for="{{ $key }}_credit" class="{{ $label }}">منبع تصویر</label>
        <input type="text" name="credit" id="{{ $key }}_credit" value="{{ $item?->credit }}" class="{{ $input }}" placeholder="مثلاً: موزۀ والترز W.634">
    </div>
    <div class="sm:col-span-2">
        <label for="{{ $key }}_subtitle" class="{{ $label }}">توضیح</label>
        <textarea name="subtitle" id="{{ $key }}_subtitle" rows="2" class="{{ $input }}">{{ $item?->subtitle }}</textarea>
    </div>
    <div>
        <label for="{{ $key }}_link" class="{{ $label }}">پیوند (اختیاری)</label>
        <input type="text" name="link_url" id="{{ $key }}_link" value="{{ $item?->link_url }}" class="{{ $input }}" dir="ltr" placeholder="/works/49903 یا https://…">
    </div>
    <div>
        <label for="{{ $key }}_image" class="{{ $label }}">{{ $item ? 'تصویر تازه (اختیاری)' : 'تصویر' }}</label>
        <x-admin.file name="image" :id="$key . '_image'" accept="image/jpeg,image/png,image/webp" :required="! $item" />
    </div>
    @foreach($otherLocales as $locale => $cfg)
        <fieldset class="sm:col-span-2 grid gap-3 sm:grid-cols-2 border border-line p-3">
            <legend class="px-1 font-bold text-ink">ترجمه: {{ $cfg['name'] }}</legend>
            <div>
                <label for="{{ $key }}_title_{{ $locale }}" class="{{ $label }}">عنوان</label>
                <input type="text" name="translations[{{ $locale }}][title]" id="{{ $key }}_title_{{ $locale }}" value="{{ $item?->written('title', $locale) }}" lang="{{ $locale }}" dir="{{ $cfg['dir'] }}" class="{{ $input }}">
            </div>
            <div>
                <label for="{{ $key }}_credit_{{ $locale }}" class="{{ $label }}">منبع تصویر</label>
                <input type="text" name="translations[{{ $locale }}][credit]" id="{{ $key }}_credit_{{ $locale }}" value="{{ $item?->written('credit', $locale) }}" lang="{{ $locale }}" dir="{{ $cfg['dir'] }}" class="{{ $input }}">
            </div>
            <div class="sm:col-span-2">
                <label for="{{ $key }}_subtitle_{{ $locale }}" class="{{ $label }}">توضیح</label>
                <textarea name="translations[{{ $locale }}][subtitle]" id="{{ $key }}_subtitle_{{ $locale }}" rows="2" lang="{{ $locale }}" dir="{{ $cfg['dir'] }}" class="{{ $input }}">{{ $item?->written('subtitle', $locale) }}</textarea>
            </div>
        </fieldset>
    @endforeach
    @if($otherLocales)
        <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-1">
            <span class="font-bold text-ink">نمایش در:</span>
            @foreach(config('locales.supported') as $locale => $cfg)
                <label class="inline-flex items-center gap-2 cursor-pointer"><input type="checkbox" name="show_in[]" value="{{ $locale }}" {{ in_array($locale, $shownIn, true) ? 'checked' : '' }} class="accent-cinnabar"> {{ $cfg['name'] }}</label>
            @endforeach
        </div>
    @endif
    <div class="sm:col-span-2 flex flex-wrap items-center gap-5">
        <label class="inline-flex items-center gap-2 cursor-pointer"><input type="checkbox" name="is_active" value="1" {{ ($item?->is_active ?? true) ? 'checked' : '' }} class="accent-cinnabar"> نمایش در سایت</label>
        @if($section === 'slides')
            <label class="inline-flex items-center gap-2 cursor-pointer"><input type="checkbox" name="show_caption" value="1" {{ $item?->show_caption ? 'checked' : '' }} class="accent-cinnabar"> عنوان و توضیح روی بنر نوشته شود (برای تصویری که خودش نوشته ندارد)</label>
        @endif
        <button type="submit" class="ms-auto inline-flex items-center gap-1.5 px-4 py-2 rounded-sm text-xs font-semibold bg-cinnabar text-on-cinnabar hover:opacity-90 transition cursor-pointer">{{ $item ? 'ذخیره' : 'افزودن' }}</button>
    </div>
</form>
