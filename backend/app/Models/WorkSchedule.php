<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkSchedule extends Model
{
    public const DAY_NAMES = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

    protected $fillable = ['name', 'days', 'late_tolerance', 'is_default'];

    protected function casts(): array
    {
        return ['days' => 'array', 'late_tolerance' => 'integer', 'is_default' => 'boolean'];
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public static function default(): ?self
    {
        return static::where('is_default', true)->first();
    }

    /** Horaire prévu un jour donné : null si non travaillé. */
    public function forDay(CarbonInterface $date): ?array
    {
        return $this->days[(string) $date->dayOfWeekIso] ?? null;
    }

    /** Minutes de travail prévues un jour donné (amplitude moins la pause). */
    public function plannedMinutes(CarbonInterface $date): int
    {
        $day = $this->forDay($date);
        if (! $day) {
            return 0;
        }

        return max(0, self::toMinutes($day['end']) - self::toMinutes($day['start']) - (int) ($day['break'] ?? 0));
    }

    public function weeklyMinutes(): int
    {
        $total = 0;
        foreach ($this->days as $day) {
            $total += max(0, self::toMinutes($day['end']) - self::toMinutes($day['start']) - (int) ($day['break'] ?? 0));
        }

        return $total;
    }

    public static function toMinutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }
}
