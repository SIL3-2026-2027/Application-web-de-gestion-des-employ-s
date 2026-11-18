<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentRequest;
use App\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** DOC-04 : l'employé demande une attestation, les RH la génèrent en un clic. */
class DocumentRequestController extends Controller
{
    public function __construct(private readonly DocumentService $documents) {}

    /** scope = mine (mes demandes) | all (RH : toutes) */
    public function index(Request $request)
    {
        $data = $request->validate([
            'scope' => ['nullable', Rule::in(['mine', 'all'])],
            'status' => ['nullable', Rule::in(['en_attente', 'traitee', 'refusee'])],
        ]);
        $user = $request->user();
        $all = ($data['scope'] ?? 'mine') === 'all';
        abort_if($all && ! $user->isHr(), 403);

        return DocumentRequest::query()
            ->when(! $all, fn ($q) => $q->where('employee_id', $user->employee?->id ?? 0))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->with(['employee:id,first_name,last_name,matricule', 'handler:id,name', 'document:id,title'])
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (DocumentRequest $r) => [
                'id' => $r->id,
                'type' => $r->type,
                'type_label' => DocumentRequest::TYPES[$r->type],
                'comment' => $r->comment,
                'status' => $r->status,
                'refusal_reason' => $r->refusal_reason,
                'employee' => ['id' => $r->employee->id, 'full_name' => $r->employee->full_name, 'matricule' => $r->employee->matricule],
                'document' => $r->document ? ['id' => $r->document->id, 'title' => $r->document->title, 'url' => "/api/v1/documents/{$r->document->id}/download"] : null,
                'handled_by' => $r->handler?->name,
                'handled_at' => $r->handled_at?->toIso8601String(),
                'created_at' => $r->created_at->toIso8601String(),
            ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(DocumentRequest::TYPES))],
            'comment' => ['nullable', 'string', 'max:500', 'required_if:type,autre'],
        ], ['comment.required_if' => 'Précisez le document souhaité.'], ['comment' => 'précision']);

        $employee = $request->user()->employee;
        abort_unless($employee, 422, "Votre compte n'est rattaché à aucun dossier employé.");

        $this->documents->request($employee, $data['type'], $data['comment'] ?? null);

        return response()->json(['message' => 'Demande envoyée aux ressources humaines.'], 201);
    }

    /** Génération automatique, ou dépôt d'un fichier pour « autre document ». */
    public function fulfill(Request $request, DocumentRequest $documentRequest)
    {
        $request->validate(['file' => [$documentRequest->type === 'autre' ? 'required' : 'nullable', ...array_slice(DocumentController::FILE_RULES, 1)]], [], ['file' => 'fichier']);
        $this->documents->fulfill($request->user(), $documentRequest, $request->file('file'));

        return ['message' => 'Document transmis à l’employé.'];
    }

    public function refuse(Request $request, DocumentRequest $documentRequest)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motif']);
        $this->documents->refuse($request->user(), $documentRequest, $data['reason']);

        return ['message' => 'Demande refusée.'];
    }
}
