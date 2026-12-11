{{-- The edit mode's editor for the columns outside the suggestion registry (resources/js/inline-edit.js), once per page
     for whoever may use the edit mode (App\Support\EditMode::allowed); the record pages' own fields use <x-suggest.desk> --}}
@php
    $inputClass = 'w-full px-3 py-2.5 rounded-sm border border-line-strong bg-paper text-ink text-[15px] leading-relaxed focus:border-emerald-600 focus:ring-4 focus:ring-emerald-600/15 outline-none transition';
    $config = [
        'url' => route('admin.inline.update'),
        'logoUrl' => route('admin.inline.logo'),
        'undoUrl' => route('admin.suggestions.direct-edit.undo', ['log' => '__LOG__']),
        'csrf' => csrf_token(),
    ];
@endphp
<div x-data="inlineEdit(@js($config))" @edit-inline.window="start($event.detail)" @keydown.escape.window="open = false" data-inline-desk>
    <template x-teleport="body">
        <div x-show="open" x-cloak x-transition.opacity role="dialog" :aria-label="editor ? '{{ __('ویرایش :label') }}'.replace(':label', () => editor.label) : ''" data-inline-edit
            @click.outside="if (!saving && !$event.target.closest('[data-inline-key]')) open = false"
            @keydown.ctrl.enter.prevent="save()" @keydown.meta.enter.prevent="save()"
            @scroll.window.passive="open && place()" @resize.window="open && place()"
            :style="{ position: 'fixed', top: pos.top + 'px', left: pos.left + 'px', width: pos.width + 'px' }"
            class="z-50 max-h-[80vh] overflow-y-auto p-3 rounded-sm bg-surface border-2 border-emerald-600 shadow-2xl text-start text-sm space-y-2">
            <div class="flex items-baseline justify-between gap-2">
                <span class="font-bold text-ink" x-text="editor?.label"></span>
                <span class="text-[11px] text-muted">{!! __('ذخیره: :save · انصراف: :cancel', ['save' => '<kbd dir="ltr">Ctrl+Enter</kbd>', 'cancel' => '<kbd dir="ltr">Esc</kbd>']) !!}</span>
            </div>
            <div x-ref="inputs" class="space-y-2">
                <template x-for="input in (editor?.inputs ?? [])" :key="input.name">
                    <label class="grid gap-1">
                        <span x-show="editor.inputs.length > 1 && input.input !== 'checkbox'" class="text-xs font-bold text-ink" x-text="input.label"></span>
                        <template x-if="input.input === 'textarea' || input.input === 'lines'">
                            <textarea x-model="values[input.name]" :rows="input.input === 'lines' ? 5 : 7" class="{{ $inputClass }}"></textarea>
                        </template>
                        {{-- a library's logo (step 14.476): the image now, a new file, or none --}}
                        <template x-if="input.input === 'image'">
                            <span class="grid gap-2">
                                <img x-show="input.value && !removeImage && !files[input.name]" :src="input.value" alt="" class="max-h-24 w-auto justify-self-start rounded-sm border border-line bg-[#FBF8F1] p-2">
                                <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-inline-file
                                    @change="files[input.name] = $event.target.files[0] ?? null; removeImage = false"
                                    class="block w-full text-xs file:me-3 file:px-3 file:py-1.5 file:rounded-sm file:border file:border-line-strong file:bg-paper file:font-bold file:cursor-pointer">
                                <span class="text-[11px] text-muted">{{ __('PNG، JPG، WebP یا GIF، تا ۲ مگابایت؛ نه SVG. بلندی دست‌کم ۲۰۰ پیکسل تا روی صفحه‌های پرتراکم تیز بماند.') }}</span>
                                <span x-show="input.value" class="flex items-center gap-1.5 text-xs">
                                    <input type="checkbox" x-model="removeImage" @change="if (removeImage) { files[input.name] = null; $el.closest('label').querySelector('[data-inline-file]').value = '' }">
                                    {{ __('حذف نشان') }}
                                </span>
                            </span>
                        </template>
                        {{-- a list of labelled links (step 14.482): a row each, its kind, its label and its URL --}}
                        <template x-if="input.input === 'links'">
                            <span class="grid gap-2" data-inline-links>
                                <template x-for="(link, i) in values[input.name]" :key="i">
                                    <span class="grid gap-1 p-2 rounded-sm border border-line bg-paper">
                                        <span class="flex gap-1.5">
                                            <select x-model="link.kind" class="shrink-0 px-2 py-1.5 rounded-sm border border-line-strong bg-surface text-ink text-xs">
                                                <template x-for="(name, kind) in input.kinds" :key="kind">
                                                    <option :value="kind" x-text="name" :selected="kind === link.kind"></option>
                                                </template>
                                            </select>
                                            <input type="text" x-model="link.label" :placeholder="'{{ __('برچسب (اگر خالی بماند: :kind)') }}'.replace(':kind', () => input.kinds[link.kind] ?? '')" @keydown.enter.prevent="save()" class="{{ $inputClass }} !py-1.5 text-[13px]">
                                            <button type="button" @click="removeLink(input, i)" title="{{ __('حذف این پیوند') }}" class="shrink-0 px-2 rounded-sm border border-line-strong text-muted hover:text-cinnabar hover:border-cinnabar cursor-pointer">×</button>
                                        </span>
                                        <input type="url" x-model="link.url" dir="ltr" placeholder="https://…" @keydown.enter.prevent="save()" class="{{ $inputClass }} !py-1.5 text-[13px] font-mono text-start">
                                        <span x-show="errors[input.name + '.' + i + '.url'] || errors[input.name + '.' + i + '.kind']" x-text="errors[input.name + '.' + i + '.url'] || errors[input.name + '.' + i + '.kind']" class="text-xs text-red-600 dark:text-red-400 font-bold"></span>
                                    </span>
                                </template>
                                <button type="button" @click="addLink(input)" class="justify-self-start px-3 py-1 rounded-sm border border-line-strong text-xs font-bold cursor-pointer hover:border-emerald-600">{{ __('+ پیوند دیگر') }}</button>
                            </span>
                        </template>
                        <template x-if="input.input === 'checkbox'">
                            <span class="flex items-center gap-1.5 text-xs">
                                <input type="checkbox" :checked="values[input.name] === '1'" @change="values[input.name] = $event.target.checked ? '1' : ''">
                                <span x-text="input.label"></span>
                            </span>
                        </template>
                        <template x-if="!['textarea', 'lines', 'image', 'checkbox', 'links'].includes(input.input)">
                            <input type="text" x-model="values[input.name]" @keydown.enter.prevent="save()" :inputmode="input.input === 'year' ? 'numeric' : null" :class="input.input === 'year' && 'font-mono !w-32'" class="{{ $inputClass }}">
                        </template>
                        <span x-show="errors[input.name]" x-text="errors[input.name]" class="text-xs text-red-600 dark:text-red-400 font-bold"></span>
                    </label>
                </template>
            </div>
            <p x-show="errors.form" x-text="errors.form" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
            <div class="flex items-center gap-2">
                <button type="button" @click="save()" :disabled="saving" data-inline-edit-save
                    class="px-4 py-1.5 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold cursor-pointer disabled:opacity-50"
                    x-text="saving ? '{{ __('در حال ذخیره…') }}' : '{{ __('ذخیره') }}'"></button>
                <button type="button" @click="open = false" class="px-3 py-1.5 rounded-sm border border-line-strong font-bold cursor-pointer">{{ __('انصراف') }}</button>
            </div>
        </div>
    </template>

    <div x-show="undo" x-cloak x-transition.opacity role="status" data-inline-edit-undo
        class="fixed bottom-24 inset-x-4 sm:inset-x-auto sm:left-1/2 sm:-translate-x-1/2 z-40 max-w-md mx-auto px-4 py-2.5 rounded-sm bg-surface border border-emerald-600 shadow-xl flex items-center gap-3 text-[13px]">
        <span class="flex-1 text-ink" x-text="undo ? (undo.error || (undo.undone ? '{{ __('«:label» بازگردانده شد.') }}'.replace(':label', () => undo.label) : (undo.id ? '{{ __('«:label» ذخیره شد.') }}'.replace(':label', () => undo.label) : '{{ __('تغییری در «:label» نبود.') }}'.replace(':label', () => undo.label)))) : ''"></span>
        <button type="button" x-show="undo && undo.id && !undo.error" @click="takeBack()" :disabled="undoBusy"
            class="shrink-0 px-3 py-1 rounded-sm border border-line-strong font-bold text-cinnabar hover:border-cinnabar cursor-pointer disabled:opacity-50">{{ __('بازگردانی') }}</button>
    </div>

    <!-- The edit mode's banner on pages without a record's desk (the desk has its own) -->
    <div x-show="$store.edit.on && !document.querySelector('[data-edit-banner]')" x-cloak x-transition
        class="fixed bottom-4 inset-x-4 sm:inset-x-auto sm:left-1/2 sm:-translate-x-1/2 z-40 max-w-xl mx-auto p-3 sm:px-4 rounded-sm bg-[#10241C] text-[#E3F2EA] border border-emerald-500/60 shadow-2xl flex items-center gap-3 text-[13px]">
        <div class="flex-1 leading-relaxed">{!! __(':title ✎ های سبز این صفحه را می‌توانید همین‌جا ویرایش کنید.', ['title' => '<strong class="text-emerald-300">' . e(__('حالت ویرایش.')) . '</strong>']) !!}</div>
        <button type="button" @click="$store.edit.toggle()" class="shrink-0 px-4 py-2 rounded-sm border border-emerald-100/40 hover:bg-white/10 font-bold cursor-pointer">{{ __('پایان') }}</button>
    </div>
</div>
