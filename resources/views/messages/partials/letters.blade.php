{{-- The letters of a thread (backlog item 91). $staffView shows the staff member's own name, and a delete button for a
     letter that came twice (item 115); the user sees only the site's name. A deleted letter is not listed. --}}
@php $staffView = $staffView ?? false; @endphp
<ol class="space-y-3">
    @foreach($thread->messages as $m)
        <li @class(['p-3 sm:p-4 rounded-sm border leading-7', 'bg-paper border-line' => $m->is_staff, 'bg-surface border-cinnabar/30 ms-4 sm:ms-10' => ! $m->is_staff])>
            <div class="flex flex-wrap items-baseline justify-between gap-2 text-[11px] text-muted mb-1">
                <span class="font-bold text-ink">
                    @if($m->is_staff)
                        {{ $staffView ? ($m->author?->name ?? __('کاربر حذف‌شده')) . ' (' . $thread->staffLabel() . ')' : $thread->staffLabel() }}
                    @else
                        {{ $staffView ? $thread->user?->name : __('شما') }}
                    @endif
                </span>
                <span class="inline-flex flex-wrap items-baseline gap-2">
                    <span>
                        @if($m->via === 'email')<span>{{ __('از راه ایمیل ·') }}</span>@endif
                        @jdate($m->created_at, 'long_time')
                    </span>
                    @if($staffView && auth()->user()?->can($thread->staffPermission()))
                        {{-- A letter that came twice (backlog item 115): hidden from the user and from the unread counts --}}
                        <form action="{{ route('admin.letters.destroy', $m) }}" method="POST" class="inline"
                              onsubmit="return confirm('{{ __('این پیام از گفت‌وگو حذف شود؟ کاربر دیگر آن را نمی‌بیند؛ ایمیلی که پیش‌تر رفته پس گرفته نمی‌شود.') }}')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-cinnabar hover:underline cursor-pointer" title="{{ __('حذف پیام تکراری') }}">{{ __('حذف') }}</button>
                        </form>
                    @endif
                </span>
            </div>
            @if($m->body !== '')<div class="whitespace-pre-line break-words text-ink">{{ $m->body }}</div>@endif
            @if($m->attachments->isNotEmpty())
                {{-- Pictures attached to an email reply (step 14.36) --}}
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach($m->attachments as $a)
                        @if(str_starts_with((string) $a->content_type, 'image/'))
                            <a href="{{ route('messages.attachment', $a) }}" target="_blank" rel="noopener" class="block border border-line rounded-sm bg-paper hover:border-cinnabar" title="{{ $a->filename }}">
                                <img src="{{ route('messages.attachment', $a) }}" alt="{{ $a->filename }}" loading="lazy" class="h-32 w-auto max-w-[14rem] object-contain">
                            </a>
                        @else
                            {{-- A file that is no picture (a PDF, step 14.251): its name and size, as a download --}}
                            <a href="{{ route('messages.attachment', $a) }}" class="flex items-center gap-2 px-3 py-2 border border-line rounded-sm bg-paper hover:border-cinnabar text-ink" data-attachment-file>
                                <span class="font-bold text-cinnabar text-xs">{{ strtoupper(\Illuminate\Support\Str::afterLast((string) $a->content_type, '/')) }}</span>
                                <span class="break-all">{{ $a->filename }}</span>
                                <span class="text-xs text-muted whitespace-nowrap">{{ \App\Messaging\EmailAttachments::size((int) $a->size) }}</span>
                            </a>
                        @endif
                    @endforeach
                </div>
            @endif
        </li>
    @endforeach
</ol>
