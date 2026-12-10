{{-- A chart of a scope with too little data to draw (min_sample): $n records, $what («نسخۀ تاریخ‌دار» …) --}}
<p class="text-sm text-muted py-4 text-center">
    @if($n > 0)
        {{ __('در این دامنه تنها :n :what هست که برای این نمودار بسنده نیست.', ['n' => \App\Support\Num::num($n), 'what' => $what]) }}
    @else
        {{ __('در این دامنه :what نیست.', ['what' => $what]) }}
    @endif
</p>
