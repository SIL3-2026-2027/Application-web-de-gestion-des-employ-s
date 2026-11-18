<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Présences et temps de travail (PRS-01 à PRS-06). */
class AttendanceService
{
    // ---------- Pointage (PRS-01) ----------

    public function clockIn(Employee $employee, ?float $latitude = null, ?float $longitude = null): Attendance
    {
        return DB::transaction(function () use ($employee, $latitude, $longitude) {
            Employee::whereKey($employee->id)->lockForUpdate()->first();

            if ($this->openSegment($employee)) {
                throw ValidationException::withMessages(['clock' => 'Vous êtes déjà pointé : pointez d’abord votre départ.']);
            }

            return $employee->attendances()->create([
                'date' => today(),
                'clock_in' => now()->startOfMinute(),
                'source' => 'application',
                'latitude' => $latitude,
                'longitude' => $longitude,
            ]);
        });
    }

    public function clockOut(Employee $employee): Attendance
    {
        $open = $this->openSegment($employee);
        if (! $open) {
            throw ValidationException::withMessages(['clock' => 'Aucune arrivée pointée aujourd’hui.']);
        }

        $open->update(['clock_out' => now()->startOfMinute()->max($open->clock_in)]);

        return $open;
    }

    /** Plage ouverte du jour. Une plage restée ouverte un jour précédent est une anomalie à corriger. */
    public function openSegment(Employee $employee): ?Attendance
    {
        return $employee->attendances()->whereDate('date', today())->whereNull('clock_out')->latest('clock_in')->first();
    }

    // ---------- Feuille de temps (PRS-03) ----------

    /**
     * Journée par journée : prévu, travaillé, retard, heures sup., congés, anomalies.
     *
     * @return array{days: list<array>, totals: array}
     */
    public function timesheet(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $schedule = $employee->effectiveSchedule();
        $today = CarbonImmutable::today();

        $segments = $employee->attendances()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->orderBy('clock_in')->get()
            ->groupBy(fn (Attendance $a) => $a->date->toDateString());
        $holidays = PublicHoliday::whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
            ->mapWithKeys(fn ($h) => [$h->date->toDateString() => $h->name]);
        $leaves = LeaveRequest::where('employee_id', $employee->id)->where('status', LeaveRequest::APPROVED)
            ->overlapping($from->toDateString(), $to->toDateString())->with('leaveType:id,name,color')->get();
        // Le suivi commence au premier pointage de l'employé : avant, aucun jour n'est compté comme absence
        $trackingStart = $employee->attendances()->min('date');
        $overtime = OvertimeRequest::where('employee_id', $employee->id)->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('status', ['approuve', 'en_attente'])->get()->groupBy(fn ($o) => $o->date->toDateString());

        $days = [];
        foreach (CarbonPeriod::create($from, $to) as $d) {
            $date = CarbonImmutable::instance($d);
            $key = $date->toDateString();
            $daySegments = $segments->get($key, collect());
            $hire = CarbonImmutable::parse($employee->hire_date);
            $beforeHire = $date->lt($hire);

            $planned = (! $schedule || isset($holidays[$key]) || $beforeHire) ? 0 : $schedule->plannedMinutes($date);
            $plan = $schedule?->forDay($date);

            // Congé approuvé (demi-journée : moitié du temps prévu)
            $leave = $leaves->first(fn (LeaveRequest $l) => $l->start_date->lte($date) && $l->end_date->gte($date));
            $halfDay = $leave && (($leave->start_date->isSameDay($date) && $leave->start_half_day) || ($leave->end_date->isSameDay($date) && $leave->end_half_day));
            if ($leave) {
                $planned = $halfDay ? intdiv($planned, 2) : 0;
            }

            $missingOut = $daySegments->contains(fn (Attendance $a) => ! $a->clock_out && $date->lt($today));
            $worked = $daySegments->sum(fn (Attendance $a) => ($a->clock_out || $date->isSameDay($today)) ? $a->minutes() : 0);

            $late = 0;
            if ($plan && $planned > 0 && ! $halfDay && $daySegments->isNotEmpty()) {
                $arrival = $daySegments->first()->clock_in;
                $minutesIn = $arrival->hour * 60 + $arrival->minute;
                $start = WorkSchedule::toMinutes($plan['start']);
                if ($minutesIn > $start + $schedule->late_tolerance) {
                    $late = $minutesIn - $start;
                }
            }

            $absent = $planned > 0 && $daySegments->isEmpty() && $date->lt($today)
                && $trackingStart !== null && $key >= CarbonImmutable::parse($trackingStart)->toDateString();
            $dayOvertime = $overtime->get($key, collect());

            $days[] = [
                'date' => $key,
                'weekday' => $date->dayOfWeekIso,
                'holiday' => $holidays[$key] ?? null,
                'planned' => $planned,
                'planned_start' => $planned > 0 ? ($plan['start'] ?? null) : null,
                'planned_end' => $planned > 0 ? ($plan['end'] ?? null) : null,
                'segments' => $daySegments->map(fn (Attendance $a) => [
                    'id' => $a->id,
                    'in' => $a->clock_in->format('H:i'),
                    'out' => $a->clock_out?->format('H:i'),
                    'source' => $a->source,
                ])->values(),
                'worked' => $worked,
                'late' => $late,
                'overtime_detected' => $planned > 0 || $worked > 0 ? max(0, $worked - $planned) : 0,
                'overtime_approved' => (int) $dayOvertime->where('status', 'approuve')->sum('minutes'),
                'overtime_pending' => (int) $dayOvertime->where('status', 'en_attente')->sum('minutes'),
                'leave' => $leave ? ['name' => $leave->leaveType->name, 'color' => $leave->leaveType->color, 'half_day' => $halfDay] : null,
                'anomalies' => array_values(array_filter([
                    $absent ? 'absence' : null,
                    $late ? 'retard' : null,
                    $missingOut ? 'sortie_manquante' : null,
                ])),
            ];
        }

        $collection = collect($days);

        return [
            'employee' => ['id' => $employee->id, 'full_name' => $employee->full_name],
            'schedule' => $schedule ? ['id' => $schedule->id, 'name' => $schedule->name, 'weekly_minutes' => $schedule->weeklyMinutes()] : null,
            'days' => $days,
            'totals' => [
                // Prévu jusqu'à aujourd'hui inclus : l'écart avec le travaillé reste juste en cours de mois
                'planned' => $collection->filter(fn ($d) => $d['date'] <= $today->toDateString())->sum('planned'),
                'worked' => $collection->sum('worked'),
                'overtime_approved' => $collection->sum('overtime_approved'),
                'late_count' => $collection->filter(fn ($d) => $d['late'] > 0)->count(),
                'late_minutes' => $collection->sum('late'),
                'absences' => $collection->filter(fn ($d) => in_array('absence', $d['anomalies'], true))->count(),
                'missing_out' => $collection->filter(fn ($d) => in_array('sortie_manquante', $d['anomalies'], true))->count(),
            ],
        ];
    }

    /** Situation du jour pour un employé (tableau de présence d'équipe). */
    public function todayStatus(Employee $employee): array
    {
        $sheet = $this->timesheet($employee, CarbonImmutable::today(), CarbonImmutable::today())['days'][0];
        $now = now()->hour * 60 + now()->minute;
        $open = collect($sheet['segments'])->contains(fn ($s) => $s['out'] === null);

        $status = match (true) {
            $sheet['leave'] && ! $sheet['leave']['half_day'] => 'conge',
            $open => 'present',
            count($sheet['segments']) > 0 => 'parti',
            $sheet['planned'] === 0 => 'repos',
            $sheet['planned_start'] && $now > WorkSchedule::toMinutes($sheet['planned_start']) + ($employee->effectiveSchedule()?->late_tolerance ?? 0) => 'non_arrive',
            default => 'attendu',
        };

        return [...$sheet, 'status' => $status];
    }

    // ---------- Corrections (PRS-05) ----------

    /** @param  list<array{in: string, out: string}>  $segments */
    public function requestCorrection(User $actor, Employee $employee, string $date, array $segments, string $reason): AttendanceCorrection
    {
        $this->checkSegments($segments);
        if (CarbonImmutable::parse($date)->isFuture()) {
            throw ValidationException::withMessages(['date' => 'Impossible de corriger un jour futur.']);
        }

        $correction = AttendanceCorrection::create(['employee_id' => $employee->id, 'date' => $date, 'segments' => $segments, 'reason' => $reason]);

        // Saisie par les RH pour un autre employé : appliquée immédiatement
        if ($actor->isHr() && $actor->employee?->id !== $employee->id) {
            $this->decideCorrection($actor, $correction, true);
        }

        return $correction->fresh();
    }

    public function decideCorrection(User $actor, AttendanceCorrection $correction, bool $approve, ?string $reason = null): AttendanceCorrection
    {
        DB::transaction(function () use ($actor, $correction, $approve, $reason) {
            $correction->update([
                'status' => $approve ? 'approuve' : 'refuse',
                'refusal_reason' => $approve ? null : $reason,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            if ($approve) {
                // Les pointages du jour sont remplacés ; l'historique reste dans le journal d'activité
                $old = Attendance::where('employee_id', $correction->employee_id)->whereDate('date', $correction->date)->get();
                activity('attendance')->causedBy($actor)->performedOn($correction)
                    ->withProperties(['before' => $old->map(fn ($a) => [$a->clock_in?->format('H:i'), $a->clock_out?->format('H:i')]), 'after' => $correction->segments])
                    ->log('Correction de pointage appliquée');
                Attendance::whereKey($old->pluck('id'))->delete();

                foreach ($correction->segments as $s) {
                    Attendance::create([
                        'employee_id' => $correction->employee_id,
                        'date' => $correction->date,
                        'clock_in' => $correction->date->copy()->setTimeFromTimeString($s['in']),
                        'clock_out' => $correction->date->copy()->setTimeFromTimeString($s['out']),
                        'source' => $actor->isHr() ? 'saisie_rh' : 'correction',
                    ]);
                }
            }
        });

        return $correction;
    }

    /** @param  list<array{in: string, out: string}>  $segments */
    private function checkSegments(array $segments): void
    {
        $previousOut = -1;
        foreach ($segments as $i => $s) {
            $in = WorkSchedule::toMinutes($s['in']);
            $out = WorkSchedule::toMinutes($s['out']);
            if ($out <= $in) {
                throw ValidationException::withMessages(["segments.{$i}.out" => 'L’heure de départ doit suivre l’heure d’arrivée.']);
            }
            if ($in < $previousOut) {
                throw ValidationException::withMessages(["segments.{$i}.in" => 'Les plages horaires se chevauchent.']);
            }
            $previousOut = $out;
        }
    }
}
