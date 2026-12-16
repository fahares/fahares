@props([
    // The user whose picture is shown; null shows the same plain bust (an unnamed researcher)
    'user' => null,
    // The name shown beside the picture, when it differs from the account name (credit_name). No longer drawn (the
    // initial gave way to the bust in step 14.680); kept so that callers and the staff rule below stay as they were.
    'name' => null,
    // sm 24px, md 32px, lg 48px, xl 96px, 2xl 128px
    'size' => 'md',
    // «staff»: the seal of «ویراستار فهارس» instead of a person
    'kind' => null,
])
@php
    $box = match ($size) {
        'sm' => 'w-6 h-6',
        'lg' => 'w-12 h-12',
        'xl' => 'w-24 h-24',
        '2xl' => 'w-32 h-32',
        default => 'w-8 h-8',
    };
    $name = trim((string) ($name ?? $user?->name));
    $base = 'inline-flex items-center justify-center shrink-0 rounded-sm overflow-hidden leading-none select-none';
@endphp
{{-- A user's picture (backlog item 66), square since step 14.672: the uploaded or Google copy, or, with none, a plain
     bust on the paper (x-ui.no-picture, step 14.680; the initial of the name until then) --}}
@if($user?->avatar_url)
    <img src="{{ $user->avatar_url }}" alt="" loading="lazy" width="128" height="128" {{ $attributes->class([$base, $box, 'object-cover border border-line']) }}>
@elseif($kind === 'staff' && ! ($user && $name !== ''))
    <span aria-hidden="true" {{ $attributes->class([$base, $box, 'bg-gold/15 text-gold border border-gold/40']) }}>
        <svg class="w-[55%] h-[55%]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 20h9M16.5 3.5a2.1 2.1 0 013 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
    </span>
@else
    <span aria-hidden="true" {{ $attributes->class([$base, $box, 'bg-paper border border-line']) }}>
        <x-ui.no-picture />
    </span>
@endif
