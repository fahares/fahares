@php
    $key = $item ? "ack{$item->id}" : 'new';
    $input = 'admin-field w-full';
    $label = 'block font-bold text-ink mb-1';
@endphp
<form action="{{ $item ? route('admin.acknowledgments.update', $item) : route('admin.acknowledgments.store') }}" method="POST" class="grid gap-3 sm:grid-cols-2">
    @csrf
    @if($item) @method('PUT') @endif

    <div>
        <label for="{{ $key }}_name" class="{{ $label }}">نام</label>
        <input type="text" name="name" id="{{ $key }}_name" value="{{ $item?->name }}" class="{{ $input }} font-bold" required>
    </div>
    <div>
        <label for="{{ $key }}_title" class="{{ $label }}">عنوان یا وابستگی <span class="font-normal text-muted">(اختیاری)</span></label>
        <input type="text" name="title" id="{{ $key }}_title" value="{{ $item?->title }}" class="{{ $input }}" placeholder="مثلاً: کتابدار کتابخانۀ …">
    </div>
    <fieldset class="sm:col-span-2">
        <legend class="{{ $label }}">دسته‌ها <span class="font-normal text-muted">(یک یا چند؛ نام زیر هر دستۀ برگزیده نمایش داده می‌شود)</span></legend>
        <div class="flex flex-wrap gap-x-5 gap-y-2">
            @foreach(\App\Models\Acknowledgment::CATEGORIES as $value => $text)
                <label class="inline-flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="categories[]" value="{{ $value }}" @checked($item?->inCategory($value)) class="accent-cinnabar"> {{ $text }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <div class="sm:col-span-2">
        <label for="{{ $key }}_helped_on" class="{{ $label }}">تاریخ <span class="font-normal text-muted">(شمسی، اختیاری؛ ماه و سال آن نمایش داده می‌شود)</span></label>
        <input type="text" name="helped_on" id="{{ $key }}_helped_on" value="{{ $item?->helped_on ? \App\Support\Jalali::format($item->helped_on) : '' }}" class="{{ $input }}" dir="ltr" placeholder="۱۴۰۵/۹/۱۰">
    </div>
    <div class="sm:col-span-2">
        <label for="{{ $key }}_description" class="{{ $label }}">شرح یاری</label>
        <textarea name="description" id="{{ $key }}_description" rows="2" class="{{ $input }}">{{ $item?->description }}</textarea>
    </div>
    <div class="sm:col-span-2">
        <label for="{{ $key }}_url" class="{{ $label }}">پیوند <span class="font-normal text-muted">(اختیاری؛ مثلاً صفحۀ شخص در فهارس)</span></label>
        <input type="text" name="url" id="{{ $key }}_url" value="{{ $item?->url }}" class="{{ $input }}" dir="ltr" placeholder="/people/123 یا https://…">
    </div>
    <div class="sm:col-span-2">
        <label for="{{ $key }}_note" class="{{ $label }}">یادداشت داخلی <span class="font-normal text-muted">(در سایت نمایش داده نمی‌شود؛ مثلاً کِی و چگونه اجازۀ ذکر نام داده شد)</span></label>
        <textarea name="note" id="{{ $key }}_note" rows="2" class="{{ $input }}">{{ $item?->note }}</textarea>
    </div>
    <div class="sm:col-span-2 flex flex-wrap items-center gap-5">
        <label class="inline-flex items-center gap-2 cursor-pointer"><input type="checkbox" name="is_visible" value="1" {{ $item?->is_visible ? 'checked' : '' }} class="accent-cinnabar"> نمایش در سایت</label>
        <button type="submit" class="ms-auto inline-flex items-center gap-1.5 px-4 py-2 rounded-sm text-xs font-semibold bg-cinnabar text-on-cinnabar hover:opacity-90 transition cursor-pointer">{{ $item ? 'ذخیره' : 'افزودن' }}</button>
    </div>
</form>
