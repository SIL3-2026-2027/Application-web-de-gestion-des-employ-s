<?php

namespace App\Services;

use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\PayrollRubric;
use App\Models\RecurringPayItem;
use App\Models\User;
use App\Notifications\SimpleNotification;
use App\Services\Leave\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Éléments variables de paie (PAI-01 à PAI-05). */
class PayrollService
{
    /**
     * Majorations de la convention collective générale du travail (Bénin), heures de jour :
     * 12 % de la 41e à la 48e heure de la semaine, 35 % au-delà.
     * Les heures de nuit, de dimanche et de jour férié (50 % et 100 %) se saisissent à la main.
     */
    public const OVERTIME_TIER_1_LIMIT = 8 * 60;

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly WorkingDays $workingDays,
    ) {}

    public function period(string $month): PayrollPeriod
    {
        return PayrollPeriod::firstOrCreate(['month' => $month], ['status' => 'ouverte']);
    }

    /** Salariés présents au moins un jour dans le mois (y compris entrés ou sortis en cours de mois). */
    public function employeesQuery(PayrollPeriod $period): Builder
    {
        return Employee::query()
            ->where('hire_date', '<=', $period->end()->toDateString())
            ->where(fn ($q) => $q->whereNull('exit_date')->orWhere('exit_date', '>=', $period->start()->toDateString()));
    }

    /**
     * PAI-02 : (re)calcule les éléments automatiques. Les saisies manuelles sont conservées
     * et l'emportent sur le calcul automatique de la même rubrique.
     *
     * @return array{items: int}
     */
    public function prepare(User $actor, PayrollPeriod $period): array
    {
        $this->ensureOpen($period);
        $rubrics = PayrollRubric::where('is_active', true)->get()->keyBy('code');
        $employees = $this->employeesQuery($period)->with('workSchedule')->get();
        $rows = [];

        foreach ($employees as $employee) {
            // Éléments récurrents
            foreach (RecurringPayItem::where('employee_id', $employee->id)->activeIn($period->month)->get() as $r) {
                $rows[] = $this->row($period, $employee, $r->payroll_rubric_id, null, $r->amount, 'recurrent', $r->comment);
            }

            // Heures supplémentaires validées, réparties 12 % / 35 %
            [$tier1, $tier2] = $this->overtimeSplit($employee, $period);
            if ($tier1 > 0 && $rubrics->has(PayrollRubric::OVERTIME_TIER_1)) {
                $rows[] = $this->row($period, $employee, $rubrics[PayrollRubric::OVERTIME_TIER_1]->id, $tier1, null, 'heures_sup');
            }
            if ($tier2 > 0 && $rubrics->has(PayrollRubric::OVERTIME_TIER_2)) {
                $rows[] = $this->row($period, $employee, $rubrics[PayrollRubric::OVERTIME_TIER_2]->id, $tier2, null, 'heures_sup');
            }

            // Congés approuvés : repris si une rubrique porte le code du type de congé
            foreach ($this->leaveDays($employee, $period) as $code => $days) {
                if ($rubrics->has($code) && $days > 0) {
                    $rows[] = $this->row($period, $employee, $rubrics[$code]->id, $days, null, 'conge');
                }
            }

            // Absences non justifiées constatées sur la feuille de temps
            if ($rubrics->has(PayrollRubric::UNJUSTIFIED_ABSENCE)) {
                $absences = $this->attendance->timesheet($employee, $period->start(), $period->end())['totals']['absences'];
                if ($absences > 0) {
                    $rows[] = $this->row($period, $employee, $rubrics[PayrollRubric::UNJUSTIFIED_ABSENCE]->id, $absences, null, 'absence');
                }
            }
        }

        // Une saisie manuelle remplace le calcul automatique pour ce salarié et cette rubrique
        $manual = $period->items()->where('source', 'manuel')->get(['employee_id', 'payroll_rubric_id'])
            ->map(fn ($i) => "{$i->employee_id}-{$i->payroll_rubric_id}")->flip();
        $rows = array_values(array_filter($rows, fn ($r) => ! $manual->has("{$r['employee_id']}-{$r['payroll_rubric_id']}")));

        DB::transaction(function () use ($period, $rows) {
            $period->items()->where('source', '!=', 'manuel')->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                PayrollItem::insert($chunk);
            }
            $period->update(['computed_at' => now()]);
        });

        activity('payroll')->causedBy($actor)->performedOn($period)->withProperties(['items' => count($rows)])->log('Préparation de la paie');

        return ['items' => count($rows)];
    }

    /**
     * Heures supplémentaires validées du mois, en heures, réparties par semaine civile :
     * les 8 premières heures de la semaine à 12 %, les suivantes à 35 %.
     * Une semaine à cheval sur deux mois compte en entier pour le rang, mais seules
     * les heures datées du mois sont payées ce mois-ci.
     *
     * @return array{0: float, 1: float}
     */
    public function overtimeSplit(Employee $employee, PayrollPeriod $period): array
    {
        $requests = OvertimeRequest::where('employee_id', $employee->id)
            ->where('status', 'approuve')
            ->whereBetween('date', [$period->start()->startOfWeek()->toDateString(), $period->end()->endOfWeek()->toDateString()])
            ->orderBy('date')->orderBy('id')
            ->get();

        $minutes1 = $minutes2 = 0;
        foreach ($requests->groupBy(fn ($r) => $r->date->format('o-W')) as $week) {
            $cumulated = 0;
            foreach ($week as $r) {
                $atTier1 = max(0, min($r->minutes, self::OVERTIME_TIER_1_LIMIT - $cumulated));
                $cumulated += $r->minutes;
                if ($r->date->between($period->start(), $period->end())) {
                    $minutes1 += $atTier1;
                    $minutes2 += $r->minutes - $atTier1;
                }
            }
        }

        return [round($minutes1 / 60, 2), round($minutes2 / 60, 2)];
    }

    /**
     * Jours ouvrés de congés approuvés dans le mois, par code de type de congé.
     *
     * @return array<string, float>
     */
    public function leaveDays(Employee $employee, PayrollPeriod $period): array
    {
        $start = $period->start();
        $end = $period->end();

        return LeaveRequest::where('employee_id', $employee->id)
            ->where('status', LeaveRequest::APPROVED)
            ->overlapping($start->toDateString(), $end->toDateString())
            ->with('leaveType:id,code')
            ->get()
            ->groupBy(fn (LeaveRequest $l) => $l->leaveType->code)
            ->map(fn (Collection $leaves) => $leaves->sum(function (LeaveRequest $l) use ($start, $end) {
                $from = CarbonImmutable::parse($l->start_date)->max($start);
                $to = CarbonImmutable::parse($l->end_date)->min($end);

                // Les demi-journées ne s'appliquent que si la borne du congé est dans le mois
                return $this->workingDays->count(
                    $from->toDateString(),
                    $to->toDateString(),
                    $l->start_half_day && $from->isSameDay($l->start_date),
                    $l->end_half_day && $to->isSameDay($l->end_date),
                );
            }))
            ->all();
    }

    public function close(User $actor, PayrollPeriod $period): PayrollPeriod
    {
        $this->ensureOpen($period);
        if (! $period->computed_at) {
            throw ValidationException::withMessages(['period' => 'Préparez la paie avant de clôturer le mois.']);
        }

        $period->update(['status' => 'cloturee', 'closed_at' => now(), 'closed_by' => $actor->id]);
        activity('payroll')->causedBy($actor)->performedOn($period)->log('Clôture de la paie');

        return $period;
    }

    /** Réouverture tracée, avec motif obligatoire. */
    public function reopen(User $actor, PayrollPeriod $period, string $reason): PayrollPeriod
    {
        if (! $period->isClosed()) {
            throw ValidationException::withMessages(['period' => 'Cette période est déjà ouverte.']);
        }

        $period->update(['status' => 'ouverte', 'closed_at' => null, 'closed_by' => null]);
        activity('payroll')->causedBy($actor)->performedOn($period)->withProperties(['reason' => $reason])->log('Réouverture de la paie');

        return $period;
    }

    public function ensureOpen(PayrollPeriod $period): void
    {
        if ($period->isClosed()) {
            throw ValidationException::withMessages(['period' => 'Cette période est clôturée : rouvrez-la pour la modifier.']);
        }
    }

    /**
     * PAI-05 : dépôt en masse des bulletins PDF. Le fichier est associé au salarié dont le matricule
     * figure dans son nom (ex. « EMP00004_2026-09.pdf »), puis rangé dans son coffre-fort.
     *
     * @param  list<UploadedFile>  $files
     * @return array{matched: list<array{file: string, employee: string}>, unmatched: list<string>}
     */
    public function distributePayslips(User $actor, PayrollPeriod $period, array $files, DocumentService $documents): array
    {
        $category = DocumentCategory::firstOrCreate(['code' => 'PAIE'], ['name' => 'Bulletins de paie', 'visible_to_employee' => true]);
        $employees = $this->employeesQuery($period)->get()->sortByDesc(fn ($e) => strlen($e->matricule));
        $label = Str::ucfirst($period->start()->locale('fr')->translatedFormat('F Y'));
        $result = ['matched' => [], 'unmatched' => []];

        foreach ($files as $file) {
            $name = Str::upper($file->getClientOriginalName());
            $employee = $employees->first(fn (Employee $e) => str_contains($name, Str::upper($e->matricule)));

            if (! $employee) {
                $result['unmatched'][] = $file->getClientOriginalName();

                continue;
            }

            $documents->upload($actor, $employee, $category, $file, ['title' => "Bulletin de paie — {$label}"]);
            $result['matched'][] = ['file' => $file->getClientOriginalName(), 'employee' => $employee->full_name];

            if ($employee->user?->is_active) {
                $employee->user->notify(new SimpleNotification('documents', "Votre bulletin de paie de {$label} est disponible",
                    'Retrouvez-le dans « Mes documents », rubrique Bulletins de paie.', '/documents'));
            }
        }

        return $result;
    }

    private function row(PayrollPeriod $period, Employee $employee, int $rubricId, ?float $quantity, ?float $amount, string $source, ?string $comment = null): array
    {
        return [
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'payroll_rubric_id' => $rubricId,
            'quantity' => $quantity,
            'amount' => $amount,
            'source' => $source,
            'comment' => $comment,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
