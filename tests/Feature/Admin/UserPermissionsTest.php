<?php

namespace Tests\Feature\Admin;

use App\Auth\Permissions;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** A user's own permissions beside their role (backlog item 84) */
class UserPermissionsTest extends TestCase
{
    private function user(string $role): User
    {
        return User::create(['name' => "کاربر {$role}", 'email' => $role . '-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => $role]);
    }

    public function test_an_admin_gives_a_researcher_one_section_and_takes_one_from_an_editor(): void
    {
        Notification::fake();
        $admin = $this->user('admin');
        $researcher = $this->user('researcher');
        $editor = $this->user('editor');
        $this->assertFalse($researcher->hasPermission('search.stats'));

        $this->actingAs($admin)->get(route('admin.users.edit', $researcher))->assertOk()->assertSee('data-user-permissions', false);
        $this->put(route('admin.users.permissions', $researcher), ['permissions' => ['panel.access' => 'grant', 'search.stats' => 'grant', 'notes.publish' => 'role']])
            ->assertRedirect()->assertSessionHas('success');

        $fresh = $researcher->fresh();
        $this->assertTrue($fresh->hasPermission('search.stats'));
        $this->assertTrue($fresh->canAccessAdmin());
        $this->assertFalse($fresh->hasPermission('users.manage'));
        $this->actingAs($fresh)->get('/admin/search-stats')->assertOk();
        $this->actingAs($fresh)->get('/admin/users')->assertForbidden();

        $this->assertDatabaseHas('audit_logs', ['auditable_type' => User::class, 'auditable_id' => $researcher->id, 'action' => 'update', 'user_id' => $admin->id]);
        Notification::assertSentTo($fresh, Notice::class, fn ($n) => str_contains(implode(' ', $n->lines), 'آمار'));

        // taken from an editor's role; a state equal to the role is stored as none
        $this->actingAs($admin)->put(route('admin.users.permissions', $editor), ['permissions' => ['panel.access' => 'deny', 'suggestions.review' => 'grant']]);
        $this->assertFalse($editor->fresh()->canAccessAdmin());
        $this->assertSame(['panel.access' => false], $editor->fresh()->permissionExceptions());
        $this->actingAs($editor->fresh())->get('/admin')->assertForbidden();

        // back to the role
        $this->actingAs($admin)->put(route('admin.users.permissions', $editor), ['permissions' => []]);
        $this->assertTrue($editor->fresh()->canAccessAdmin());
        $this->assertSame(0, DB::table('user_permissions')->where('user_id', $editor->id)->count());

        $this->get(route('admin.users.index'))->assertOk()->assertSee('data-user-exceptions', false);
    }

    public function test_the_admin_keeps_everything_and_nobody_changes_their_own_or_gives_what_they_lack(): void
    {
        $admin = $this->user('admin');
        $other = $this->user('admin');
        $this->actingAs($admin)->put(route('admin.users.permissions', $other), ['permissions' => ['panel.access' => 'deny']])->assertSessionHas('error');
        $this->assertTrue($other->fresh()->canAccessAdmin());

        // an editor whose role was let manage the matrix and the users
        DB::table('role_permissions')->insert([['role' => 'editor', 'permission' => 'roles.manage'], ['role' => 'editor', 'permission' => 'users.manage']]);
        Permissions::flush();
        $editor = $this->user('editor');
        $researcher = $this->user('researcher');

        $this->actingAs($editor)->put(route('admin.users.permissions', $editor), ['permissions' => ['system.manage' => 'grant']])->assertSessionHas('error');
        $this->actingAs($editor)->put(route('admin.users.permissions', $researcher), ['permissions' => ['panel.access' => 'grant', 'system.manage' => 'grant']]);
        $this->assertTrue($researcher->fresh()->canAccessAdmin());
        $this->assertFalse($researcher->fresh()->hasPermission('system.manage'));

        // without roles.manage the form is neither shown nor taken
        $plain = $this->user('editor');
        DB::table('role_permissions')->where('role', 'editor')->where('permission', 'roles.manage')->delete();
        Permissions::flush();
        $this->actingAs($plain)->put(route('admin.users.permissions', $researcher), ['permissions' => []])->assertForbidden();
        $this->assertTrue($researcher->fresh()->canAccessAdmin());
    }
}
