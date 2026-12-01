{{-- The submitter's edits and retractions (backlog item 33): each change against the text after it, newest first --}}
@php
    use App\Support\WordDiff;

    $revisions = $suggestion->revisions()->with('user')->get();
    $statusNames = ['pending' => 'در انتظار داوری', 'rejected' => 'ردشده', 'retracted' => 'پس‌گرفته'];
    $payloadNames = ['target_id' => 'رکورد مقصد', 'role' => 'نقش یا نوع رابطه', 'name' => 'نام', 'volume_id' => 'جلد', 'shelfmark' => 'شمارۀ تازه',
        'person_id' => 'شخص پیوندخورده', 'pair' => 'آوانگاری', 'files' => 'تصویرها', 'row_id' => 'ردیف'];
    $text = fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v;
@endphp
@if($revisions->isNotEmpty())
    <details class="p-3 rounded-sm border border-sky-200 dark:border-sky-900 bg-sky-50/60 dark:bg-sky-950/20 space-y-2" data-revisions @if($suggestion->status === 'pending') open @endif>
        <summary class="cursor-pointer font-bold text-sky-900 dark:text-sky-200">
            پیشنهاددهنده {{ \App\Support\Fa::num($revisions->where('action', 'edit')->count()) }} بار ویرایش کرده است
            @if($suggestion->edited_at)<span class="font-normal text-muted">(آخرین بار {{ \App\Support\Jalali::format($suggestion->edited_at, 'long') }})</span>@endif
        </summary>
        <ol class="space-y-3 pt-2">
            @foreach($revisions as $i => $rev)
                @php
                    // what came after this change: the next revision's «before», or the suggestion as it is now
                    $after = $i === 0 ? $suggestion->only(['suggested_value', 'rationale_citation', 'payload']) : $revisions[$i - 1]->before;
                    $beforePayload = (array) ($rev->before['payload'] ?? []);
                    $afterPayload = (array) ($after['payload'] ?? []);
                    unset($beforePayload['pair_current'], $afterPayload['pair_current']);
                    $payloadChanged = collect(array_keys($beforePayload + $afterPayload))
                        ->filter(fn ($k) => $text($beforePayload[$k] ?? null) !== $text($afterPayload[$k] ?? null))->values();
                @endphp
                <li class="space-y-1.5 pb-3 border-b border-line last:border-0" data-revision="{{ $rev->id }}">
                    <div class="text-xs text-muted">
                        {{ \App\Support\Jalali::format($rev->created_at, 'long') }} ·
                        @if($rev->action === 'retract')
                            <b class="text-ink">پس گرفت</b>
                        @else
                            <b class="text-ink">ویرایش کرد</b>
                            @if($rev->status_before !== 'pending')
                                و پیشنهاد {{ $statusNames[$rev->status_before] ?? $rev->status_before }} را به صف برگرداند
                            @endif
                        @endif
                    </div>
                    @if($rev->action === 'edit')
                        @foreach(['suggested_value' => 'متن', 'rationale_citation' => 'مستند'] as $key => $label)
                            @php $ops = WordDiff::ops(trim((string) ($rev->before[$key] ?? '')), trim((string) ($after[$key] ?? ''))); @endphp
                            @if(WordDiff::changed($ops))
                                <div><span class="text-xs font-bold text-muted">{{ $label }}:</span> <x-admin.word-diff :ops="WordDiff::compact($ops)" class="text-ink" /></div>
                            @endif
                        @endforeach
                        @foreach($payloadChanged as $key)
                            <div class="text-xs"><span class="font-bold text-muted">{{ $payloadNames[$key] ?? $key }}:</span>
                                <del class="line-through decoration-cinnabar">{{ \Illuminate\Support\Str::limit($text($beforePayload[$key] ?? '—'), 120) }}</del>
                                ← <ins class="no-underline text-emerald-800 dark:text-emerald-300">{{ \Illuminate\Support\Str::limit($text($afterPayload[$key] ?? '—'), 120) }}</ins>
                            </div>
                        @endforeach
                        @if(! empty($rev->before['public_note']))
                            <div class="text-xs"><span class="font-bold text-muted">یادداشت داور در رد پیشین:</span> <span class="whitespace-pre-line">{{ $rev->before['public_note'] }}</span></div>
                        @endif
                    @endif
                </li>
            @endforeach
        </ol>
    </details>
@endif
