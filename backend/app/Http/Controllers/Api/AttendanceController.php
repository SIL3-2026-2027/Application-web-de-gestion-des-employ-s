<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\SimpleNotification;
use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/** Présences et temps de travail (PRS-01 à PRS-05). */
class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceService $attendance) {}

    // ---------- Pointage ----------

    public function me(Request $request)
    {
        $employee = $this->ownEmployee($request);
        $schedule = $employee->effectiveSchedule();

        return [
            ...$this->attendance->todayStatus($employee),
            'schedule' => $schedule ? ['name' => $schedule->name, 'late_tolerance' => $schedule->late_tolerance] : null,
            'server_time' => now()->toIso8601String(),
        ];
    }

    public function clockIn(Request $request)
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
        $this->attendance->clockIn($this->ownEmployee($request), $data['latitude'] ?? null, $data['longitude'] ?? null);

        return $this->me($request);
    }

    public function clockOut(Request $request)
    {
        $this->attendance->clockOut($this->ownEmployee($request));

        return $this->me($request);
    }

    // ---------- Feuille de temps et équipe ----------

    public function timesheet(Request $request)
    {
        $data = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $employee = isset($data['employee_id']) ? Employee::findOrFail($data['employee_id']) : $this->ownEmployee($request);
        $this->authorize('view', $employee);

        $from = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01')->startOfDay();

        return $this->attendance->timesheet($employee, $from, $from->endOfMonth()->startOfDay());
    }

    /** Présences du jour pour l'équipe (manager) ou toute l'entreprise (RH, direction). */
    public function team(Request $request)
    {
        $data = $request->validate(['department_id' => ['nullable', 'integer']]);

        return Employee::query()
            ->visibleTo($request->user())
            ->where('status', '!=', 'sorti')
            ->when($data['department_id'] ?? null, fn ($q, $v) => $q->where('department_id', $v))
            ->with(['workSchedule', 'position:id,title'])
            ->orderBy('last_name')
            ->get()
            ->map(fn (Employee $e) => [
                'employee' => ['id' => $e->id, 'full_name' => $e->full_name, 'position' => $e->position?->title],
                ...collect($this->attendance->todayStatus($e))->only(['status', 'segments', 'worked', 'planned', 'planned_start', 'late', 'leave'])->all(),
            ]);
    }

    // ---------- Heures supplémentaires (PRS-04) ----------

    public function overtimeIndex(Request $request)
    {
        return $this->requestsQuery($request, OvertimeRequest::query())->get()->map(fn (OvertimeRequest $o) => [
            ...$this->presentRequest($request, $o),
            'minutes' => $o->minutes,
        ]);
    }

    public function overtimeStore(Request $request)
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'minutes' => ['required', 'integer', 'min:15', 'max:720'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['minutes' => 'durée', 'reason' => 'motif']);

        $employee = $this->ownEmployee($request);
        $overtime = OvertimeRequest::create([...$data, 'employee_id' => $employee->id]);
        $hours = intdiv($data['minutes'], 60).' h '.str_pad((string) ($data['minutes'] % 60), 2, '0', STR_PAD_LEFT);
        $this->notifyApprovers($employee, "Heures supplémentaires à valider — {$employee->full_name}",
            "{$employee->full_name} déclare {$hours} le ".CarbonImmutable::parse($data['date'])->format('d/m/Y')." : {$data['reason']}");

        return response()->json(['id' => $overtime->id], 201);
    }

    public function overtimeDecide(Request $request, OvertimeRequest $overtime)
    {
        $data = $this->decide($request, $overtime);
        $overtime->update($data);
        $this->notifyEmployee($overtime->employee, 'approuve' === $data['status'] ? 'Heures supplémentaires validées' : 'Heures supplémentaires refusées',
            'Votre déclaration du '.$overtime->date->format('d/m/Y').($data['refusal_reason'] ? " est refusée : {$data['refusal_reason']}" : ' est validée.'));

        return ['status' => $overtime->status];
    }

    // ---------- Corrections de pointage (PRS-05) ----------

    public function correctionIndex(Request $request)
    {
        return $this->requestsQuery($request, AttendanceCorrection::query())->get()->map(fn (AttendanceCorrection $c) => [
            ...$this->presentRequest($request, $c),
            'segments' => $c->segments,
        ]);
    }

    public function correctionStore(Request $request)
    {
        $data = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'segments' => ['required', 'array', 'min:1', 'max:6'],
            'segments.*.in' => ['required', 'date_format:H:i'],
            'segments.*.out' => ['required', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['reason' => 'motif', 'segments.*.in' => 'heure d’arrivée', 'segments.*.out' => 'heure de départ']);

        $user = $request->user();
        $employee = isset($data['employee_id']) ? Employee::findOrFail($data['employee_id']) : $this->ownEmployee($request);
        abort_if($employee->id !== $user->employee?->id && ! $user->isHr(), 403);

        $correction = $this->attendance->requestCorrection($user, $employee, $data['date'], $data['segments'], $data['reason']);

        if ($correction->status === 'en_attente') {
            $this->notifyApprovers($employee, "Correction de pointage à valider — {$employee->full_name}",
                "{$employee->full_name} demande une correction du ".$correction->date->format('d/m/Y')." : {$data['reason']}");
        }

        return response()->json(['id' => $correction->id, 'status' => $correction->status], 201);
    }

    public function correctionDecide(Request $request, AttendanceCorrection $correction)
    {
        $data = $this->decide($request, $correction);
        $this->attendance->decideCorrection($request->user(), $correction, $data['status'] === 'approuve', $data['refusal_reason']);
        $this->notifyEmployee($correction->employee, $data['status'] === 'approuve' ? 'Correction de pointage validée' : 'Correction de pointage refusée',
            'Votre demande du '.$correction->date->format('d/m/Y').($data['refusal_reason'] ? " est refusée : {$data['refusal_reason']}" : ' est appliquée.'));

        return ['status' => $correction->status];
    }

    // ---------- Horaires (PRS-02) ----------

    public function schedules()
    {
        return WorkSchedule::withCount('employees')->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn (WorkSchedule $s) => [...$s->toArray(), 'weekly_minutes' => $s->weeklyMinutes()]);
    }

    public function storeSchedule(Request $request)
    {
        return response()->json($this->saveSchedule($request, new WorkSchedule), 201);
    }

    public function updateSchedule(Request $request, WorkSchedule $schedule)
    {
        return $this->saveSchedule($request, $schedule);
    }

    public function destroySchedule(WorkSchedule $schedule)
    {
        abort_if($schedule->is_default, 422, 'Désignez un autre horaire par défaut avant de supprimer celui-ci.');
        $schedule->delete(); // les employés concernés repassent sur l'horaire par défaut

        return response()->noContent();
    }

    private function saveSchedule(Request $request, WorkSchedule $schedule): WorkSchedule
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'days' => ['required', 'array', 'min:1'],
            'days.*.start' => ['required', 'date_format:H:i'],
            'days.*.end' => ['required', 'date_format:H:i'],
            'days.*.break' => ['nullable', 'integer', 'min:0', 'max:240'],
            'late_tolerance' => ['required', 'integer', 'min:0', 'max:120'],
            'is_default' => ['boolean'],
        ], ['days.required' => 'Cochez au moins un jour travaillé.'], ['name' => 'nom']);

        foreach ($data['days'] as $day => $hours) {
            if (WorkSchedule::toMinutes($hours['end']) <= WorkSchedule::toMinutes($hours['start'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(["days.{$day}.end" => 'La fin doit suivre le début ('.(WorkSchedule::DAY_NAMES[$day] ?? $day).').']);
            }
        }

        $days = collect($data['days'])->filter(fn ($_, $k) => in_array((int) $k, range(1, 7), true))
            ->map(fn ($d) => ['start' => $d['start'], 'end' => $d['end'], 'break' => (int) ($d['break'] ?? 0)])->all();

        $schedule->fill([...$data, 'days' => $days])->save();
        if ($schedule->is_default) {
            WorkSchedule::whereKeyNot($schedule->id)->update(['is_default' => false]);
        }

        return $schedule;
    }

    // ---------- Outils ----------

    private function ownEmployee(Request $request): Employee
    {
        $employee = $request->user()->employee;
        abort_unless($employee, 422, "Votre compte n'est rattaché à aucun dossier employé.");

        return $employee;
    }

    /** scope = mine | to_approve | all ; status facultatif. */
    private function requestsQuery(Request $request, $query)
    {
        $data = $request->validate([
            'scope' => ['nullable', Rule::in(['mine', 'to_approve', 'all'])],
            'status' => ['nullable', Rule::in(['en_attente', 'approuve', 'refuse'])],
        ]);
        $user = $request->user();
        $ownId = $user->employee?->id ?? 0;

        match ($data['scope'] ?? 'mine') {
            'mine' => $query->where('employee_id', $ownId),
            'to_approve' => $query->where('status', 'en_attente')->where('employee_id', '!=', $ownId)
                ->when(! $user->isHr(), fn ($q) => $q->whereIn('employee_id', Employee::where('manager_id', $ownId)->select('id'))),
            'all' => $query->whereIn('employee_id', Employee::query()->visibleTo($user)->select('id')),
        };

        return $query->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->with(['employee:id,first_name,last_name,manager_id', 'decider:id,name'])
            ->latest('date')->latest('id')->limit(200);
    }

    private function presentRequest(Request $request, Model $r): array
    {
        return [
            'id' => $r->id,
            'employee' => ['id' => $r->employee->id, 'full_name' => $r->employee->full_name],
            'date' => $r->date->toDateString(),
            'reason' => $r->reason,
            'status' => $r->status,
            'refusal_reason' => $r->refusal_reason,
            'decided_by' => $r->decider?->name,
            'created_at' => $r->created_at->toIso8601String(),
            'can_decide' => $r->status === 'en_attente' && $this->canDecide($request->user(), $r->employee),
        ];
    }

    /** Le manager direct ou les RH ; jamais pour soi-même. */
    private function canDecide(User $user, Employee $employee): bool
    {
        return $user->employee?->id !== $employee->id && ($user->isHr() || $employee->isManagedBy($user));
    }

    private function decide(Request $request, Model $r): array
    {
        abort_unless($r->status === 'en_attente' && $this->canDecide($request->user(), $r->employee), 403);
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'reason' => ['required_if:approve,false', 'nullable', 'string', 'max:255'],
        ], ['reason.required_if' => 'Indiquez le motif du refus.']);

        return [
            'status' => $data['approve'] ? 'approuve' : 'refuse',
            'refusal_reason' => $data['approve'] ? null : $data['reason'],
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
        ];
    }

    private function notifyApprovers(Employee $employee, string $title, string $message): void
    {
        $manager = $employee->manager?->user;
        $recipients = $manager?->is_active ? collect([$manager]) : User::hrRecipients();
        $recipients = $recipients->reject(fn (User $u) => $u->id === $employee->user_id);
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new SimpleNotification('attendance', $title, $message, '/presences'));
        }
    }

    private function notifyEmployee(Employee $employee, string $title, string $message): void
    {
        if ($employee->user?->is_active) {
            $employee->user->notify(new SimpleNotification('attendance', $title, $message, '/pointage'));
        }
    }
}
