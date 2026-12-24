<?php

namespace App\Http\Controllers;

use App\Models\FieldSuggestion;
use App\Notifications\SuggestionNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The «تماس با ما» page and its form (backlog item 173, step 14.431). A message is stored as site
 * feedback of category "contact", so it reaches the panel's review queue, its notifications and its
 * conversation box; a guest's reply goes to the email they gave. Spam: a honeypot field, a minimum
 * time on the page, and the route's rate limit. The same text from the same sender within
 * REPEAT_MINUTES is one message: a button pressed three times stored three (step 14.810).
 */
class ContactController extends Controller
{
    /** A form sent sooner than this after the page was rendered is taken for a bot */
    public const MIN_SECONDS = 3;

    /** The same sender's same text within this many minutes is not stored again */
    public const REPEAT_MINUTES = 10;

    public function show(Request $request)
    {
        $phones = collect(config('contact.phones', []))->map(function (array $phone) {
            $digits = ltrim($phone['number'], '+');

            return $phone + [
                'digits' => $digits,
                'whatsapp_url' => ! empty($phone['whatsapp']) ? 'https://wa.me/' . $digits : null,
                'telegram_url' => ! empty($phone['telegram']) ? 'https://t.me/+' . $digits : null,
                'eitaa_url' => ! empty($phone['eitaa']) ? 'https://eitaa.com/' . ltrim($phone['eitaa'], '@') : null,
            ];
        });

        return view('pages.contact', [
            'email' => config('contact.email'),
            'phones' => $phones,
            'startedAt' => encrypt(now()->timestamp),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $validated = $request->validate([
            'name' => [$user ? 'nullable' : 'required', 'string', 'max:100'],
            'email' => [$user ? 'nullable' : 'required', 'email', 'max:100'],
            'subject' => 'nullable|string|max:200',
            'message' => 'required|string|min:10|max:5000',
            'website' => 'nullable|max:0',
            'started' => 'required|string',
        ], [
            'name.required' => __('نام خود را بنویسید.'),
            'email.required' => __('ایمیل خود را بنویسید تا بتوانیم پاسخ دهیم.'),
            'email.email' => __('نشانی ایمیل درست نیست.'),
            'message.required' => __('متن پیام را بنویسید.'),
            'message.min' => __('متن پیام را کمی کامل‌تر بنویسید.'),
            'message.max' => __('متن پیام حداکثر ۵۰۰۰ نویسه است.'),
            'website.max' => __('ارسال پذیرفته نشد.'),
            'started.required' => __('ارسال پذیرفته نشد. صفحه را دوباره باز کنید.'),
        ]);

        try {
            $started = (int) decrypt($validated['started']);
        } catch (\Throwable) {
            $started = 0;
        }
        if (! $started || now()->timestamp - $started < self::MIN_SECONDS) {
            return back()->withInput()->withErrors(['form' => __('ارسال پذیرفته نشد. چند لحظه بعد دوباره بفرستید.')]);
        }

        $subject = trim($validated['subject'] ?? '') ?: null;
        $sent = redirect()->route('contact')->with('contact_sent', __('پیام شما رسید. سپاس از نامه‌تان؛ به‌زودی پاسخ می‌دهیم.'));

        // A second press of the button, or the form sent again from the browser's history: the first one is kept
        $sender = $user ? 'u' . $user->id : mb_strtolower(trim($validated['email']));
        $key = 'contact-sent:' . sha1($sender . '|' . $subject . '|' . trim($validated['message']));
        if (! Cache::add($key, 1, now()->addMinutes(self::REPEAT_MINUTES))) {
            return $sent;
        }

        $suggestion = FieldSuggestion::create([
            'suggestable_type' => null,
            'suggestable_id' => null,
            'kind' => 'feedback',
            'field_name' => 'contact',
            // The subject heads the text, so the panel shows it without knowing this form
            'suggested_value' => ($subject ? "موضوع: {$subject}\n\n" : '') . trim($validated['message']),
            'payload' => array_filter([
                'url' => '/contact',
                'title' => 'تماس با ما',
                'subject' => $subject,
                'agent' => Str::limit((string) $request->userAgent(), 300, ''),
            ]),
            'user_id' => $user?->id,
            'guest_name' => $user ? $user->name : trim($validated['name']),
            'guest_email' => $user ? $user->email : $validated['email'],
            // A guest wrote to be answered: the reply from the panel goes to their email
            'notify_submitter' => ! $user,
            'status' => 'pending',
        ]);

        SuggestionNotifier::submitted($suggestion);

        return $sent;
    }
}
