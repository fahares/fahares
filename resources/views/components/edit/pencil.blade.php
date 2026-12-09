@props(['editor'])
{{-- The edit mode's ✎ of a column outside the suggestion registry (backlog item 67, phase 3): only in the edit mode, and
     only when App\Support\EditMode::editor gave an editor, i.e. the user holds the permission of its panel section --}}
@if($editor)
    <button type="button" x-show="$store.edit.on" x-cloak data-inline-key="{{ $editor['key'] }}"
        @click="$dispatch('edit-inline', @js($editor))"
        title="{{ __('ویرایش :label', ['label' => $editor['label']]) }}" aria-label="{{ __('ویرایش :label', ['label' => $editor['label']]) }}"
        {{ $attributes->merge(['class' => 'inline-flex items-center justify-center shrink-0 w-6 h-6 rounded-lg border border-emerald-700 bg-emerald-600 text-white hover:bg-emerald-700 transition cursor-pointer align-middle']) }}>
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
    </button>
@endif
