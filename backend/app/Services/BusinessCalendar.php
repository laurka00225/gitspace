<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Décompte des délais en heures ouvrées (EF-30, RG-05).
 * Mode « business » : jours ouvrés (lundi–vendredi par défaut), plage 7 h 30 – 17 h 30, hors jours fériés.
 * Mode « 24x7 » : temps calendaire (P1).
 */
class BusinessCalendar
{
    public const BUSINESS = 'business';
    public const ALWAYS = '24x7';

    private int $startMinute;
    private int $endMinute;
    /** @var int[] ISO 1 = lundi … 7 = dimanche */
    private array $days;
    /** @var array<string,bool> */
    private array $holidays;

    public function __construct(?string $start = null, ?string $end = null, ?array $days = null, ?array $holidays = null)
    {
        $start ??= Setting::get('business_start');
        $end ??= Setting::get('business_end');
        $this->startMinute = $this->toMinutes($start);
        $this->endMinute = $this->toMinutes($end);
        $this->days = $days ?? array_map('intval', explode(',', (string) Setting::get('business_days')));
        $holidays ??= Holiday::query()->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all();
        $this->holidays = array_fill_keys($holidays, true);
    }

    private function toMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    public function dayMinutes(): int
    {
        return $this->endMinute - $this->startMinute;
    }

    public function isWorkingDay(CarbonInterface $d): bool
    {
        return in_array($d->isoWeekday(), $this->days, true) && ! isset($this->holidays[$d->format('Y-m-d')]);
    }

    public function isBusinessTime(CarbonInterface $at): bool
    {
        if (! $this->isWorkingDay($at)) {
            return false;
        }
        $m = $at->hour * 60 + $at->minute;

        return $m >= $this->startMinute && $m < $this->endMinute;
    }

    private function dayStart(CarbonImmutable $d): CarbonImmutable
    {
        return $d->startOfDay()->addMinutes($this->startMinute);
    }

    private function dayEnd(CarbonImmutable $d): CarbonImmutable
    {
        return $d->startOfDay()->addMinutes($this->endMinute);
    }

    /**
     * Instant atteint après $minutes de délai à partir de $from.
     */
    public function add(CarbonInterface $from, int $minutes, string $mode = self::BUSINESS): CarbonImmutable
    {
        $cursor = CarbonImmutable::instance($from)->second(0);
        if ($mode === self::ALWAYS) {
            return $cursor->addMinutes($minutes);
        }

        $remaining = $minutes;
        for ($guard = 0; $guard < 3660; $guard++) {
            if (! $this->isWorkingDay($cursor)) {
                $cursor = $this->dayStart($cursor->addDay());
                continue;
            }
            if ($cursor->lt($this->dayStart($cursor))) {
                $cursor = $this->dayStart($cursor);
            }
            $end = $this->dayEnd($cursor);
            if ($cursor->gte($end)) {
                $cursor = $this->dayStart($cursor->addDay());
                continue;
            }
            if ($remaining <= 0) {
                return $cursor;
            }
            $available = (int) $cursor->diffInMinutes($end);
            if ($remaining <= $available) {
                return $cursor->addMinutes($remaining);
            }
            $remaining -= $available;
            $cursor = $this->dayStart($cursor->addDay());
        }

        return $cursor;
    }

    /**
     * Minutes de délai écoulées entre deux instants.
     */
    public function between(CarbonInterface $from, CarbonInterface $to, string $mode = self::BUSINESS): int
    {
        $a = CarbonImmutable::instance($from)->second(0);
        $b = CarbonImmutable::instance($to)->second(0);
        if ($b->lte($a)) {
            return 0;
        }
        if ($mode === self::ALWAYS) {
            return (int) $a->diffInMinutes($b);
        }

        $total = 0;
        $day = $a->startOfDay();
        for ($guard = 0; $day->lte($b) && $guard < 3660; $guard++) {
            if ($this->isWorkingDay($day)) {
                $s = $this->dayStart($day)->max($a);
                $e = $this->dayEnd($day)->min($b);
                if ($e->gt($s)) {
                    $total += (int) $s->diffInMinutes($e);
                }
            }
            $day = $day->addDay();
        }

        return $total;
    }

    /** Prochain instant ouvré (utile pour l'affichage). */
    public function nextBusinessMoment(CarbonInterface $from): CarbonImmutable
    {
        return $this->add($from, 0);
    }
}
