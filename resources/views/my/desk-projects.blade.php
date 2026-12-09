{{-- The desk's projects tab (step 14.564): a box to make a project, then the projects, the latest changed first. --}}
@php use App\Support\Num; @endphp
<div class="space-y-4" data-desk-projects>
    <form method="post" action="{{ route('desk.projects.store') }}" class="bg-surface p-4 rounded-sm border border-line shadow-sm grid gap-2 sm:grid-cols-[1fr_auto]">
        @csrf
        <input type="text" name="title" required maxlength="120" placeholder="عنوان پروژۀ تازه، مانند «نسخه‌های شرح لمعه»"
               class="rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-sm text-ink">
        <button class="px-4 py-1.5 rounded-full bg-cinnabar text-white text-xs font-bold">ساختن پروژه</button>
        <textarea name="description" rows="2" maxlength="5000" placeholder="شرح (اختیاری)"
                  class="sm:col-span-2 rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-sm text-ink leading-relaxed"></textarea>
        @error('title')<p class="sm:col-span-2 text-xs text-red-600">{{ $message }}</p>@enderror
    </form>
    <p class="text-[11px] text-muted">هر پروژه را می‌توان از صفحۀ خودش با پیوند فقط‌خواندنی به دیگران داد، یا در <a href="{{ route('lists.index') }}" class="text-cinnabar hover:underline">فهرست‌های پژوهشگران</a> منتشر کرد.</p>

    @if($projectList->isNotEmpty())
        <ul class="grid gap-3 sm:grid-cols-2">
            @foreach($projectList as $p)
                <li>
                    <a href="{{ route('desk.projects.show', $p) }}" class="block h-full bg-surface p-4 rounded-sm border border-line shadow-sm hover:border-gold transition" data-project-card>
                        <h2 class="font-naskh text-lg font-bold text-ink leading-relaxed">{{ $p->title }}</h2>
                        @if($p->description)<p class="mt-1 text-sm text-muted line-clamp-2">{{ $p->description }}</p>@endif
                        <p class="mt-2 text-[11px] text-muted">{{ Num::num($p->items_count) }} مورد · {{ \App\Support\LocalDate::format($p->updated_at, 'long') }}@if($p->isPublic()) · <span class="text-emerald-700 font-bold">منتشرشده</span>@elseif($p->share_token) · <span class="text-gold font-bold">پیوند فقط‌خواندنی</span>@endif</p>
                    </a>
                </li>
            @endforeach
        </ul>
    @else
        <p class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
            هنوز پروژه‌ای نساخته‌اید. پروژه نشان‌ها و یادداشت‌های یک پژوهش را به ترتیب دلخواه شما کنار هم می‌گذارد و فهرست منابعشان را می‌دهد.
        </p>
    @endif
</div>
