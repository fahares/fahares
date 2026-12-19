{{-- The record's places and texts in a union catalogue compiled from the printed catalogues (Fankha), after the
     first-hand sources under their own heading (backlog item 147). Shown open like every other source (step 14.236 had
     folded them; the user asked them open again). Whether the reader gets them at all is the source's visibility
     (App\Support\SourceVisibility, steps 14.376 and 14.426), decided before this component. --}}
<div {{ $attributes->merge(['class' => 'space-y-3']) }} data-secondary-sources>
    <div class="flex flex-wrap items-center gap-x-1 gap-y-0.5 text-xs text-muted">
        <span class="font-semibold">{{ __('مأخذ دست دوم') }}</span>
        <span class="text-[11px]">{{ __('(گردآوری از فهرست‌های چاپی)') }}</span>
    </div>
    <div class="space-y-4">
        {{ $slot }}
    </div>
</div>
