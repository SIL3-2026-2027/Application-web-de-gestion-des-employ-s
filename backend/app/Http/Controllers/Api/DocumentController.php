<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Coffre-fort de chaque employé (DOC-01, 02, 03, 06). */
class DocumentController extends Controller
{
    /** PDF, images et Word, 10 Mo maximum (DOC-02). */
    public const FILE_RULES = ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'];

    public function __construct(private readonly DocumentService $documents) {}

    public function index(Request $request, Employee $employee)
    {
        $user = $request->user();
        abort_unless($this->canSee($user, $employee), 403);

        return EmployeeDocument::query()
            ->where('employee_id', $employee->id)
            ->visibleTo($user, $employee)
            ->with(['category', 'uploader:id,name'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EmployeeDocument $d) => $this->present($d));
    }

    public function store(Request $request, Employee $employee)
    {
        $data = $request->validate([
            'document_category_id' => ['required', 'exists:document_categories,id'],
            'file' => self::FILE_RULES,
            'title' => ['nullable', 'string', 'max:150'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['file.max' => 'Le fichier ne doit pas dépasser 10 Mo.'], ['file' => 'fichier', 'document_category_id' => 'catégorie', 'expires_at' => "date d'expiration"]);

        $document = $this->documents->upload($request->user(), $employee, DocumentCategory::findOrFail($data['document_category_id']), $request->file('file'), $data);

        return response()->json($this->present($document->load(['category', 'uploader:id,name'])), 201);
    }

    public function update(Request $request, EmployeeDocument $document)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'document_category_id' => ['required', 'exists:document_categories,id'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $document->update($data);

        return $this->present($document->load(['category', 'uploader:id,name']));
    }

    public function destroy(EmployeeDocument $document)
    {
        $document->delete();

        return response()->noContent();
    }

    public function download(Request $request, EmployeeDocument $document)
    {
        $user = $request->user();
        $visible = $this->canSee($user, $document->employee)
            && EmployeeDocument::whereKey($document->id)->visibleTo($user, $document->employee)->exists();
        abort_unless($visible, 403);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404, 'Fichier introuvable.');

        // Affiché dans le navigateur pour les PDF et images, téléchargé sinon
        $inline = str_starts_with($document->mime_type, 'image/') || $document->mime_type === 'application/pdf';

        return Storage::disk('local')->response($document->file_path, $document->original_name, [], $inline ? 'inline' : 'attachment');
    }

    /** DOC-03 : génération d'une attestation pour un employé. */
    public function generate(Request $request, Employee $employee)
    {
        $data = $request->validate(['type' => ['required', Rule::in(['attestation_travail', 'attestation_salaire'])]]);
        $document = $this->documents->generate($request->user(), $employee, $data['type']);

        return response()->json($this->present($document->load(['category', 'uploader:id,name'])), 201);
    }

    /** DOC-06 / EMP-11 : pièces qui expirent (ou ont expiré) dans les N jours. */
    public function expiring(Request $request)
    {
        $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']]);
        $limit = now()->addDays($request->integer('days', 30))->toDateString();

        return EmployeeDocument::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $limit)
            ->whereHas('employee', fn ($q) => $q->where('status', '!=', 'sorti'))
            ->with(['category', 'employee:id,first_name,last_name'])
            ->orderBy('expires_at')
            ->get()
            ->map(fn (EmployeeDocument $d) => [
                ...$this->present($d),
                'employee' => ['id' => $d->employee->id, 'full_name' => $d->employee->full_name],
                'days_left' => (int) now()->startOfDay()->diffInDays($d->expires_at, false),
            ]);
    }

    // ---------- Catégories (ADM-03) ----------

    public function categories()
    {
        return DocumentCategory::withCount('documents')->orderBy('name')->get();
    }

    public function storeCategory(Request $request)
    {
        return response()->json(DocumentCategory::create($this->validateCategory($request)), 201);
    }

    public function updateCategory(Request $request, DocumentCategory $category)
    {
        $category->update($this->validateCategory($request, $category));

        return $category;
    }

    public function destroyCategory(DocumentCategory $category)
    {
        abort_if($category->documents()->exists(), 422, 'Cette catégorie contient des documents.');
        abort_if($category->code === DocumentService::GENERATED_CATEGORY, 422, 'Cette catégorie reçoit les attestations générées.');
        $category->delete();

        return response()->noContent();
    }

    private function validateCategory(Request $request, ?DocumentCategory $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:30', Rule::unique('document_categories')->ignore($category)],
            'visible_to_employee' => ['boolean'],
            'visible_to_manager' => ['boolean'],
            'has_expiry' => ['boolean'],
        ]);
    }

    private function canSee(User $user, Employee $employee): bool
    {
        // La direction n'a pas accès aux documents (matrice des droits)
        return $user->isHr() || $user->employee?->id === $employee->id || $employee->isManagedBy($user);
    }

    private function present(EmployeeDocument $d): array
    {
        return [
            'id' => $d->id,
            'title' => $d->title,
            'category' => ['id' => $d->category->id, 'name' => $d->category->name, 'has_expiry' => $d->category->has_expiry],
            'original_name' => $d->original_name,
            'mime_type' => $d->mime_type,
            'size' => $d->size,
            'expires_at' => $d->expires_at?->toDateString(),
            'source' => $d->source,
            'notes' => $d->notes,
            'uploaded_by' => $d->uploader?->name,
            'created_at' => $d->created_at->toIso8601String(),
            'url' => "/api/v1/documents/{$d->id}/download",
        ];
    }
}
