<?php

namespace App\Auth;

use App\Models\Role;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The admin panel's access matrix (backlog item 65). The permissions are defined here, because each one guards
 * routes and code; which role holds which is stored in role_permissions and edited by the admin at admin/roles.
 * The admin role always holds every permission and its column cannot be edited, so nobody can lock the panel.
 * Each key is also a Gate ability (see AppServiceProvider), used as `can:<key>` on routes and @can in views.
 */
final class Permissions
{
    public const SUPER_ROLE = 'admin';

    private const CACHE_KEY = 'role_permissions';

    public const GROUPS = [
        'review' => 'داوری',
        'data' => 'داده‌ها و مراجع',
        'content' => 'محتوای سایت',
        'system' => 'سامانه',
    ];

    /** key => [group, label, description, roles granted by default besides admin] */
    public const ALL = [
        'panel.access' => ['review', 'ورود به پنل و پیشخوان', 'پیش‌نیاز همۀ بخش‌های پنل.', ['editor']],
        'suggestions.review' => ['review', 'داوری پیشنهادها', 'فهرست و داوری پیشنهادهای اصلاح، یادداشت‌ها و گزارش‌ها: تأیید فیلد، رد، بازگشایی، تبدیل و اعتبار.', ['editor']],
        'suggestions.direct_edit' => ['review', 'ویرایش مستقیم فیلد', 'اصلاح بی‌درنگ غلط تایپی در صفحۀ رکورد، بی‌آنکه پیشنهادی ساخته شود.', ['editor']],
        'structure.link' => ['review', 'پیوند پدیدآور، کاتب، نام دیگر و روابط', 'تأیید پیشنهادهای پیوند شخص با اثر یا نسخه، نام دیگر و رابطه با رکورد دیگر.', ['editor']],
        'structure.move' => ['review', 'انتقال نسخه و تغییر جای نسخه', 'انتقال نسخه به اثر دیگر و تغییر کتابخانه یا شمارۀ نسخه.', ['editor']],
        'structure.merge_records' => ['review', 'ادغام اثر یا نسخۀ تکراری', 'ادغام دو اثر یا دو نسخه؛ از لاگ ممیزی بازگرداندنی است.', ['editor']],
        'structure.library' => ['review', 'ادغام و تغییر نام کتابخانه', 'همۀ نسخه‌ها و فهرست‌های یک کتابخانه به کتابخانۀ دیگر منتقل می‌شوند.', []],
        'structure.split' => ['review', 'تفکیک رکورد خلط‌شده', 'تفکیک اثر یا شخصی که دو رکورد را در هم آمیخته است.', []],
        'structure.remove' => ['review', 'حذف رکورد زائد', 'حذف اثر، نسخه یا شخص زائد.', []],
        // Backlog item 45: the same tools without a suggestion; each still needs its own permission above
        'structure.direct' => ['review', 'اقدام ساختاری مستقیم', 'اجرای ابزارهای ساختاری (ادغام، تفکیک، انتقال، حذف…) از پنل، بی‌آنکه پیشنهادی ثبت و تأیید شود؛ هر ابزار دسترسی خودش را هم می‌خواهد.', []],
        // Backlog item 149: a copy the catalogues do not list, from what a researcher saw
        'manuscripts.create' => ['review', 'ساختن رکورد نسخه و اثر', 'ساختن رکورد نسخه‌ای که در فهرست‌ها نیامده است، زیر اثری موجود، اثری تازه یا بی‌عنوان، و ساختن اثر تازه بی نسخه؛ از لاگ ممیزی بازگرداندنی است.', []],
        'catalog_refs.review' => ['review', 'نشانی‌های خودکار فهرست', 'تأیید و رد نشانی‌ها و داده‌های هوشواره، در پنل و در صفحه‌های سایت.', ['editor']],
        // Backlog item 118: readers' public notes on pieces of the sources' text (step 14.582)
        'notes.publish' => ['review', 'انتشار یادداشت و پیوند بی‌داوری', 'یادداشت عمومی روی متن منابع، و پیوند تکه‌ای از آن به رکوردی از سایت، بی‌آنکه داوری شود، بی‌درنگ منتشر می‌شود.', ['editor']],
        'notes.review' => ['review', 'داوری یادداشت‌ها و پیوندهای عمومی', 'انتشار یا رد یادداشت‌های عمومی دیگران روی متن منابع و پیوندهایشان از متن به رکوردها، و برداشتن منتشرشده از نمایش.', ['editor']],
        'source_entries.edit' => ['review', 'اصلاح متن مأخذ', 'ویرایش متن مدخل‌های مأخذ و فهرست چاپی؛ اصلاح بی‌درنگ تکه‌ای از متن صفحه‌ها و مدخل‌های منابع در خود صفحه، و داوری پیشنهادهای اصلاح متن دیگران.', ['editor']],
        'people.edit' => ['data', 'ویرایش اشخاص', 'فهرست، جست‌وجو و ویرایش مشخصات اشخاص، و ساختن شخص تازه.', ['editor']],
        'people.merge' => ['data', 'ادغام اشخاص', 'ادغام دو شخص، از پنل یا از راه پیشنهاد.', ['editor']],
        'subjects.edit' => ['data', 'موضوعات', 'فهرست، ساخت و ویرایش موضوعات، درخت موضوعات و بازشماری.', []],
        'subjects.merge' => ['data', 'ادغام موضوعات', 'ادغام دو موضوع.', []],
        'catalogers.edit' => ['data', 'فهرست‌نگاران', 'فهرست و ویرایش مشخصات فهرست‌نگاران.', ['editor']],
        'sources.edit' => ['data', 'منابع', 'فهرست منابع، ویرایش نام، نوع و رتبه، کتابخانه و فهرست‌نگاران جلدها، و بخش‌های جلد.', ['editor']],
        'sources.patterns' => ['data', 'ثبت منبع و الگوی ارجاع', 'ساختن منبع تازه، و تعیین اینکه هر منبع در منابع دیگر با چه نامی و چگونه ارجاع داده می‌شود؛ یک الگو هزاران مأخذ را جابه‌جا می‌کند.', []],
        'sources.merge' => ['data', 'ادغام منابع', 'ادغام دو منبع، با جلدها و مدخل‌هایشان، و برگرداندن ادغام.', []],
        'libraries.edit' => ['data', 'کتابخانه‌ها', 'فهرست و ویرایش مشخصات کتابخانه‌ها.', ['editor']],
        'home.manage' => ['content', 'صفحۀ خانه', 'تنظیمات و بخش‌های صفحۀ خانه.', []],
        // Backlog item 138: the names of the vocabulary in the site's other languages (step 14.632)
        'translations.edit' => ['content', 'ترجمۀ واژگان', 'نوشتن و اصلاح نام موضوع‌ها، زبان‌ها، خط‌ها و کتابخانه‌ها به زبان‌های دیگر سایت.', []],
        'pages.manage' => ['content', 'صفحه‌ها', 'متن صفحه‌های ثابت مانند «درباره ما».', []],
        'posts.manage' => ['content', 'نوشته‌ها', 'نوشتن، انتشار و حذف نوشته‌ها و دیدن نوشتۀ منتشرنشده.', []],
        'announcements.manage' => ['content', 'اعلان‌های سایت', 'نوشتن، روشن و خاموش کردن و حذف اعلان‌های عمومی سایت.', []],
        'audit.view' => ['system', 'دیدن لاگ ممیزی', 'فهرست رخدادهای ثبت‌شده، بدون بازگردانی.', ['editor']],
        'audit.rollback' => ['system', 'بازگردانی از لاگ ممیزی', 'برگرداندن تغییرهای ثبت‌شده در لاگ ممیزی.', []],
        'search.stats' => ['system', 'آمار جست‌وجو', 'جست‌وجوهای کاربران، جست‌وجوهای بی‌نتیجه و نتیجه‌هایی که باز شده‌اند؛ بی‌نام و بدون نشانی کاربر.', []],
        'visits.stats' => ['system', 'آمار بازدید', 'بازدید صفحه‌ها و رکوردها، بازدیدکنندۀ یکتای روزانه، دستگاه و ارجاع‌دهنده؛ بی‌نام، بدون IP و بدون کوکی. نیز شمار اعضای فعال، ثبت‌نام و ورود، صفحه‌های ۴۰۴، کندترین مسیرها و صفحه‌هایی که در موبایل اسکرول افقی دارند.', []],
        'system.manage' => ['system', 'عملیات سامانه', 'پاک‌کردن کش و نمایه‌سازی دوبارۀ نسخه‌ها.', []],
        'users.manage' => ['system', 'کاربران و نقش‌ها', 'ویرایش، حذف و تعیین نقش کاربران.', []],
        'users.message' => ['system', 'پیام به کاربران', 'فرستادن پیام مستقیم به یک کاربر، دیدن پیام‌های مستقیم و پاسخ‌ها، و ویرایش قالب‌های آمادۀ پیام.', []],
        'users.contact' => ['system', 'شمارۀ تماس کاربران', 'دیدن شمارۀ تماسی که کاربر در ثبت‌نام یا حساب خود داده است، در صفحۀ کاربر در پنل.', []],
        'roles.manage' => ['system', 'ماتریس دسترسی', 'تعیین اینکه هر نقش به کدام بخش پنل دسترسی دارد.', []],
    ];

    /** The relational suggestion's `apply` => the permission its approval or reopening needs (see SuggestionRegistry::RELATIONS) */
    public const FOR_APPLY = [
        'contributor_set' => 'structure.link',
        'contributor_add' => 'structure.link',
        'alias' => 'structure.link',
        'person_role' => 'structure.link',
        'person_period' => 'people.edit',
        'person_period_fix' => 'people.edit',
        'record_relation' => 'structure.link',
        'remove_relation' => 'structure.link',
        'remove_text_relation' => 'structure.link',
        'text_relation' => 'structure.link',
        'move' => 'structure.move',
        'relocate' => 'structure.move',
        'merge' => 'structure.merge_records',
        'merge_library' => 'structure.library',
        'rename_library' => 'structure.library',
        'split' => 'structure.split',
        'remove' => 'structure.remove',
        'merge_people' => 'people.merge',
        'volume_cataloger' => 'sources.edit',
        'source_link' => 'sources.edit',
    ];

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::ALL);
    }

    public static function label(string $key): string
    {
        return self::ALL[$key][1] ?? $key;
    }

    /** The permissions grouped for the matrix page: group label => [key => definition] */
    public static function grouped(): array
    {
        $grouped = [];
        foreach (self::ALL as $key => [$group, $label, $description]) {
            $grouped[self::GROUPS[$group]][$key] = ['label' => $label, 'description' => $description];
        }

        return $grouped;
    }

    public static function allows(?string $role, string $key): bool
    {
        if ($role === self::SUPER_ROLE) {
            return self::exists($key);
        }

        return in_array($key, self::matrix()[$role] ?? [], true);
    }

    /** role => granted keys, as stored; the admin role is not stored */
    public static function matrix(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('role_permissions')
            ->whereIn('permission', array_keys(self::ALL))
            ->get()->groupBy('role')
            ->map(fn ($rows) => $rows->pluck('permission')->sort()->values()->all())
            ->all());
    }

    /** role => keys granted when the matrix is first created or reset */
    public static function defaults(): array
    {
        $defaults = [];
        foreach (self::ALL as $key => [, , , $roles]) {
            foreach ($roles as $role) {
                $defaults[$role][] = $key;
            }
        }

        return $defaults;
    }

    /**
     * Replaces the stored grants of the editable roles. The admin role and unknown keys are ignored.
     * Returns [role => ['added' => keys, 'removed' => keys]] for the roles that changed.
     */
    public static function save(array $grants): array
    {
        $before = self::matrix();
        $changes = [];

        DB::transaction(function () use ($grants, $before, &$changes) {
            foreach (Role::editable()->pluck('key') as $role) {
                $keys = array_values(array_intersect(array_keys(self::ALL), $grants[$role] ?? []));
                $old = $before[$role] ?? [];
                $added = array_values(array_diff($keys, $old));
                $removed = array_values(array_diff($old, $keys));
                if (! $added && ! $removed) {
                    continue;
                }
                DB::table('role_permissions')->where('role', $role)->delete();
                DB::table('role_permissions')->insert(array_map(fn ($key) => ['role' => $role, 'permission' => $key], $keys));
                $changes[$role] = ['added' => $added, 'removed' => $removed];
            }
        });
        self::flush();

        return $changes;
    }

    /**
     * Replaces a user's exceptions (backlog item 84): $states is key => 'role' | 'grant' | 'deny'; a state equal to
     * what the role gives is stored as none. Returns ['granted' => keys, 'denied' => keys, 'cleared' => keys] changed.
     */
    public static function saveExceptions(\App\Models\User $user, array $states, ?int $by): array
    {
        $before = $user->permissionExceptions();
        $after = [];
        foreach (array_keys(self::ALL) as $key) {
            $state = $states[$key] ?? 'role';
            $wanted = $state === 'grant' ? true : ($state === 'deny' ? false : null);
            if ($wanted !== null && $wanted !== self::allows($user->role, $key)) {
                $after[$key] = $wanted;
            }
        }
        $changes = ['granted' => [], 'denied' => [], 'cleared' => []];
        foreach ($after as $key => $granted) {
            if (($before[$key] ?? null) !== $granted) {
                $changes[$granted ? 'granted' : 'denied'][] = $key;
            }
        }
        $changes['cleared'] = array_values(array_diff(array_keys($before), array_keys($after)));
        if ($changes['granted'] || $changes['denied'] || $changes['cleared']) {
            DB::transaction(function () use ($user, $after, $by) {
                DB::table('user_permissions')->where('user_id', $user->id)->delete();
                DB::table('user_permissions')->insert(array_map(fn ($key, $granted) => ['user_id' => $user->id, 'permission' => $key,
                    'granted' => $granted, 'granted_by' => $by, 'created_at' => now(), 'updated_at' => now()], array_keys($after), $after));
            });
        }
        $user->forgetPermissionExceptions();

        return $changes;
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
