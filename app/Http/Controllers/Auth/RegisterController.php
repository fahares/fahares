<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AccountName;
use App\Support\FormGuard;
use App\Support\IntendedUrl;
use App\Support\Phone;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RegisterController extends Controller
{
    public function showRegistrationForm()
    {
        if (Auth::check()) {
            return redirect()->route('home');
        }
        IntendedUrl::remember(request());

        return view('auth.register');
    }

    public function register(Request $request)
    {
        // Bots that fill every sign-up form they find made accounts with other people's emails (step 14.858)
        FormGuard::check($request);

        // The short form in the suggestion desk's sign-in dialog has no repeat field; its password can be shown instead.
        // It asks for an email and a password only (step 14.156): the name is the one typed for the credit, if any
        $fromDesk = $request->boolean('desk');
        $validated = $request->validate([
            'name' => [$fromDesk ? 'nullable' : 'required', 'string', 'max:255', AccountName::rule()],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => array_merge(['required', 'string', 'min:8'], $request->has('password_confirmation') ? ['confirmed'] : []),
            'affiliation' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40', Phone::rule()],
        ], [
            'name.required' => __('نام و نام خانوادگی الزامی است.'),
            'email.required' => __('نشانی رایانامه الزامی است.'),
            'email.email' => __('فرمت نشانی رایانامه نامعتبر است.'),
            'email.unique' => __('این نشانی رایانامه پیش‌تر در سامانه ثبت شده است.'),
            'password.required' => __('گذرواژه الزامی است.'),
            'password.min' => __('طول گذرواژه باید حداقل ۸ نویسه باشد.'),
            'password.confirmed' => __('تکرار گذرواژه با گذرواژه اصلی همخوانی ندارد.'),
        ]);

        $user = User::create([
            'name' => trim($validated['name'] ?? '') ?: Str::before($validated['email'], '@'),
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'affiliation' => $validated['affiliation'] ?? null,
            'phone' => Phone::normalize($validated['phone'] ?? null),
            'role' => 'user',
            'locale' => app()->getLocale(),
            'is_verified_scholar' => false,
        ]);

        // Sends the verification link (framework listener for Registered)
        event(new Registered($user));
        Auth::login($user);
        $request->session()->regenerate();
        IntendedUrl::remember($request);

        $request->session()->flash('success', __('ثبت‌نام با موفقیت انجام شد. پژوهشگر گرامی :name، به پایگاه فهارس خوش آمدید. پیوند تأیید ایمیل به :email فرستاده شد؛ پس از تأیید آن، نام شما کنار اصلاحاتتان منتشر می‌شود.', ['name' => $user->name, 'email' => $user->email]));
        $target = redirect()->intended(route('home'));

        // The sign-in dialog of the suggestion desk posts here with fetch. It sends the waiting suggestion at once with
        // the new session's token, or follows the returned address
        return $request->expectsJson()
            ? response()->json(['redirect' => $target->getTargetUrl(), 'csrf' => csrf_token(), 'name' => $user->name])
            : $target;
    }
}
