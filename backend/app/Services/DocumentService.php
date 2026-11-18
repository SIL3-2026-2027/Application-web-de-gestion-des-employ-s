<?php

namespace App\Services;

use App\Models\DocumentCategory;
use App\Models\DocumentRequest;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Notifications\SimpleNotification;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Coffre-fort des employés (DOC-01 à 04, 06). Fichiers sur le disque privé, jamais servis directement. */
class DocumentService
{
    /** Catégorie où sont rangées les attestations générées. */
    public const GENERATED_CATEGORY = 'ATTESTATION';

    public function upload(User $actor, Employee $employee, DocumentCategory $category, UploadedFile $file, array $data): EmployeeDocument
    {
        return $employee->documents()->create([
            'document_category_id' => $category->id,
            'title' => $data['title'] ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'file_path' => $file->store("documents/{$employee->id}", 'local'),
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'size' => $file->getSize(),
            'expires_at' => $category->has_expiry ? ($data['expires_at'] ?? null) : null,
            'notes' => $data['notes'] ?? null,
            'source' => 'depot',
            'uploaded_by' => $actor->id,
        ]);
    }

    /** DOC-03 : attestation générée en PDF et rangée dans le coffre-fort de l'employé. */
    public function generate(User $actor, Employee $employee, string $type): EmployeeDocument
    {
        if (! in_array($type, ['attestation_travail', 'attestation_salaire'], true)) {
            throw ValidationException::withMessages(['type' => 'Ce document ne peut pas être généré automatiquement : déposez-le.']);
        }
        if ($employee->status === 'sorti') {
            throw ValidationException::withMessages(['type' => 'Pour un ancien salarié, utilisez le certificat de travail (onglet Contrats).']);
        }

        $contract = $employee->currentContract()->with(['amendments.position', 'position'])->first();
        if ($type === 'attestation_salaire' && ! $contract) {
            throw ValidationException::withMessages(['type' => 'Aucun contrat en cours : impossible d’indiquer la rémunération.']);
        }

        $employee->loadMissing(['position', 'site']);
        $terms = $contract?->termsAt();
        $pdf = Pdf::loadView("pdf.{$type}", [
            'employee' => $employee,
            'contract' => $contract,
            'terms' => $terms,
            'company' => config('company'),
        ])->setOption('isFontSubsettingEnabled', true)->output();

        $label = DocumentRequest::TYPES[$type];
        $path = "documents/{$employee->id}/".Str::slug($label).'-'.now()->format('Ymd-His').'.pdf';
        Storage::disk('local')->put($path, $pdf);

        return $employee->documents()->create([
            'document_category_id' => $this->generatedCategory()->id,
            'title' => $label.' du '.now()->format('d/m/Y'),
            'file_path' => $path,
            'original_name' => basename($path),
            'mime_type' => 'application/pdf',
            'size' => strlen($pdf),
            'source' => 'genere',
            'uploaded_by' => $actor->id,
        ]);
    }

    /** DOC-04 : demande d'attestation déposée par l'employé ; les RH sont prévenus. */
    public function request(Employee $employee, string $type, ?string $comment): DocumentRequest
    {
        $pending = DocumentRequest::where('employee_id', $employee->id)->where('type', $type)->where('status', 'en_attente')->exists();
        if ($pending && $type !== 'autre') {
            throw ValidationException::withMessages(['type' => 'Vous avez déjà une demande en cours pour ce document.']);
        }

        $request = DocumentRequest::create(['employee_id' => $employee->id, 'type' => $type, 'comment' => $comment]);

        $recipients = User::hrRecipients()->reject(fn (User $u) => $u->id === $employee->user_id);
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new SimpleNotification(
                'documents',
                "Demande de document — {$employee->full_name}",
                "{$employee->full_name} demande : ".DocumentRequest::TYPES[$type].($comment ? " (« {$comment} »)" : '').'.',
                '/documents/administration',
            ));
        }

        return $request;
    }

    /** Les RH répondent : document généré, déposé, ou refus motivé. L'employé est prévenu. */
    public function fulfill(User $actor, DocumentRequest $request, ?UploadedFile $file = null): DocumentRequest
    {
        $this->ensurePending($request);

        DB::transaction(function () use ($actor, $request, $file) {
            $document = $file
                ? $this->upload($actor, $request->employee, $this->generatedCategory(), $file, ['title' => DocumentRequest::TYPES[$request->type]])
                : $this->generate($actor, $request->employee, $request->type);

            $request->update(['status' => 'traitee', 'employee_document_id' => $document->id, 'handled_by' => $actor->id, 'handled_at' => now()]);
        });

        $this->notifyEmployee($request, 'Votre document est disponible', DocumentRequest::TYPES[$request->type].' est disponible dans « Mes documents ».');

        return $request;
    }

    public function refuse(User $actor, DocumentRequest $request, string $reason): DocumentRequest
    {
        $this->ensurePending($request);
        $request->update(['status' => 'refusee', 'refusal_reason' => $reason, 'handled_by' => $actor->id, 'handled_at' => now()]);
        $this->notifyEmployee($request, 'Votre demande de document est refusée', DocumentRequest::TYPES[$request->type]." : {$reason}");

        return $request;
    }

    private function ensurePending(DocumentRequest $request): void
    {
        if ($request->status !== 'en_attente') {
            throw ValidationException::withMessages(['status' => 'Cette demande a déjà été traitée.']);
        }
    }

    private function notifyEmployee(DocumentRequest $request, string $title, string $message): void
    {
        $user = $request->employee->user;
        if ($user?->is_active) {
            $user->notify(new SimpleNotification('documents', $title, $message, '/documents'));
        }
    }

    private function generatedCategory(): DocumentCategory
    {
        return DocumentCategory::firstOrCreate(
            ['code' => self::GENERATED_CATEGORY],
            ['name' => 'Attestations', 'visible_to_employee' => true, 'visible_to_manager' => false],
        );
    }
}
