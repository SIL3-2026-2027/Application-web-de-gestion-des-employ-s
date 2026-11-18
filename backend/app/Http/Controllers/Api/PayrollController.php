<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\PayrollRubric;
use App\Models\RecurringPayItem;
use App\Services\DocumentService;
use App\Services\PayrollService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/** Paie (PAI-01 à PAI-05) — réservé aux RH et à l'administrateur (middleware de route). */
class PayrollController extends Controller
{
    public function __construct(private readonly PayrollService $payroll) {}

    public function periods()
    {
        return PayrollPeriod::withCount('items')->with('closer:id,name')->orderByDesc('month')->limit(24)->get()
            ->map(fn (PayrollPeriod $p) => [
                'month' => $p->month,
                'status' => $p->status,
                'items_count' => $p->items_count,
                'computed_at' => $p->computed_at?->toIso8601String(),
                'closed_at' => $p->closed_at?->toIso8601String(),
                'closed_by' => $p->closer?->name,
            ]);
    }

    /** Détail du mois : un bloc par salarié avec ses éléments. */
    public function show(string $month)
    {
        $period = $this->payroll->period($month);
        $items = $period->items()->with('rubric')->get()->groupBy('employee_id');
        $employees = $this->payroll->employeesQuery($period)
            ->with(['department:id,name', 'currentContract.amendments'])
            ->orderBy('last_name')->orderBy('first_name')
            ->get();

        return [
            'month' => $period->month,
            'status' => $period->status,
            'computed_at' => $period->computed_at?->toIso8601String(),
            'closed_at' => $period->closed_at?->toIso8601String(),
            'closed_by' => $period->closer?->name,
            'employees' => $employees->map(function (Employee $e) use ($items, $period) {
                $terms = $e->currentContract?->termsAt($period->end());

                return [
                    'id' => $e->id,
                    'matricule' => $e->matricule,
                    'full_name' => $e->full_name,
                    'department' => $e->department?->name,
                    'contract_type' => $e->currentContract?->type,
                    'monthly_salary' => $terms ? (float) $terms['base_salary'] : null,
                    'entry' => $e->hire_date->format('Y-m') === $period->month ? $e->hire_date->toDateString() : null,
                    'exit' => $e->exit_date?->format('Y-m') === $period->month ? $e->exit_date->toDateString() : null,
                    'items' => ($items[$e->id] ?? collect())->map(fn (PayrollItem $i) => $this->presentItem($i))->values(),
                ];
            })->values(),
        ];
    }

    public function prepare(Request $request, string $month)
    {
        return $this->payroll->prepare($request->user(), $this->payroll->period($month));
    }

    public function storeItem(Request $request, string $month)
    {
        $period = $this->payroll->period($month);
        $this->payroll->ensureOpen($period);
        $data = $this->validateItem($request);

        $item = $period->items()->create([...$data, 'source' => 'manuel', 'created_by' => $request->user()->id]);

        return response()->json($this->presentItem($item->load('rubric')), 201);
    }

    public function updateItem(Request $request, PayrollItem $item)
    {
        $this->payroll->ensureOpen($item->period);
        // Un élément automatique modifié devient une saisie manuelle (il ne sera plus écrasé)
        $item->update([...$this->validateItem($request, $item), 'source' => 'manuel']);

        return $this->presentItem($item->load('rubric'));
    }

    public function destroyItem(PayrollItem $item)
    {
        $this->payroll->ensureOpen($item->period);
        $item->delete();

        return response()->noContent();
    }

    public function close(Request $request, string $month)
    {
        $this->payroll->close($request->user(), $this->payroll->period($month));

        return $this->show($month);
    }

    public function reopen(Request $request, string $month)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motif']);
        $this->payroll->reopen($request->user(), $this->payroll->period($month), $data['reason']);

        return $this->show($month);
    }

    /**
     * PAI-04 : export pour le logiciel de paie.
     * - lignes : une ligne par élément (format d'import habituel des logiciels de paie)
     * - tableau : une ligne par salarié, une colonne par rubrique (contrôle visuel)
     */
    public function export(Request $request, string $month)
    {
        $data = $request->validate([
            'format' => ['required', Rule::in(['csv', 'xlsx'])],
            'layout' => ['required', Rule::in(['lignes', 'tableau'])],
        ]);
        $period = $this->payroll->period($month);
        $items = $period->items()->with(['rubric', 'employee'])->get()
            ->sortBy(fn (PayrollItem $i) => [$i->employee->last_name, $i->employee->first_name, $i->rubric->code])->values();

        [$headers, $rows] = $data['layout'] === 'lignes' ? $this->linesLayout($period, $items) : $this->tableLayout($items);

        activity('payroll')->causedBy($request->user())->performedOn($period)->withProperties($data)->log('Export de la paie');

        return $this->spreadsheet($data['format'], "paie-{$month}-{$data['layout']}", $headers, $rows);
    }

    public function payslips(Request $request, string $month, DocumentService $documents)
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:500'],
            'files.*' => ['file', 'mimes:pdf', 'max:5120'],
        ], ['files.*.mimes' => 'Les bulletins doivent être au format PDF.'], ['files' => 'bulletins']);

        return $this->payroll->distributePayslips($request->user(), $this->payroll->period($month), $request->file('files'), $documents);
    }

    // ---------- Rubriques ----------

    public function rubrics()
    {
        return PayrollRubric::withCount('items')->orderBy('kind')->orderBy('label')->get();
    }

    public function storeRubric(Request $request)
    {
        return response()->json(PayrollRubric::create($this->validateRubric($request)), 201);
    }

    public function updateRubric(Request $request, PayrollRubric $rubric)
    {
        $rubric->update($this->validateRubric($request, $rubric));

        return $rubric;
    }

    public function destroyRubric(PayrollRubric $rubric)
    {
        abort_if($rubric->items()->exists() || $rubric->recurringItems()->exists(), 422, 'Cette rubrique est utilisée : désactivez-la plutôt.');
        $rubric->delete();

        return response()->noContent();
    }

    private function validateRubric(Request $request, ?PayrollRubric $rubric = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_]+$/', Rule::unique('payroll_rubrics')->ignore($rubric)],
            'label' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in(['gain', 'retenue', 'information'])],
            'unit' => ['required', Rule::in(['montant', 'heures', 'jours'])],
            'export_code' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ], ['code.regex' => 'Le code ne contient que des majuscules, chiffres et « _ ».'], ['label' => 'libellé', 'export_code' => "code d'export"]);
    }

    // ---------- Éléments récurrents ----------

    public function recurring(Request $request)
    {
        $request->validate(['employee_id' => ['nullable', 'integer']]);

        return RecurringPayItem::query()
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->with(['rubric:id,code,label,unit', 'employee:id,first_name,last_name,matricule'])
            ->orderByDesc('start_month')
            ->get()
            ->map(fn (RecurringPayItem $r) => [
                'id' => $r->id,
                'employee' => ['id' => $r->employee->id, 'full_name' => $r->employee->full_name, 'matricule' => $r->employee->matricule],
                'rubric' => $r->rubric,
                'amount' => $r->amount,
                'start_month' => $r->start_month,
                'end_month' => $r->end_month,
                'comment' => $r->comment,
            ]);
    }

    public function storeRecurring(Request $request)
    {
        return response()->json(RecurringPayItem::create($this->validateRecurring($request)), 201);
    }

    public function updateRecurring(Request $request, RecurringPayItem $recurring)
    {
        $recurring->update($this->validateRecurring($request));

        return $recurring;
    }

    public function destroyRecurring(RecurringPayItem $recurring)
    {
        $recurring->delete();

        return response()->noContent();
    }

    private function validateRecurring(Request $request): array
    {
        return $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'payroll_rubric_id' => ['required', Rule::exists('payroll_rubrics', 'id')->where('unit', 'montant')],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:100000'],
            'start_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['nullable', 'date_format:Y-m', 'after_or_equal:start_month'],
            'comment' => ['nullable', 'string', 'max:255'],
        ], [], ['payroll_rubric_id' => 'rubrique', 'amount' => 'montant', 'start_month' => 'mois de début', 'end_month' => 'mois de fin']);
    }

    // ---------- Outils ----------

    private function validateItem(Request $request, ?PayrollItem $item = null): array
    {
        $data = $request->validate([
            'employee_id' => [$item ? 'prohibited' : 'required', 'exists:employees,id'],
            'payroll_rubric_id' => ['required', Rule::exists('payroll_rubrics', 'id')->where('is_active', true)],
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'comment' => ['nullable', 'string', 'max:255'],
        ], [], ['payroll_rubric_id' => 'rubrique', 'quantity' => 'quantité', 'amount' => 'montant']);

        // Une rubrique en montant attend un montant, une rubrique en heures ou jours une quantité
        $rubric = PayrollRubric::find($data['payroll_rubric_id']);
        $field = $rubric->unit === 'montant' ? 'amount' : 'quantity';
        if (empty($data[$field])) {
            throw \Illuminate\Validation\ValidationException::withMessages([$field => $rubric->unit === 'montant' ? 'Indiquez un montant.' : "Indiquez le nombre d'{$rubric->unit}."]);
        }

        return $data;
    }

    private function presentItem(PayrollItem $i): array
    {
        return [
            'id' => $i->id,
            'employee_id' => $i->employee_id,
            'rubric' => ['id' => $i->rubric->id, 'code' => $i->rubric->code, 'label' => $i->rubric->label, 'kind' => $i->rubric->kind, 'unit' => $i->rubric->unit],
            'quantity' => $i->quantity,
            'amount' => $i->amount,
            'source' => $i->source,
            'comment' => $i->comment,
        ];
    }

    private function linesLayout(PayrollPeriod $period, Collection $items): array
    {
        $headers = ['Matricule', 'Nom', 'Prénom', 'Période', 'Code rubrique', 'Libellé', 'Type', 'Quantité', 'Unité', 'Montant', 'Origine', 'Commentaire'];
        $rows = $items->map(fn (PayrollItem $i) => [
            $i->employee->matricule,
            $i->employee->last_name,
            $i->employee->first_name,
            $period->month,
            $i->rubric->export_code ?: $i->rubric->code,
            $i->rubric->label,
            $i->rubric->kind,
            $i->quantity,
            $i->rubric->unit === 'montant' ? '' : $i->rubric->unit,
            $i->amount,
            $i->source,
            $i->comment,
        ]);

        return [$headers, $rows];
    }

    private function tableLayout(Collection $items): array
    {
        $rubrics = $items->pluck('rubric')->unique('id')->sortBy('code')->values();
        $headers = ['Matricule', 'Nom', 'Prénom', ...$rubrics->map(fn ($r) => $r->label.($r->unit === 'montant' ? ' ('.config('hr.currency').')' : " ({$r->unit})"))];

        $rows = $items->groupBy('employee_id')->map(function (Collection $employeeItems) use ($rubrics) {
            $e = $employeeItems->first()->employee;

            return [$e->matricule, $e->last_name, $e->first_name, ...$rubrics->map(function ($r) use ($employeeItems) {
                $mine = $employeeItems->where('payroll_rubric_id', $r->id);

                return $mine->isEmpty() ? null : round($mine->sum($r->unit === 'montant' ? 'amount' : 'quantity'), 2);
            })];
        })->values();

        return [$headers, $rows];
    }

    private function spreadsheet(string $format, string $filename, array $headers, Collection $rows)
    {
        $path = tempnam(sys_get_temp_dir(), 'paie').'.'.$format;

        if ($format === 'csv') {
            $options = new CsvOptions;
            $options->FIELD_DELIMITER = ';';
            $writer = new CsvWriter($options);
        } else {
            $writer = new XlsxWriter;
        }
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headers, (new Style)->setFontBold()));
        foreach ($rows as $values) {
            // CSV « à la française » : virgule décimale, lisible par Excel en français et les logiciels de paie
            $writer->addRow(Row::fromValues(array_map(
                fn ($v) => $v === null ? '' : ($format === 'csv' && is_float($v) ? str_replace('.', ',', (string) $v) : $v),
                $values,
            )));
        }
        $writer->close();

        return response()->download($path, "{$filename}.{$format}")->deleteFileAfterSend();
    }
}
