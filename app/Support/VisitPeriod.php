<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The days a visit report covers (step 14.838): the last N, or from one Jalali day to another, both counted */
final class VisitPeriod
{
    public const PRESETS = [1 => 'امروز', 7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز', 365 => 'یک سال'];

    private const LONGEST = 731;

    /** $preset is null for days typed by hand */
    private function __construct(public readonly Carbon $from, public readonly Carbon $to, public readonly ?int $preset)
    {
    }

    public static function fromRequest(Request $request): self
    {
        $today = Carbon::parse(PageViews::today());
        $from = Jalali::parseDate(self::text($request, 'from'));
        $to = Jalali::parseDate(self::text($request, 'to'));
        if ($from || $to) {
            $to = $to ? Carbon::parse($to)->min($today) : $today->copy();
            $from = $from ? Carbon::parse($from)->min($today) : $to->copy()->subDays(29);
            if ($from->gt($to)) {
                [$from, $to] = [$to, $from];
            }

            return new self($from->max($to->copy()->subDays(self::LONGEST - 1)), $to, null);
        }
        $days = (int) self::text($request, 'days');
        $days = isset(self::PRESETS[$days]) ? $days : 30;

        return new self($today->copy()->subDays($days - 1), $today, $days);
    }

    /** The same period without the days before $day, the first one views were counted on */
    public function notBefore(?string $day): self
    {
        return $day && $this->since() < $day && $day <= $this->until() ? new self(Carbon::parse($day), $this->to, $this->preset) : $this;
    }

    private static function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    public function length(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    public function since(): string
    {
        return $this->from->toDateString();
    }

    public function until(): string
    {
        return $this->to->toDateString();
    }

    /** Every day, so a quiet one shows as a gap rather than disappearing @return list<string> */
    public function days(): array
    {
        $days = [];
        for ($day = $this->from->copy(); $day->lte($this->to); $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    /** The days that are over: today would make any comparison look like a fall. Null when only today is asked */
    public function whole(): ?self
    {
        $yesterday = Carbon::parse(PageViews::today())->subDay();

        return $this->from->gt($yesterday) ? null : new self($this->from, $this->to->min($yesterday), null);
    }

    /** As many days, right before these */
    public function previous(): self
    {
        return new self($this->from->copy()->subDays($this->length()), $this->from->copy()->subDay(), null);
    }

    /** The query of a link that keeps these days */
    public function query(): array
    {
        return $this->preset ? ['days' => $this->preset]
            : ['from' => Jalali::format($this->from, 'y/M/d'), 'to' => Jalali::format($this->to, 'y/M/d')];
    }
}
