<?php

namespace App\Models;

use App\Models\Concerns\RecountsPerson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person connected with a work (author, translator, dedicatee, commissioner…), linked to a person record or
 * kept as a name only, with how sure the catalogue is. The authors (role «author», step 13.151) are the work's
 * author list; ROLES are the others.
 */
class WorkPerson extends Model
{
    use RecountsPerson;

    protected $table = 'work_people';

    protected $guarded = ['id'];

    /** The role of the work's authors; the primary one (works.author_id) is at position 0. */
    public const AUTHOR = 'author';

    /** The role of a person the work is wrongly attributed to. */
    public const FALSELY_ATTRIBUTED = 'falsely_attributed';

    /**
     * Roles in display order; a page prints a label through __().
     *
     * @i18n
     */
    public const ROLES = [
        // A name the work was wrongly given (step 14.506): a forger's «عماد الحسنی» in a recension of باباشاه's
        // «آداب المشق». Not an author, so the person's own works do not count it; his page lists it in a tab of its own
        self::FALSELY_ATTRIBUTED => 'منسوب به (انتساب نادرست)',
        'translator' => 'مترجم',
        'original_author' => 'مؤلف متن اصلی',
        'dedicatee' => 'تقدیم‌شده به',
        'commissioner' => 'به سفارش یا درخواست',
        'subject' => 'دربارۀ (موضوع اثر)',
        'editor' => 'مصحح یا ویراستار',
        'other' => 'نقش دیگر',
    ];

    /**
     * The person page's tab for each role: the works this person is connected with in it.
     *
     * @i18n
     */
    public const PERSON_TABS = [
        self::FALSELY_ATTRIBUTED => 'آثاری که به نادرستی به او منسوب‌اند',
        'translator' => 'ترجمه‌ها',
        'original_author' => 'ترجمه‌های آثار او',
        'dedicatee' => 'آثار تقدیم‌شده به او',
        'commissioner' => 'آثار به سفارش او',
        'subject' => 'آثار دربارۀ او',
        'editor' => 'آثار به تصحیح او',
        'other' => 'نقش‌های دیگر در آثار',
    ];

    /**
     * How sure the catalogue is; null means it says nothing either way.
     *
     * @i18n
     */
    public const CERTAINTIES = [
        'certain' => 'قطعی',
        'probable' => 'محتمل',
        'doubtful' => 'مشکوک',
    ];

    public function work(): BelongsTo
    {
        return $this->belongsTo(Work::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function sourceEntry(): BelongsTo
    {
        return $this->belongsTo(SourceEntry::class);
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(FieldSuggestion::class, 'suggestion_id');
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->person?->name ?? (string) $this->name;
    }

    public function getRoleLabelAttribute(): string
    {
        return isset(self::ROLES[$this->role]) ? __(self::ROLES[$this->role]) : $this->role;
    }

    /** The cataloguer's own hedge word, else the certainty when it is not plain: «ظاهراً», «؟», «محتمل». */
    public function getHedgeLabelAttribute(): ?string
    {
        if ($this->hedge_raw) {
            return $this->hedge_raw;
        }

        return in_array($this->certainty, ['probable', 'doubtful'], true) ? __(self::CERTAINTIES[$this->certainty]) : null;
    }
}
