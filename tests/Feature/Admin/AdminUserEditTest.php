<?php

namespace Tests\Feature\Admin;

use App\Models\FieldSuggestion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** What a user changes on their own account page, the admin changes in the panel too (step 14.673) */
class AdminUserEditTest extends TestCase
{
    private function user(string $role, array $attributes = []): User
    {
        return User::create(['name' => "کاربر {$role}", 'email' => $role . '-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => $role] + $attributes);
    }

    public function test_the_admin_uploads_and_removes_a_users_picture(): void
    {
        $admin = $this->user('admin');
        $member = $this->user('researcher');

        $this->actingAs($admin)->get(route('admin.users.edit', $member))->assertOk()->assertSee('data-user-avatar', false);
        $this->post(route('admin.users.avatar', $member), ['avatar' => UploadedFile::fake()->image('p.jpg', 500, 300)])
            ->assertRedirect()->assertSessionHas('success');

        $member->refresh();
        $this->assertSame('upload', $member->avatar_source);
        $this->assertTrue(Storage::disk('public')->exists($member->avatar_path));
        $path = $member->avatar_path;
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => User::class, 'auditable_id' => $member->id, 'user_id' => $admin->id]);

        $this->post(route('admin.users.avatar', $member), ['avatar' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('avatar');

        $this->delete(route('admin.users.avatar.destroy', $member))->assertRedirect();
        $this->assertNull($member->fresh()->avatar_path);
        $this->assertSame('none', $member->fresh()->avatar_source);
        $this->assertFalse(Storage::disk('public')->exists($path));
    }

    public function test_a_member_without_users_manage_cannot_change_a_picture(): void
    {
        $researcher = $this->user('researcher');
        $member = $this->user('researcher');

        $this->actingAs($researcher)->post(route('admin.users.avatar', $member), ['avatar' => UploadedFile::fake()->image('p.jpg')])
            ->assertForbidden();
    }

    public function test_the_admin_changes_email_and_phone_and_verifies_the_account(): void
    {
        Notification::fake();
        $admin = $this->user('admin');
        $member = $this->user('researcher');
        $suggestion = FieldSuggestion::create([
            'suggestable_type' => User::class, 'suggestable_id' => $member->id, 'field_name' => 'name',
            'suggested_value' => 'x', 'rationale_citation' => 'y', 'user_id' => $member->id, 'held_credit_name' => 'نام نگه‌داشته',
        ]);
        $this->assertFalse($member->hasVerifiedEmail());

        $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'name' => $member->name, 'role' => 'researcher', 'email' => 'nomail-' . $member->id . '@members.invalid',
            'phone' => '۰۹۱۲ ۱۲۳ ۴۵۶۷', 'email_verified' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertSame('nomail-' . $member->id . '@members.invalid', $member->email);
        $this->assertNotNull($member->phone);
        $this->assertStringNotContainsString('۰', $member->phone);
        $this->assertTrue($member->hasVerifiedEmail());
        $this->assertSame('نام نگه‌داشته', $suggestion->fresh()->credit_name);
        $this->assertNull($suggestion->fresh()->held_credit_name);
        $this->get(route('admin.users.edit', $member))->assertOk()->assertSee('تأیید در')->assertSee('name="phone"', false);

        // a request without the fields leaves the email and the verification as they were
        $this->put(route('admin.users.update', $member), ['name' => $member->name, 'role' => 'researcher'])->assertSessionHasNoErrors();
        $this->assertTrue($member->fresh()->hasVerifiedEmail());
        $this->assertSame('nomail-' . $member->id . '@members.invalid', $member->fresh()->email);

        // an email another account holds is refused
        $other = $this->user('researcher');
        $this->put(route('admin.users.update', $member), ['name' => $member->name, 'role' => 'researcher', 'email' => $other->email, 'email_verified' => '1'])
            ->assertSessionHasErrors('email');
    }

    public function test_without_users_contact_the_phone_is_neither_shown_nor_changed(): void
    {
        $editor = $this->user('editor');
        \Illuminate\Support\Facades\DB::table('user_permissions')->insert([
            ['user_id' => $editor->id, 'permission' => 'users.manage', 'granted' => true, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $editor->id, 'permission' => 'users.contact', 'granted' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $editor->forgetPermissionExceptions();
        $this->assertTrue($editor->hasPermission('users.manage'));
        $this->assertFalse($editor->hasPermission('users.contact'));
        $member = $this->user('researcher', ['phone' => '09121234567']);

        $this->actingAs($editor)->get(route('admin.users.edit', $member))->assertOk()->assertDontSee('name="phone"', false);
        $this->put(route('admin.users.update', $member), ['name' => 'نام تازه', 'role' => 'researcher', 'email' => $member->email, 'phone' => ''])
            ->assertRedirect();
        $this->assertSame('09121234567', $member->fresh()->phone);
        $this->assertSame('نام تازه', $member->fresh()->name);
    }
}
