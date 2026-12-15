<?php

namespace App\Http\Controllers\Admin;

use App\Auth\Permissions;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Phone;
use App\Support\UserAvatar;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $role = $request->query('role');
        $search = trim((string) $request->query('q'));
        $query = User::query();

        if ($role) {
            $query->where('role', $role);
        }
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
        }

        $users = $query->latest('id')->paginate(25)->withQueryString();
        $roles = Role::options();
        $roleCounts = User::selectRaw('role, count(*) AS c')->groupBy('role')->pluck('c', 'role');
        $exceptions = \Illuminate\Support\Facades\DB::table('user_permissions')->whereIn('user_id', $users->pluck('id'))
            ->selectRaw('user_id, count(*) AS c')->groupBy('user_id')->pluck('c', 'user_id');

        return view('admin.users.index', compact('users', 'role', 'search', 'roles', 'roleCounts', 'exceptions'));
    }

    public function edit(User $user)
    {
        return view('admin.users.edit', compact('user'));
    }

    public function update(Request $request, User $user)
    {
        // What the user changes on their own account page, the admin changes here too (step 14.673); the phone
        // only with the permission that shows it (backlog item 74), and the email, which the user cannot change
        // themselves, with whether it is verified (backlog item 195)
        $mayContact = $request->user()->can('users.contact');
        $validated = $request->validate(array_filter([
            'name' => 'required|string|max:255',
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', 'string', Rule::exists('roles', 'key')],
            'affiliation' => 'nullable|string|max:255',
            'phone' => $mayContact ? ['nullable', 'string', 'max:40', Phone::rule()] : null,
            'is_verified_scholar' => 'boolean',
            'email_verified' => 'boolean',
        ]));

        // Only an admin makes or unmakes an admin, even if the matrix lets another role manage users
        abort_if(($user->role === Permissions::SUPER_ROLE || $validated['role'] === Permissions::SUPER_ROLE) && ! auth()->user()->isAdmin(), 403, 'تعیین یا برداشتن نقش مدیر کل فقط با مدیر کل است.');

        // Nobody demotes themselves, and the last admin stays, so the panel always has someone who manages it
        if ($user->role === Permissions::SUPER_ROLE && $validated['role'] !== Permissions::SUPER_ROLE) {
            if ($user->id === auth()->id()) {
                return back()->withInput()->with('error', 'نقش مدیر کل را نمی‌توانید از حساب خودتان بردارید.');
            }
            if ($this->isLastAdmin($user)) {
                return back()->withInput()->with('error', 'این تنها مدیر کل سایت است و نقشش را نمی‌توان تغییر داد.');
            }
        }

        $oldValues = $user->toArray();
        $wasVerified = $user->hasVerifiedEmail();

        $user->fill([
            'name' => $validated['name'],
            'email' => $validated['email'] ?? $user->email,
            'role' => $validated['role'],
            'affiliation' => $validated['affiliation'] ?? null,
            'is_verified_scholar' => $request->boolean('is_verified_scholar'),
        ]);
        if ($mayContact) {
            $user->phone = Phone::normalize($validated['phone'] ?? null);
        }
        // Verified by the admin's decision, e.g. for a member without an email of their own (step 14.671)
        // (a form without the field, sent from elsewhere, leaves it as it was)
        $verified = $request->has('email_verified') ? $request->boolean('email_verified') : $wasVerified;
        if ($verified !== $wasVerified) {
            $user->email_verified_at = $verified ? now() : null;
        }
        $user->save();
        if ($verified && ! $wasVerified) {
            // the names held on the user's suggestions and notes until their account was verified (backlog item 76)
            \App\Auth\HeldCredit::release($user);
        }

        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'action' => 'update',
            'old_values' => $oldValues,
            'new_values' => $user->toArray(),
            'ip_address' => $request->ip(),
        ]);

        return redirect()->route('admin.users.index')
            ->with('success', "مشخصات و سطح دسترسی کاربر [{$user->name}] با موفقیت به‌روزرسانی شد.");
    }

    /** The user's picture, as on their own account page (backlog item 66, step 14.673) */
    public function avatar(Request $request, User $user)
    {
        $request->validate(['avatar' => 'required|file|image|mimes:jpg,jpeg,png,webp,gif|max:5120']);
        $old = $user->avatar_path;

        try {
            UserAvatar::upload($user, $request->file('avatar'));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['avatar' => $e->getMessage()]);
        }
        $this->logAvatar($request, $user, $old);

        return back()->with('success', "تصویر [{$user->name}] ذخیره شد.");
    }

    public function destroyAvatar(Request $request, User $user)
    {
        $old = $user->avatar_path;
        UserAvatar::remove($user);
        $this->logAvatar($request, $user, $old);

        return back()->with('success', "تصویر [{$user->name}] برداشته شد و حرف نخست نامش به‌جای آن می‌آید.");
    }

    private function logAvatar(Request $request, User $user, ?string $old): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'action' => 'update',
            'old_values' => ['avatar_path' => $old],
            'new_values' => ['avatar_path' => $user->avatar_path, 'avatar_source' => $user->avatar_source],
            'ip_address' => $request->ip(),
        ]);
    }

    public function destroy(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->with('error', 'امکان حذف حساب کاربری جاری خودتان وجود ندارد.');
        }
        abort_if($user->role === Permissions::SUPER_ROLE && ! auth()->user()->isAdmin(), 403, 'حذف مدیر کل فقط با مدیر کل است.');
        if ($user->role === Permissions::SUPER_ROLE && $this->isLastAdmin($user)) {
            return back()->with('error', 'این تنها مدیر کل سایت است و حذف نمی‌شود.');
        }

        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'action' => 'delete',
            'old_values' => $user->toArray(),
            'ip_address' => request()->ip(),
        ]);

        $user->delete();

        return back()->with('info', "کاربر [{$user->name}] با موفقیت حذف شد.");
    }

    /**
     * The user's own exceptions to their role's permissions (backlog item 84). Not for an admin, who holds all, nor
     * for one's own account; whoever is not an admin changes only the permissions they hold themselves.
     */
    public function permissions(Request $request, User $user)
    {
        $by = $request->user();
        if ($user->role === Permissions::SUPER_ROLE) {
            return back()->with('error', 'مدیر کل همۀ دسترسی‌ها را دارد و دسترسی ویژه نمی‌گیرد.');
        }
        if ($user->id === $by->id) {
            return back()->with('error', 'دسترسی‌های حساب خودتان را نمی‌توانید تغییر دهید.');
        }
        $states = $request->validate(['permissions' => 'array', 'permissions.*' => 'in:role,grant,deny'])['permissions'] ?? [];
        $before = $user->permissionExceptions();
        if (! $by->isAdmin()) {
            foreach (array_keys(Permissions::ALL) as $key) {
                $was = array_key_exists($key, $before) ? ($before[$key] ? 'grant' : 'deny') : 'role';
                if (! $by->hasPermission($key)) {
                    $states[$key] = $was;
                }
            }
        }

        $changes = Permissions::saveExceptions($user, $states, $by->id);
        if (! array_filter($changes)) {
            return back()->with('info', 'دسترسی‌ها تغییری نکرد.');
        }

        AuditLog::create([
            'user_id' => $by->id,
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'action' => 'update',
            'old_values' => ['permissions' => $before],
            'new_values' => ['permissions' => $user->permissionExceptions()],
            'ip_address' => $request->ip(),
        ]);
        \App\Observers\UserNotices::permissionsChanged($user, $changes);

        return back()->with('success', "دسترسی ویژۀ [{$user->name}] ذخیره شد.");
    }

    private function isLastAdmin(User $user): bool
    {
        return ! User::where('role', Permissions::SUPER_ROLE)->whereKeyNot($user->id)->exists();
    }
}
