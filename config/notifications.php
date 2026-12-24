<?php

/*
| The notification types the site sends and the channels each can use. Adding a type here
| extends the settings page without a database change; a user's choices are stored per
| type and channel in notification_preferences, and a missing row means the default below.
|
| roles: who may receive it ('*' = any signed-in user); or permission: the roles that hold this permission
|        of the access matrix (App\Auth\Permissions), as edited at admin/roles
| channels: channel => default for users who have not chosen
| locked: security notices; the defaults always hold and the settings page shows them fixed
| required: channels of an otherwise switchable type that cannot be switched off (a direct message always reaches the site)
| group: site-level channels sent once per event, not per user (the reviewers' Telegram group, 'telegram';
|        the admins' alerts chat, 'alerts')
|
| Technical alerts reach the admins at once only through the alerts chat; for each admin they are kept on the
| site and gathered into the daily email (digest), so one event does not arrive four times.
|
| Channels: webpush needs a subscribed browser (any switchable type may use it, off by default), telegram a linked chat (backlog item 25); digest is not
| sent per event but gathered into the daily email of `notifications:digest`.
*/

return [
    // @i18n
    'channels' => [
        'database' => 'داخل سایت',
        'mail' => 'ایمیل',
        'webpush' => 'مرورگر',
        'telegram' => 'تلگرام',
        'digest' => 'خلاصۀ روزانه',
    ],

    // @i18n label
    'types' => [
        'suggestion.submitted' => [
            'label' => 'پیشنهاد اصلاحی تازه برای داوری',
            'permission' => 'suggestions.review',
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false, 'digest' => false],
            'group' => ['telegram'],
        ],
        'collective.opinions' => [
            'label' => 'نظرهای تازۀ «تصحیح جمعی»',
            'permission' => 'suggestions.review',
            'channels' => ['digest' => true],
        ],
        'review.stale' => [
            'label' => 'یادآور هفتگی پیشنهادهایی که بیش از یک هفته بی‌داوری مانده‌اند',
            'permission' => 'suggestions.review',
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        // The weekly count of machine matches nobody has reviewed yet (backlog item 82)
        'review.unreviewed_data' => [
            'label' => 'خلاصۀ هفتگی داده‌های خودکار بازبینی‌نشده (تطبیق فهرست‌های چاپی، پیوند آثار به منابع)',
            'permission' => 'catalog_refs.review',
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        'review.conflict' => [
            'label' => 'ویرایش یا ادغام رکوردی که پیشنهاد در انتظار داوری دارد، به دست دیگری',
            'permission' => 'suggestions.review',
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        // A researcher's pending suggestion whose record was merged into another (backlog item 82)
        'suggestion.record_merged' => [
            'label' => 'ادغام رکوردی که پیشنهاد در انتظار من دربارۀ آن است',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        'suggestion.reviewed' => [
            'label' => 'نتیجۀ داوری پیشنهادهای من، و تغییر وضعیت قول‌هایم',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        // The new results of the desk's saved searches and the news of its followed records (step 14.569)
        'desk.follows' => [
            'label' => 'تازه‌های جست‌وجوهای ذخیره‌شده و رکوردهایی که دنبال می‌کنم',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        // Readers' public notes on the sources' text (step 14.582, backlog item 118)
        'notes.reviewed' => [
            'label' => 'نتیجۀ داوری یادداشت‌های عمومی و پیوندهای من از متن منابع',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        // a reader's correction of a source's text (step 14.598, backlog item 131)
        'corrections.reviewed' => [
            'label' => 'نتیجۀ داوری پیشنهادهای من برای اصلاح متن منابع',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        'corrections.pending' => [
            'label' => 'پیشنهاد تازۀ اصلاح متن منابع برای داوری',
            'permission' => 'source_entries.edit',
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        'notes.pending' => [
            'label' => 'یادداشت عمومی یا پیوند تازه از متن منابع برای داوری',
            'permission' => 'notes.review',
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        // Letters between the staff and a user (backlog item 91)
        'suggestion.question' => [
            'label' => 'پرسش و پیام داور دربارۀ پیشنهادهای من',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        // The submitter edited a suggestion, or reopened a rejected one by editing it (backlog item 33)
        'suggestion.edited' => [
            'label' => 'ویرایش پیشنهاد به دست پیشنهاددهنده',
            'permission' => 'suggestions.review',
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        'suggestion.replied' => [
            'label' => 'پاسخ پیشنهاددهنده به پرسش داور',
            'permission' => 'suggestions.review',
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        'admin.message' => [
            'label' => 'پیام مدیریت فهارس به من',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
            'required' => ['database'],
        ],
        'message.replied' => [
            'label' => 'پاسخ کاربران به پیام‌های مستقیم',
            'permission' => 'users.message',
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        // A signed-up user's email to the site's address, filed as a thread (step 14.697)
        'message.received' => [
            'label' => 'نامۀ کاربران به نشانی ایمیل سایت',
            'permission' => 'users.message',
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        'message.reported' => [
            'label' => 'گزارش یک پیام به دست کاربر',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => true],
        ],
        // A public notice of the site (admin/announcements), sent once when it first runs. Only the in-site list is on
        // by default: mail, browser and Telegram are each member's own choice.
        'site.announcement' => [
            'label' => 'تازه‌های فهارس (اعلان‌های عمومی سایت)',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false],
        ],
        'search.export_ready' => [
            'label' => 'آماده شدن خروجی بزرگ جست‌وجو',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false, 'telegram' => false],
        ],
        'account.role' => [
            'label' => 'تغییر نقش یا دسترسی حساب من، یا تأیید آن به‌عنوان پژوهشگر',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true, 'webpush' => false],
        ],
        'account.security' => [
            'label' => 'تغییر ایمیل یا گذرواژۀ حساب من',
            'roles' => ['*'],
            'channels' => ['database' => true, 'mail' => true],
            'locked' => true,
        ],
        'account.new_device' => [
            'label' => 'ورود به حساب من از دستگاه یا مرورگر تازه',
            'permission' => 'panel.access',
            'channels' => ['database' => true, 'mail' => true],
            'locked' => true,
        ],
        'user.registered' => [
            'label' => 'ثبت‌نام کاربر تازه',
            'permission' => 'users.manage',
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false, 'digest' => true],
        ],
        'user.role_changed' => [
            'label' => 'تغییر نقش یا دسترسی ویژۀ کاربران',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => true],
            'locked' => true,
        ],
        'permissions.changed' => [
            'label' => 'تغییر دسترسی نقش‌ها در پنل مدیریت',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'digest' => true],
        ],
        'system.queue_failed' => [
            'label' => 'شکست کارهای صف (مانند ایمیل‌های اعلان)',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false, 'digest' => true],
            'group' => ['alerts'],
        ],
        'system.search_failed' => [
            'label' => 'خطای نمایۀ جست‌وجو (Meilisearch)',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false, 'digest' => true],
            'group' => ['alerts'],
        ],
        'system.command_finished' => [
            'label' => 'پایان دستورهای طولانی روی سرور (نمایه‌سازی، فهرست‌ها)، و شکست آن‌ها',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false, 'digest' => true],
            'group' => ['alerts'],
        ],
        // A surge of crawlers or of load (step 14.815, App\Support\SurgeWatch)
        'system.surge' => [
            'label' => 'هجوم احتمالی ربات‌ها یا بار سنگین روی سایت',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false, 'digest' => true],
            'group' => ['alerts'],
        ],
        'system.mt_backlog' => [
            'label' => 'ترجمه‌های ماشینی عربی که از سقف شبانه جا ماندند',
            'roles' => ['admin'],
            'channels' => ['database' => true, 'mail' => false, 'webpush' => false, 'telegram' => false, 'digest' => false],
            'group' => ['alerts'],
        ],
    ],

    // Artisan commands whose end is announced on production (system.command_finished); * matches any tail.
    // A dry run is never announced, nor a successful run shorter than heavy_command_min_minutes; a failure always is.
    'heavy_commands' => ['scout:import', 'scout:sync-index-settings', 'catalogs:*', 'sources:*', 'fahares:seed'],
    'heavy_command_min_minutes' => 10,

    // The technical alerts (system.queue_failed, system.search_failed): the first goes at once, a failure that
    // goes on is told again after each of these waits in turn (the last repeats); a quiet day starts afresh
    'alert_backoff_hours' => [1, 4, 24],

    // A browser just subscribed switches on its column for these types only; the others stay as the user set them
    'push_on_subscribe' => ['suggestion.submitted', 'suggestion.reviewed'],

    // Pending suggestions older than this many days are listed in the weekly reminder
    'stale_after_days' => 7,

    // A reviewer's question on a suggestion (backlog item 91): one reminder after this many days, and after
    // the deadline the suggestion goes back to the queue marked «بی‌پاسخ»
    'question_reminder_days' => 7,
    'question_deadline_days' => 14,

    // Duplicate letters (backlog item 115): a letter's notice leaves this many seconds after it is written (and is
    // dropped if the letter was deleted meanwhile); an email reply with the same text as one the same user filed in
    // the thread within the window is not filed again.
    'letter_delay_seconds' => (int) env('MESSAGES_LETTER_DELAY', 30),
    'duplicate_reply_minutes' => 10,

    // Replies by email (backlog item 91): each email of a thread is sent with the reply-to
    // reply+<token>@<reply_domain>; Resend receives that domain and posts email.received to /messages/inbound.
    // Without the domain the emails carry no reply-to and users answer on the site.
    'inbound' => [
        'reply_domain' => env('MESSAGES_REPLY_DOMAIN'),
        // The signing secret (whsec_…) of the Resend webhook
        'webhook_secret' => env('RESEND_INBOUND_WEBHOOK_SECRET'),
        // Pictures attached to a reply are kept (step 14.36): at most this many, each at most this size
        'max_attachments' => 12,
        'max_attachment_bytes' => 10 * 1024 * 1024,
    ],

    // Letters to the site's address (step 14.697). The mail server gives a mailbox of its own a copy of every letter
    // to `address` (a virtual alias), and `messages:fetch-inbox` reads that mailbox over IMAP each minute: a letter
    // whose sender is a signed-up user with that verified address, and passes DMARC (or aligned DKIM) as the mail
    // server's rspamd judged it, opens a thread of kind "email" on the admins' message pages. Every letter read is
    // removed from that mailbox; the address's own mailbox keeps the original. Without a host nothing is read.
    'inbox' => [
        'address' => env('CONTACT_EMAIL', 'info@fahares.net'),
        'host' => env('INBOX_IMAP_HOST'),
        'port' => (int) env('INBOX_IMAP_PORT', 993),
        'encryption' => env('INBOX_IMAP_ENCRYPTION', 'ssl'),
        'username' => env('INBOX_IMAP_USERNAME'),
        'password' => env('INBOX_IMAP_PASSWORD'),
        'folder' => env('INBOX_IMAP_FOLDER', 'INBOX'),
        // letters read in one run
        'batch' => 50,
    ],

    // Both bots' values are set in the server environment, never in code
    'telegram' => [
        'bot_token' => env('TELEGRAM_NOTIFY_BOT_TOKEN'),
        // The bot's @username, for the t.me/<bot>?start=<token> link a user follows to link a personal chat
        'bot_username' => env('TELEGRAM_NOTIFY_BOT_USERNAME'),
        // Telegram sends it back in a header on every webhook call; set with notifications:telegram-webhook
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'reviewers_chat_id' => env('TELEGRAM_REVIEWERS_CHAT_ID'),
        // The admins' alerts chat (e.g. the «Fahares Backup» channel)
        'alerts_chat_id' => env('TELEGRAM_ALERTS_CHAT_ID'),
    ],
];
