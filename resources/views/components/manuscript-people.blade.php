@props(['manuscript'])
{{-- People connected with the copy other than its scribes, grouped by role; with an invitation to add one --}}
@php
    $people = $manuscript->otherPeople()->with(['person', 'suggestion'])->get();
    $roles = \App\Models\ManuscriptPerson::ROLES;
@endphp
{{-- Empty: a row of the contribution box instead of an empty heading (step 14.132) --}}
@if($people->isEmpty())
    <x-suggest.contribute-item title="{{ __('اشخاص مرتبط با نسخه') }}" label="{{ __('افزودن مالک، واقف، مصحح…') }}" :payload="['general' => true, 'relation' => 'person_role']"
        hint="{{ __('مالکان، واقفان، مصححان، محشیان و دیگر اشخاصی که در این نسخه نشانی از خود گذاشته‌اند؛ اگر مهر، یادداشت تملک یا وقف‌نامه‌ای در نسخه دیده‌اید.') }}" />
@else
<x-ui.section x-data title="{{ __('اشخاص مرتبط با نسخه') }}">
    <x-slot:actions>
        <button type="button" @click="$dispatch('suggest-field', { general: true, relation: 'person_role' })"
            class="font-bold text-cinnabar hover:underline cursor-pointer">{{ __('+ افزودن مالک، واقف، مصحح…') }}</button>
    </x-slot:actions>
        <dl class="grid grid-cols-1 sm:grid-cols-[max-content_minmax(0,1fr)] gap-x-8 gap-y-1 sm:gap-y-3 text-sm m-0">
            @foreach($people->sortBy(fn ($p) => array_search($p->role, array_keys($roles), true))->groupBy('role') as $role => $group)
                <div class="contents">
                    <dt class="text-[13px] text-muted">{{ __($roles[$role] ?? $role) }}</dt>
                    <dd class="m-0 mb-2 sm:mb-0 space-y-1">
                        @foreach($group as $p)
                            <div>
                                {{-- The catalogue's own phrase before the name («حسب الامر», «به نام») --}}
                                @if($p->label_raw)<span class="text-[12px] text-muted" title="{{ __('تعبیر فهرست') }}">{{ $p->label_raw }}</span>@endif
                                @if($p->person)
                                    <a href="{{ route('people.show', $p->person) }}" class="font-semibold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $p->person->tr('name') }}</a>
                                    <x-ui.life :person="$p->person" />
                                @else
                                    <span class="font-semibold text-ink">{{ $p->name }}</span>
                                @endif
                                @if($p->note)<span class="text-[11px] text-muted">({{ $p->note }})</span>@endif
                                {{-- a row wrongly recorded: its removal is suggested from the row itself, as a work's (step 14.689) --}}
                                <button type="button" x-show="$store.suggest.on" x-cloak data-remove-person-role="{{ $p->id }}"
                                    @click="$dispatch('suggest-field', @js(['general' => true, 'relation' => 'person_role_removed', 'role' => $p->role, 'roleName' => $p->person ? null : $p->name, 'roleRowId' => $p->id, 'target' => $p->person ? ['id' => $p->person->id, 'label' => $p->person->name, 'url' => route('people.show', $p->person)] : null]))"
                                    class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد حذف') }}</button>
                                @if($p->suggestion?->credit_name)<span class="block text-[10px] text-muted">{{ __('به پیشنهاد :name', ['name' => $p->suggestion->credit_name]) }}</span>@endif
                            </div>
                        @endforeach
                    </dd>
                </div>
            @endforeach
        </dl>
</x-ui.section>
@endif
