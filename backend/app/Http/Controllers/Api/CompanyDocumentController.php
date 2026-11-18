<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CompanyDocument;
use App\Models\User;
use App\Notifications\SimpleNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/** DOC-05 : règlement intérieur, chartes, notes de service, avec accusé de lecture. */
class CompanyDocumentController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $activeUsers = $user->isHr() ? User::where('is_active', true)->count() : null;

        return CompanyDocument::query()
            ->withCount('readers')
            ->with(['readers' => fn ($q) => $q->whereKey($user->id)])
            ->latest()
            ->get()
            ->map(fn (CompanyDocument $d) => [
                'id' => $d->id,
                'title' => $d->title,
                'description' => $d->description,
                'original_name' => $d->original_name,
                'mime_type' => $d->mime_type,
                'size' => $d->size,
                'requires_acknowledgment' => $d->requires_acknowledgment,
                'acknowledged_at' => $d->readers->first()?->pivot->acknowledged_at,
                'readers_count' => $user->isHr() ? $d->readers_count : null,
                'active_users_count' => $activeUsers,
                'created_at' => $d->created_at->toIso8601String(),
                'url' => "/api/v1/company-documents/{$d->id}/download",
            ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'file' => DocumentController::FILE_RULES,
            'requires_acknowledgment' => ['boolean'],
        ], ['file.max' => 'Le fichier ne doit pas dépasser 10 Mo.'], ['title' => 'titre', 'file' => 'fichier']);

        $file = $request->file('file');
        $document = CompanyDocument::create([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'file_path' => $file->store('company-documents', 'local'),
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'size' => $file->getSize(),
            'requires_acknowledgment' => $request->boolean('requires_acknowledgment', true),
            'published_by' => $request->user()->id,
        ]);

        // Tout le personnel est prévenu de la publication
        $recipients = User::where('is_active', true)->whereKeyNot($request->user()->id)->get();
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new SimpleNotification(
                'documents',
                "Nouveau document : {$document->title}",
                $document->requires_acknowledgment
                    ? 'Merci d’en prendre connaissance et de confirmer votre lecture.'
                    : 'Un nouveau document de l’entreprise est disponible.',
                '/documents',
            ));
        }

        return response()->json(['id' => $document->id], 201);
    }

    public function destroy(CompanyDocument $companyDocument)
    {
        $companyDocument->delete();

        return response()->noContent();
    }

    public function download(CompanyDocument $companyDocument)
    {
        abort_unless(Storage::disk('local')->exists($companyDocument->file_path), 404, 'Fichier introuvable.');
        $inline = str_starts_with($companyDocument->mime_type, 'image/') || $companyDocument->mime_type === 'application/pdf';

        return Storage::disk('local')->response($companyDocument->file_path, $companyDocument->original_name, [], $inline ? 'inline' : 'attachment');
    }

    public function acknowledge(Request $request, CompanyDocument $companyDocument)
    {
        $companyDocument->readers()->syncWithoutDetaching([$request->user()->id => ['acknowledged_at' => now()]]);

        return ['acknowledged_at' => now()->toIso8601String()];
    }

    /** Suivi des lectures pour les RH : qui a lu, qui n'a pas encore lu. */
    public function readers(CompanyDocument $companyDocument)
    {
        $read = $companyDocument->readers()->get(['users.id', 'users.name'])->keyBy('id');

        return User::where('is_active', true)->orderBy('name')->get(['id', 'name', 'email'])->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'acknowledged_at' => $read->get($u->id)?->pivot->acknowledged_at,
        ]);
    }
}
