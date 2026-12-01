@props(['record', 'name' => 'links', 'hint' => null])

{{-- A record's external links in a panel form (step 14.482, backlog items 180 and 7): a row each, its kind, its label
     and its URL, sent as links[i][kind|label|url]; links_sent tells the controller the form had this field --}}
@php
    $kinds = \App\Support\ExternalLinks::kinds($record);
    $rows = old($name, array_map(fn ($l) => ['kind' => $l['kind'] ?? 'other', 'label' => (string) ($l['label'] ?? ''), 'url' => (string) ($l['url'] ?? '')], (array) ($record->links ?? [])));
    $rows = array_values((array) $rows) ?: [['kind' => array_key_first($kinds), 'label' => '', 'url' => '']];
@endphp
<x-admin.field label="پیوندها" :hint="$hint ?? 'هر پیوند نوعی دارد و برچسبی؛ برچسب خالی یعنی نام همان نوع. نشانی با https:// آغاز شود. ردیف بی‌نشانی و بی‌برچسب نادیده گرفته می‌شود.'" data-admin-links>
    <input type="hidden" name="{{ $name }}_sent" value="1">
    <div x-data="{ rows: @js($rows), kinds: @js($kinds) }" class="space-y-2">
        <template x-for="(row, i) in rows" :key="i">
            <div class="grid gap-1.5 sm:grid-cols-[10rem_minmax(0,1fr)_minmax(0,1.4fr)_auto] items-start">
                <select :name="'{{ $name }}[' + i + '][kind]'" x-model="row.kind" class="admin-field w-full">
                    <template x-for="(label, kind) in kinds" :key="kind">
                        <option :value="kind" x-text="label" :selected="kind === row.kind"></option>
                    </template>
                </select>
                <input type="text" :name="'{{ $name }}[' + i + '][label]'" x-model="row.label" :placeholder="'برچسب (خالی: ' + (kinds[row.kind] ?? '') + ')'" maxlength="255" class="admin-field w-full">
                <input type="url" :name="'{{ $name }}[' + i + '][url]'" x-model="row.url" dir="ltr" placeholder="https://…" class="admin-field w-full font-mono text-left">
                <button type="button" @click="rows.splice(i, 1)" title="حذف این پیوند" class="px-2.5 py-1.5 rounded-sm border border-line-strong text-muted hover:text-cinnabar cursor-pointer">×</button>
            </div>
        </template>
        <button type="button" @click="rows.push({ kind: Object.keys(kinds).find((k) => !rows.some((r) => r.kind === k)) ?? 'other', label: '', url: '' })"
            class="px-3 py-1 rounded-sm border border-line-strong text-xs font-bold cursor-pointer hover:border-cinnabar">+ پیوند دیگر</button>
    </div>
    @foreach($errors->get($name . '*') as $messages)
        <p class="text-xs font-bold text-cinnabar">{{ $messages[0] }}</p>
        @break
    @endforeach
</x-admin.field>
