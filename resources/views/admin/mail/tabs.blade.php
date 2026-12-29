<x-admin.tabs :options="[
    ['label' => 'قاب مشترک', 'url' => route('admin.mail.index'), 'active' => request()->routeIs('admin.mail.index')],
    ['label' => 'همۀ ایمیل‌ها', 'url' => route('admin.mail.emails.index'), 'active' => request()->routeIs('admin.mail.emails.*')],
]" />
