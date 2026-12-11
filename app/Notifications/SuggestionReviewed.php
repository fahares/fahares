<?php

namespace App\Notifications;

use App\Models\FieldSuggestion;
use App\Models\User;

/**
 * Tells a submitter how their suggestion was reviewed, or (event "demoted") that another reading
 * was adopted for the field and theirs became an alternative or was superseded.
 */
class SuggestionReviewed extends SuggestionNotification
{
    public const TYPE = 'suggestion.reviewed';

    public function __construct(FieldSuggestion $suggestion, public string $event = 'reviewed')
    {
        parent::__construct($suggestion);
    }

    protected function title(): string
    {
        $s = $this->suggestion;

        return match (true) {
            $this->event === 'demoted' && $s->standing === 'superseded' => __('قول شما دربارۀ «:field» منسوخ شد', ['field' => $this->fieldLabel()]),
            $this->event === 'demoted' => __('قول دیگری دربارۀ «:field» مختار شد', ['field' => $this->fieldLabel()]),
            $s->kind === 'feedback' => __('گزارش شما دربارۀ سایت بررسی شد'),
            $s->status === 'rejected' => __('پیشنهاد شما دربارۀ «:field» پذیرفته نشد', ['field' => $this->fieldLabel()]),
            $s->standing === 'alternative' => __('پیشنهاد شما دربارۀ «:field» به‌عنوان «قول دیگر» ثبت شد', ['field' => $this->fieldLabel()]),
            default => __('پیشنهاد شما دربارۀ «:field» تأیید شد', ['field' => $this->fieldLabel()]),
        };
    }

    protected function lines(object $notifiable): array
    {
        $s = $this->suggestion;
        $lines = [$this->placeLine(), __($s->kind === 'feedback' ? 'گزارش شما: :value' : 'پیشنهاد شما: :value', ['value' => self::short($s->applied_value ?? $s->suggested_value, 200)])];

        if ($this->event === 'demoted') {
            $replacement = $s->supersededBy;
            $lines[] = $s->standing === 'superseded'
                ? __('قول شما در «سابقۀ اصلاحات» صفحه می‌ماند و سهم شما در آن دیده می‌شود.')
                : __('قول شما با مستندش به‌عنوان «قول دیگر» در صفحه می‌ماند.');
            if ($replacement) {
                $lines[] = __('مقدار منتخب تازه: :value', ['value' => self::short($replacement->display_value, 200)]);
                if ($replacement->public_note) {
                    $lines[] = __('یادداشت داور: :note', ['note' => self::short($replacement->public_note, 500)]);
                }
            }

            return $lines;
        }

        $lines[] = match (true) {
            $s->kind === 'feedback' && $s->status === 'rejected' => __('داور گزارش را بررسی کرد و تغییری لازم ندانست.'),
            $s->kind === 'feedback' => __('داور به گزارش شما رسیدگی کرد.'),
            $s->status === 'rejected' => __('داور پیشنهاد را نپذیرفت.'),
            $s->kind === 'note' => __('یادداشت شما در صفحۀ رکورد، بخش «یادداشت‌ها و منابع پژوهشی»، منتشر شد.'),
            $s->standing === 'adopted' => __('پیشنهاد در شناسنامۀ رکورد اعمال شد و به‌عنوان «مقدار منتخب» با مستندش در صفحه نمایش داده می‌شود.'),
            $s->standing === 'alternative' => __('مقدار رکورد تغییر نکرد، ولی پیشنهاد شما با مستندش به‌عنوان «قول دیگر» در صفحه نمایش داده می‌شود.'),
            $s->standing === 'edit' => __('اصلاح در شناسنامۀ رکورد اعمال شد.'),
            default => __('داور به پیشنهاد شما رسیدگی کرد.'),
        };
        // a name's Arabic writing corrected alone: the pages of the other language show no change
        if ($s->status === 'approved' && $s->changedItsLanguageAlone()) {
            $lines[] = __('این اصلاح در صفحه‌های عربی سایت دیده می‌شود.');
        }
        if ($s->public_note) {
            $lines[] = __('یادداشت داور: :note', ['note' => self::short($s->public_note, 500)]);
        }
        if ($s->status === 'approved' && (($s->standing && $s->standing !== 'edit') || $s->kind === 'note') && ! $s->credit_name && ! $s->held_credit_name && $notifiable instanceof User) {
            $lines[] = __('اگر مایلید نامتان کنار این قول نمایش داده شود، آن را در «پیشنهادهای من» ثبت کنید.');
        }

        return $lines;
    }

    protected function url(object $notifiable): string
    {
        return $notifiable instanceof User ? route('my.suggestions') : $this->recordUrl();
    }

    protected function actionLabel(): string
    {
        return __('مشاهده');
    }
}
