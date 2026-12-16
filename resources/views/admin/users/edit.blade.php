@extends('layouts.admin')

@section('title', 'ویرایش ' . $user->name)
@section('page_title', $user->name)
@section('breadcrumb')
    <a href="{{ route('admin.users.index') }}" class="hover:text-cinnabar">کاربران</a>
    <span>/</span>
    <span>ویرایش #{{ \App\Support\Fa::digits($user->id) }}</span>
@endsection

@section('content')
<x-ui.card class="max-w-2xl space-y-5 text-[13px]">
    <div class="flex items-center gap-3">
        <x-ui.avatar :user="$user" size="lg" />
        <div class="min-w-0">
            <p class="text-muted break-all" dir="ltr">{{ $user->email }}</p>
            <p class="text-xs text-muted">عضو از @jdate($user->created_at)</p>
            {{-- Given by the user for scholarly cooperation; never public (backlog item 74) --}}
            @can('users.contact')
                <p class="text-xs text-muted">شمارۀ تماس:
                    @if($user->phone)<a href="tel:{{ $user->phone }}" class="text-ink hover:text-cinnabar" dir="ltr">{{ $user->phone }}</a>@else نداده است@endif
                </p>
            @endcan
        </div>
        {{-- A direct message (backlog item 91) --}}
        <span class="ms-auto inline-flex gap-2">
            {{-- What the user did, in the audit log (step 14.611) --}}
            @can('audit.view')
                <x-ui.btn :href="route('admin.audit-logs.index', ['user' => $user->id])" size="sm" variant="ghost">فعالیت‌های این کاربر</x-ui.btn>
            @endcan
            @can('users.message')
                <x-ui.btn :href="route('admin.messages.create', ['user' => $user->id])" size="sm">فرستادن پیام</x-ui.btn>
            @endcan
        </span>
    </div>

    <form action="{{ route('admin.users.update', $user) }}" method="POST" class="space-y-5">
        @csrf
        @method('PUT')

        <x-admin.field label="نام و نام خانوادگی" for="name" error="name">
            <input type="text" name="name" id="name" value="{{ old('name', $user->name) }}" required class="admin-field w-full font-bold">
        </x-admin.field>

        <x-admin.field label="رایانامه" for="email" error="email">
            <input type="email" name="email" id="email" value="{{ old('email', $user->email) }}" required dir="ltr" class="admin-field w-full">
            <p class="text-xs text-muted">کاربر خودش ایمیلش را عوض نمی‌کند. برای عضوی که ایمیل ندارد، نشانی ناتحویل‌پذیر مانند <span dir="ltr">name@members.invalid</span> بگذارید.</p>
        </x-admin.field>

        <input type="hidden" name="email_verified" value="0">
        <label class="flex items-start gap-2 cursor-pointer">
            <input type="checkbox" name="email_verified" value="1" @checked(old('email_verified', $user->hasVerifiedEmail())) class="mt-1 size-4 accent-cinnabar">
            <span><b>حساب تأییدشده</b> <span class="text-xs text-muted">(@if($user->email_verified_at)تأیید در @jdate($user->email_verified_at)@else ایمیل هنوز تأیید نشده است@endif. با تأیید به دست مدیر، نام کاربر روی پیشنهادها و یادداشت‌های نگه‌داشته‌اش منتشر می‌شود.)</span></span>
        </label>

        <x-admin.field label="نقش" for="role" error="role">
            <select name="role" id="role" required class="admin-field w-full">
                @foreach(\App\Models\Role::options() as $key => $label)
                    <option value="{{ $key }}" @selected(old('role', $user->role) === $key)>{{ $label }}</option>
                @endforeach
            </select>
            @can('roles.manage')
                <p class="text-xs text-muted">دسترسی هر نقش در <a href="{{ route('admin.roles.index') }}" class="text-cinnabar hover:underline">ماتریس دسترسی</a> تعیین می‌شود.</p>
            @endcan
        </x-admin.field>

        <x-admin.field label="وابستگی علمی" for="affiliation">
            <input type="text" name="affiliation" id="affiliation" value="{{ old('affiliation', $user->affiliation) }}"
                   placeholder="مثال: دانشگاه تهران، فرهنگستان زبان و ادب فارسی" class="admin-field w-full">
        </x-admin.field>

        {{-- Never public (backlog item 74) --}}
        @can('users.contact')
            <x-admin.field label="شمارۀ تماس" for="phone" error="phone">
                <input type="tel" name="phone" id="phone" value="{{ old('phone', $user->phone) }}" maxlength="40" dir="ltr" class="admin-field w-full">
            </x-admin.field>
        @endcan

        <label class="flex items-start gap-2 cursor-pointer">
            <input type="checkbox" name="is_verified_scholar" value="1" @checked($user->is_verified_scholar) class="mt-1 size-4 accent-cinnabar">
            <span><b>پژوهشگر تأییدشده</b> <span class="text-xs text-muted">(نشان تأیید علمی و اعتماد سامانه)</span></span>
        </label>

        <x-admin.form-actions :cancel="route('admin.users.index')" />
    </form>
</x-ui.card>

{{-- The user's picture, as on their own account page (backlog item 66, step 14.673) --}}
<x-ui.card class="max-w-2xl mt-5 space-y-3 text-[13px]" data-user-avatar>
    <h2 class="rubric text-base">تصویر کاربر</h2>
    <div class="flex items-center gap-3">
        <x-ui.avatar :user="$user" size="xl" />
        <p class="text-xs text-muted">
            @switch($user->avatar_source)
                @case('upload') تصویر بارگذاری‌شده. @break
                @case('google') رونوشت تصویر حساب گوگل؛ با هر ورود با گوگل تازه می‌شود، مگر تصویری بارگذاری شود. @break
                @default بی‌تصویر؛ نشان سادۀ «بی‌تصویر» به‌جای آن می‌آید.
            @endswitch
            تصویر به‌شکل مربع از میانه برش داده و کوچک می‌شود.
        </p>
    </div>
    <form action="{{ route('admin.users.avatar', $user) }}" method="POST" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2">
        @csrf
        <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" required class="flex-1 min-w-0 text-xs">
        <x-ui.btn type="submit" variant="primary" size="sm">بارگذاری تصویر</x-ui.btn>
    </form>
    @error('avatar')<p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
    <p class="text-[11px] text-muted">JPG، PNG، WebP یا GIF، تا ۵ مگابایت.</p>
    @if($user->avatar_path)
        <form action="{{ route('admin.users.avatar.destroy', $user) }}" method="POST" onsubmit="return confirm('تصویر این کاربر برداشته شود؟')">
            @csrf
            @method('DELETE')
            <x-ui.btn type="submit" variant="ghost" size="sm">برداشتن تصویر</x-ui.btn>
        </form>
    @endif
</x-ui.card>

{{-- The user's own exceptions to their role (backlog item 84) --}}
@can('roles.manage')
    <x-ui.card class="max-w-2xl mt-5 space-y-3 text-[13px]" data-user-permissions>
        <h2 class="rubric text-base">دسترسی ویژه، جدا از نقش</h2>
        @if($user->role === \App\Auth\Permissions::SUPER_ROLE)
            <p class="text-xs text-muted">مدیر کل همۀ دسترسی‌ها را دارد و دسترسی ویژه نمی‌گیرد.</p>
        @elseif($user->id === auth()->id())
            <p class="text-xs text-muted">دسترسی‌های حساب خودتان را نمی‌توانید تغییر دهید.</p>
        @else
            @php
                $own = $user->permissionExceptions();
                $mayChange = fn (string $key) => auth()->user()->isAdmin() || auth()->user()->hasPermission($key);
            @endphp
            <p class="text-xs text-muted">هر بخش را می‌توان جدا از نقش «{{ \App\Models\Role::options()[$user->role] ?? $user->role }}» به این کاربر داد یا از او گرفت. برای رسیدن به پنل، «{{ \App\Auth\Permissions::label('panel.access') }}» هم باید داده شود. هر تغییر در لاگ ممیزی ثبت می‌شود و به کاربر و مدیران خبر داده می‌شود.@unless(auth()->user()->isAdmin()) بخشی را که خودتان ندارید، نمی‌توانید تغییر دهید.@endunless</p>
            <form action="{{ route('admin.users.permissions', $user) }}" method="POST" class="space-y-4">
                @csrf
                @method('PUT')
                @foreach(\App\Auth\Permissions::grouped() as $group => $items)
                    <fieldset class="space-y-1">
                        <legend class="text-xs font-bold text-muted mb-1">{{ $group }}</legend>
                        @foreach($items as $key => $p)
                            @php
                                $byRole = \App\Auth\Permissions::allows($user->role, $key);
                                $state = array_key_exists($key, $own) ? ($own[$key] ? 'grant' : 'deny') : 'role';
                            @endphp
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 py-1 border-b border-line last:border-0 {{ $state !== 'role' ? 'bg-cinnabar/5' : '' }}">
                                <span class="min-w-0 flex-1"><b>{{ $p['label'] }}</b> <span class="text-xs text-muted">{{ $p['description'] }}</span></span>
                                <select name="permissions[{{ $key }}]" class="admin-field text-xs" @disabled(! $mayChange($key)) data-permission="{{ $key }}">
                                    <option value="role" @selected($state === 'role')>طبق نقش ({{ $byRole ? 'دارد' : 'ندارد' }})</option>
                                    <option value="grant" @selected($state === 'grant') @disabled($byRole && $state !== 'grant')>داده شده</option>
                                    <option value="deny" @selected($state === 'deny') @disabled(! $byRole && $state !== 'deny')>گرفته شده</option>
                                </select>
                            </div>
                        @endforeach
                    </fieldset>
                @endforeach
                <x-ui.btn type="submit" variant="primary" size="sm">ذخیرۀ دسترسی‌ها</x-ui.btn>
            </form>
        @endif
    </x-ui.card>
@endcan

{{-- The user's recent searches, when they keep their history (backlog item 83) --}}
@can('search.stats')
    @php $searches = $user->search_history ? \App\Models\SearchLog::where('user_id', $user->id)->latest('id')->limit(30)->get() : collect(); @endphp
    <x-ui.card class="max-w-2xl mt-5 space-y-3 text-[13px]">
        <h2 class="rubric text-base">جست‌وجوهای اخیر</h2>
        @if(! $user->search_history)
            <p class="text-xs text-muted">این کاربر نگه‌داری سابقۀ جست‌وجو را خاموش کرده است.</p>
        @elseif($searches->isEmpty())
            <p class="text-xs text-muted">جست‌وجویی ثبت نشده است.</p>
        @else
            <ul class="divide-y divide-line">
                @foreach($searches as $s)
                    <li class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-1.5">
                        <a href="{{ route('search', ['q' => $s->query, 'type' => $s->type]) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $s->query !== '' ? $s->query : 'فقط فیلتر' }}</a>
                        <span class="text-xs text-muted">{{ ['works' => 'آثار', 'manuscripts' => 'نسخه‌ها', 'authors' => 'پدیدآوران', 'scribes' => 'کاتبان', 'sources' => 'منابع', 'people' => 'اشخاص (زبانۀ پیشین)'][$s->type] ?? $s->type }} · {{ $s->kind === \App\Models\SearchLog::KIND_EXPORT ? 'خروجی ' . strtoupper((string) $s->format) . ' · ' : '' }}{{ \App\Support\Fa::num($s->results_count) }} نتیجه{{ $s->clicked_position ? ' · رتبۀ ' . \App\Support\Fa::digits($s->clicked_position) . ' باز شد' : '' }}</span>
                        <span class="ms-auto text-xs text-muted whitespace-nowrap">@jdate($s->created_at, 'datetime')</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
@endcan
@endsection
