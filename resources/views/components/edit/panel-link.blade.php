@props(['href', 'can', 'label' => __('ویرایش در پنل')])
{{-- The edit mode's way to a text of the site (the home page, a page, a post): a link to its form in the panel, for whoever
     holds that section's permission (backlog item 67, phase 3); not edited in place --}}
@can($can)
    <a href="{{ $href }}" x-show="$store.edit.on" x-cloak data-edit-panel-link
        {{ $attributes->merge(['class' => 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border border-emerald-700 bg-emerald-600 text-white text-xs font-bold hover:bg-emerald-700 transition']) }}>
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
        {{ $label }}
    </a>
@endcan
