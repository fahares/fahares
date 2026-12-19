<?php

namespace App\Models;

use App\Models\Concerns\RecountsPerson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person connected with a manuscript (scribe, owner, endower, corrector…), linked to a person record or kept
 * as a name only. The scribes (role «scribe», step 13.151) are the copy's scribe list; ROLES are the others.
 */
class ManuscriptPerson extends Model
{
    use RecountsPerson;

    protected $table = 'manuscript_people';

    protected $guarded = ['id'];

    /** The role of the copy's scribes; the primary one (manuscripts.scribe_id) is at position 0. */
    public const SCRIBE = 'scribe';

    /**
     * Roles in display order; a page prints a label through __().
     *
     * @i18n
     */
    public const ROLES = [
        'owner' => 'مالک',
        'endower' => 'واقف',
        'corrector' => 'مصحح',
        'collator' => 'مقابله‌کننده',
        'glossator' => 'محشی',
        'patron' => 'سفارش‌دهنده یا اهداشونده',
        'illuminator' => 'مذهّب',
        'painter' => 'نگارگر',
        'binder' => 'صحاف',
        'reader' => 'خواننده (یادداشت مطالعه)',
    ];

    protected static function booted(): void
    {
        // A hedge word that opens the name, or that is the whole note, is the row's certainty (item 18, step 14.766)
        static::saving(function (ManuscriptPerson $row) {
            if ($row->isDirty('hedge_raw')) {
                return;
            }
            [$name, $hedge] = $row->isDirty('name') ? \App\Support\Certainty::splitName($row->name) : [$row->name, null];
            $note = $row->isDirty('note') ? \App\Support\Certainty::onlyHedge($row->note) : null;
            if ($hedge !== null || $note !== null) {
                $row->forceFill(['name' => $name, 'hedge_raw' => $hedge ?? $note, 'certainty' => \App\Support\Certainty::of($hedge ?? $note)]
                    + ($note !== null ? ['note' => null] : []));
            }
        });
    }

    public function manuscript(): BelongsTo
    {
        return $this->belongsTo(Manuscript::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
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
        return self::ROLES[$this->role] ?? $this->role;
    }
}
