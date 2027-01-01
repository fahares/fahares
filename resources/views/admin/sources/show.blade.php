@extends('layouts.admin')

@section('title', $source->title)
@section('page_title', $source->title)
@section('breadcrumb')
    <a href="{{ route('admin.sources.index') }}" class="hover:text-cinnabar">منابع</a>
    <span>/</span>
    <span>#{{ \App\Support\Fa::digits($source->id) }}</span>
@endsection
@section('page_actions')
    @can('sources.merge')
        <x-ui.btn :href="route('admin.sources.merge', ['keep' => $source->id])" size="sm" title="منبع دیگری که همین کتاب است در این منبع ادغام شود">ادغام منبع دیگر در این</x-ui.btn>
    @endcan
    <x-ui.btn :href="route('sources.show', $source->code)" target="_blank" size="sm">صفحه در سایت ↗</x-ui.btn>
@endsection

@php
    $fa = fn ($n) => \App\Support\Fa::num($n);
    $merged = (array) ($source->metadata['merged_codes'] ?? []);
@endphp

@section('content')
<div class="space-y-6 text-[13px]">
<div class="grid gap-5 lg:grid-cols-2 items-start">
    <x-ui.card>
        <dl class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-xs">
            <dt class="text-muted">کد</dt><dd dir="ltr" class="text-right">{{ $source->code }}</dd>
            @if($merged)
                <dt class="text-muted">کدهای ادغام‌شده</dt><dd dir="ltr" class="text-right">{{ implode('، ', $merged) }}</dd>
            @endif
            <dt class="text-muted">جلدها</dt><dd class="tabular-nums">{{ $fa($volumes->count()) }}</dd>
            <dt class="text-muted">مدخل‌ها</dt><dd class="tabular-nums">{{ $fa($entries->sum() + $unplaced) }}@if($unplaced) <span class="text-muted">({{ $fa($unplaced) }} بی‌جلد)</span>@endif</dd>
            <dt class="text-muted">متن صفحه‌ها</dt>
            <dd>
                @if($pages->sum())
                    <span class="text-emerald-700 dark:text-emerald-300">خواندنی، {{ $fa($pages->sum()) }} صفحه</span>
                @else
                    <span class="text-muted">ندارد</span>
                @endif
                @if($source->extractor)<span class="text-muted"> · استخراج‌گر <span dir="ltr">{{ $source->extractor }}</span></span>@endif
            </dd>
            @if($source->editionOf)
                <dt class="text-muted">چاپ دیگرِ</dt><dd><a href="{{ route('admin.sources.show', $source->editionOf) }}" class="hover:text-cinnabar">{{ $source->editionOf->title }}</a></dd>
            @endif
            @foreach($source->editions as $edition)
                <dt class="text-muted">چاپ دیگر</dt><dd><a href="{{ route('admin.sources.show', $edition) }}" class="hover:text-cinnabar">{{ $edition->title }}</a>@if($edition->edition_label) <span class="text-muted">({{ $edition->edition_label }})</span>@endif</dd>
            @endforeach
        </dl>
    </x-ui.card>

    <x-ui.card>
        <form action="{{ route('admin.sources.update', $source) }}" method="POST" enctype="multipart/form-data" class="space-y-4">
            @csrf
            @method('PUT')
            <x-admin.field label="عنوان" for="title" error="title">
                <textarea name="title" id="title" rows="2" required class="admin-field w-full font-bold leading-7">{{ old('title', $source->title) }}</textarea>
            </x-admin.field>
            <x-admin.field label="نام کوتاه" for="short_name" error="short_name" hint="نامی که در فهرست‌ها و ارجاع‌ها کوتاه‌تر می‌آید.">
                <input type="text" name="short_name" id="short_name" value="{{ old('short_name', $source->short_name) }}" class="admin-field w-full">
            </x-admin.field>
            {{-- its cover (step 14.925): the one uploaded here stands above the one kept with the site's files --}}
            <div class="flex items-start gap-4" data-source-cover-field>
                <x-source.cover :source="$source" class="w-20 shrink-0" />
                <div class="min-w-0 flex-1 space-y-2">
                    <x-admin.field label="تصویر جلد" for="cover" error="cover" hint="PNG، WebP یا JPEG، دست‌کم ۲۰۰ در ۲۵۰ پیکسل و حداکثر ۸ مگابایت. در قفسۀ منابع و صفحۀ منبع می‌آید؛ بهتر است خود جلد باشد، بی حاشیۀ اسکن.">
                        <input type="file" name="cover" id="cover" accept="image/png,image/webp,image/jpeg" class="admin-field w-full">
                    </x-admin.field>
                    @if($source->cover_path)
                        <label class="inline-flex items-center gap-1.5 text-xs"><input type="checkbox" name="remove_cover" value="1"> تصویر بارگذاری‌شده برداشته شود</label>
                    @elseif(! $source->coverUrl())
                        <p class="text-xs text-muted">این منبع هنوز تصویر جلد ندارد.</p>
                    @endif
                </div>
            </div>
            <p class="text-xs font-bold text-ink pt-2">شناسنامۀ چاپی <span class="font-normal text-muted">(در ارجاع صفحه‌های منبع می‌آید؛ آنچه جلدی جدا دارد، از جلد خوانده می‌شود)</span></p>
            <div class="grid sm:grid-cols-2 gap-4">
                <x-admin.field label="پدیدآورنده" for="compiler" error="compiler" hint="مؤلف یا فهرست‌نگار، چنان‌که برگۀ عنوان می‌نویسد. خالی بماند، ارجاع فهرست‌نگاران هر جلد را می‌آورد.">
                    <input type="text" name="compiler" id="compiler" value="{{ old('compiler', $source->compiler) }}" class="admin-field w-full">
                </x-admin.field>
                <x-admin.field label="چاپ" for="edition_label" error="edition_label" hint="مانند «دوم» یا «۱۳۸۸، به کوشش رضا استادی».">
                    <input type="text" name="edition_label" id="edition_label" value="{{ old('edition_label', $source->edition_label) }}" class="admin-field w-full">
                </x-admin.field>
                <x-admin.field label="محل نشر" for="publication_place" error="publication_place">
                    <input type="text" name="publication_place" id="publication_place" value="{{ old('publication_place', $source->publication_place) }}" class="admin-field w-full">
                </x-admin.field>
                <x-admin.field label="ناشر" for="publisher" error="publisher">
                    <input type="text" name="publisher" id="publisher" value="{{ old('publisher', $source->publisher) }}" class="admin-field w-full">
                </x-admin.field>
                <x-admin.field label="سال نشر" for="publication_year" error="publication_year">
                    <input type="text" name="publication_year" id="publication_year" value="{{ old('publication_year', $source->publication_year) }}" class="admin-field w-full">
                </x-admin.field>
            </div>
            <div class="grid grid-cols-2 gap-4">
                <x-admin.field label="نوع" for="kind" error="kind">
                    <select name="kind" id="kind" class="admin-field w-full">
                        @foreach(\App\Models\Source::KIND_LABELS as $key => $label)
                            <option value="{{ $key }}" @selected(old('kind', $source->kind) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </x-admin.field>
                <x-admin.field label="زبان منبع" for="language" error="language" hint="متن‌ها و توضیح‌های برگرفته از منبع در صفحۀ زبان دیگر با همین زبان نشان‌دار می‌شوند.">
                    <select name="language" id="language" class="admin-field w-full">
                        @foreach(\App\Support\DataLang::LANGUAGES as $key => $label)
                            <option value="{{ $key }}" @selected(old('language', $source->language ?? 'fa') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </x-admin.field>
                <x-admin.field label="رتبه" for="rank" error="rank">
                    <input type="number" name="rank" id="rank" min="0" max="999" value="{{ old('rank', $source->rank) }}" required class="admin-field w-full" dir="ltr">
                </x-admin.field>
            </div>
            <p class="text-xs text-muted leading-6 -mt-2">
                رتبۀ کمتر یعنی منبع معتبرتر، و در فهرست مأخذ یک رکورد زودتر می‌آید. پیش‌فرض هر نوع:
                @foreach(\App\Models\Source::KIND_RANKS as $key => $rank){{ \App\Models\Source::KIND_LABELS[$key] }} {{ $fa($rank) }}@if(! $loop->last)، @endif @endforeach
            </p>
            <x-admin.field label="کتابخانه" for="library_id" error="library_id" hint="فهرستی که از یک کتابخانه است. فهرست چندکتابخانه‌ای کتابخانه ندارد؛ بخش‌هایش کتابخانه دارند.">
                <select name="library_id" id="library_id" class="admin-field w-full">
                    <option value="">بی‌کتابخانه</option>
                    @foreach($libraries as $lib)
                        <option value="{{ $lib->id }}" @selected((int) old('library_id', $source->library_id) === $lib->id)>{{ $lib->name }} ({{ $lib->city }})</option>
                    @endforeach
                </select>
            </x-admin.field>
            {{-- its website and other links, shown on its page (step 14.644) --}}
            <x-admin.links :record="$source" hint="وبگاه منبع، مانند فهرست برخط Fihrist یا vHMML؛ در صفحۀ منبع پیوند آن می‌آید. برچسب خالی یعنی نام همان نوع." />
            {{-- the catalogers who wrote it, its card on their page (step 14.478, item 41); a library's catalogue has them on its volumes --}}
            @if($source->kind !== \App\Models\Source::KIND_LIBRARY_CATALOGUE || $source->catalogers()->exists())
                @php
                    $mine = old('catalogers', $source->catalogers()->pluck('catalogers.id')->all());
                    $mine = array_merge(array_values(array_filter((array) $mine)), [null]);
                @endphp
                <input type="hidden" name="catalogers_sent" value="1">
                <x-admin.field label="فهرست‌نگاران پدیدآورنده" error="catalogers" hint="کتاب در صفحۀ این فهرست‌نگاران، در بخش «کتاب‌شناسی‌ها و مآخذ» می‌آید، و پدیدآورنده در صفحۀ منبع به صفحۀ آنان پیوند می‌خورد.">
                    <div class="grid sm:grid-cols-2 gap-2" data-source-catalogers>
                        @foreach($mine as $i => $id)
                            <select name="catalogers[]" aria-label="فهرست‌نگار {{ $fa($i + 1) }}" class="admin-field w-full">
                                <option value="">—</option>
                                @foreach($allCatalogers as $c)
                                    <option value="{{ $c->id }}" @selected((int) $id === $c->id)>{{ $c->name }}</option>
                                @endforeach
                            </select>
                        @endforeach
                    </div>
                </x-admin.field>
            @endif
            {{-- Who sees it on the record pages (step 14.426, App\Support\SourceVisibility) --}}
            @php
                $audience = (array) ($source->audience ?? []);
                $audienceRoles = old('audience_roles', $audience['roles'] ?? []);
                $audienceUsers = \App\Models\User::whereIn('id', $audience['users'] ?? [])->orderBy('id')->get(['id', 'name', 'email']);
            @endphp
            <p class="text-xs font-bold text-ink pt-2" id="visibility-heading">نمایش در صفحه‌های اثر و نسخه</p>
            <div class="space-y-4" data-source-visibility>
                <x-admin.field label="برای همۀ خوانندگان" for="visibility" error="visibility" hint="آنچه خواننده نباید ببیند، در خود صفحه نمی‌آید؛ در متن صفحه و برای موتورهای جست‌وجو هم نیست.">
                    <select name="visibility" id="visibility" class="admin-field w-full">
                        @foreach(\App\Support\SourceVisibility::MODES as $key => $label)
                            <option value="{{ $key }}" @selected(old('visibility', \App\Support\SourceVisibility::mode($source)) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </x-admin.field>
                <div>
                    <p class="text-sm text-ink mb-1">همیشه نمایش داده شود برای</p>
                    <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                        @foreach(\App\Models\Role::options() as $key => $label)
                            @continue($key === \App\Auth\Permissions::SUPER_ROLE)
                            <label class="inline-flex items-center gap-1.5"><input type="checkbox" name="audience_roles[]" value="{{ $key }}" @checked(in_array($key, $audienceRoles, true))> {{ $label }}</label>
                        @endforeach
                        <input type="hidden" name="audience_scholars" value="0">
                        <label class="inline-flex items-center gap-1.5"><input type="checkbox" name="audience_scholars" value="1" @checked(old('audience_scholars', $audience['scholars'] ?? false))> پژوهشگر تأییدشده</label>
                    </div>
                    <p class="text-xs text-muted mt-1">مدیر کل همیشه همه را می‌بیند.</p>
                </div>
                <x-admin.field label="کاربران" for="audience_users" error="audience_users" hint="شناسه یا ایمیل هر کاربر، با ویرگول یا در سطرهای جدا.">
                    <textarea name="audience_users" id="audience_users" rows="2" class="admin-field w-full" dir="ltr">{{ old('audience_users', $audienceUsers->pluck('id')->implode(', ')) }}</textarea>
                    @if($audienceUsers->isNotEmpty())
                        <p class="text-xs text-muted mt-1">{{ $audienceUsers->map(fn ($u) => \App\Support\Fa::digits($u->id) . ': ' . $u->name)->implode('، ') }}</p>
                    @endif
                </x-admin.field>
            </div>
            <x-admin.form-actions :cancel="route('admin.sources.index')" />
        </form>
    </x-ui.card>
</div>

    <div class="space-y-6 min-w-0">
        <x-ui.section title="جلدها" :count="$volumes->count()">
            <x-admin.table :is-empty="$volumes->isEmpty()" empty="این منبع جلدی ندارد.">
                <x-slot:head>
                    <x-admin.th>جلد</x-admin.th>
                    <x-admin.th>کتابخانه و فهرست‌نگاران</x-admin.th>
                    <x-admin.th>بخش</x-admin.th>
                    <x-admin.th>نسخه</x-admin.th>
                    <x-admin.th>مدخل</x-admin.th>
                    <x-admin.th>صفحۀ متنی</x-admin.th>
                    <x-admin.th><span class="sr-only">کنش‌ها</span></x-admin.th>
                </x-slot:head>
                @foreach($volumes as $volume)
                    @php $cv = $catalogVolumes[$volume->id] ?? null; @endphp
                    <x-admin.row>
                        <x-admin.cell main class="md:min-w-56 md:max-w-sm">
                            <a href="{{ route('admin.sources.volume', [$source, $volume->id]) }}" class="font-bold text-ink hover:text-cinnabar">
                                {{ $volume->volume_number ? 'جلد ' . $fa($volume->volume_number) : 'بی‌شماره' }}
                            </a>
                            <span class="text-xs text-muted tabular-nums">#{{ \App\Support\Fa::digits($volume->id) }}</span>
                            {{-- the volume's own words, without the source's title it repeats --}}
                            <span class="block text-xs text-muted">{{ \App\Support\Fa::digits(trim(\Illuminate\Support\Str::startsWith($volume->title, $source->title) ? preg_replace('/^[\s\-–:،]+/u', '', \Illuminate\Support\Str::after($volume->title, $source->title)) : $volume->title) ?: $volume->title) }}</span>
                        </x-admin.cell>
                        <x-admin.cell label="کتابخانه" class="text-xs">
                            {{ $cv?->library ? $cv->library->name . '، ' . $cv->library->city : '—' }}
                            @if($cv?->catalogers->isNotEmpty())
                                <span class="block text-muted">{{ $cv->catalogers->map(fn ($c) => $c->name . ($c->pivot->role !== 'cataloger' ? ' (' . (\App\Http\Controllers\Admin\SourceController::ROLES[$c->pivot->role] ?? $c->pivot->role) . ')' : ''))->implode('، ') }}</span>
                            @endif
                        </x-admin.cell>
                        <x-admin.cell label="بخش" class="tabular-nums">{{ $cv?->parts_count ? $fa($cv->parts_count) : '—' }}</x-admin.cell>
                        <x-admin.cell label="نسخه" class="tabular-nums">{{ $fa($cv?->manuscripts_count ?? 0) }}</x-admin.cell>
                        <x-admin.cell label="مدخل" class="tabular-nums">{{ $fa($entries[$volume->id] ?? 0) }}</x-admin.cell>
                        <x-admin.cell label="صفحۀ متنی" class="tabular-nums">{{ isset($pages[$volume->id]) ? $fa($pages[$volume->id]) : '—' }}</x-admin.cell>
                        <x-admin.cell actions>
                            <x-ui.btn :href="route('admin.sources.volume', [$source, $volume->id])" size="sm">جلد و بخش‌ها</x-ui.btn>
                        </x-admin.cell>
                    </x-admin.row>
                @endforeach
            </x-admin.table>
        </x-ui.section>

        @if(session('citation_effect'))
            @include('admin.sources.partials.citation-effect', ['effect' => session('citation_effect'), 'done' => true])
        @endif
        @include('admin.sources.partials.citation-forms')

        @include('admin.sources.partials.history', ['history' => $history])
    </div>
</div>
@endsection
