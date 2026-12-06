<?php

namespace App\Http\Controllers;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Models\CandidatureLivreur;
use App\Services\AuditService;
use App\Services\CandidatureLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Gestion administrative des candidatures : liste paginée + transitions tracées. */
class AdminCandidatureLivreurController extends Controller
{
    // Jamais les *_path : les documents ne circulent que via document() (stream privé audité).
    private const COLUMNS = ['id', 'user_id', 'statut', 'ville', 'zone', 'photo', 'motif_rejet',
        'reviewed_at', 'reviewed_by', 'statut_precedent', 'motif_annulation', 'created_at',
        'commune_residence', 'zones_couvertes', 'vehicule_type', 'vehicule_immatriculation',
        'telephone_mobile_money', 'motif_refus', 'revu_par_uuid', 'revu_at'];

    private const DOCUMENTS = [
        'piece_recto' => 'piece_recto_path',
        'piece_verso' => 'piece_verso_path',
        'photo' => 'photo_path',
    ];

    public function __construct(
        private readonly CandidatureLivreurService $service,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = CandidatureLivreur::select(self::COLUMNS);
        if ($v = $request->string('statut')->toString()) $q->where('statut', $v);
        if ($v = $request->string('ville')->toString()) $q->where('ville', $v);
        $page = $q->latest()->paginate(20);

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(string $id): JsonResponse
    {
        $candidature = CandidatureLivreur::select(self::COLUMNS)->findOrFail($id);
        return response()->json(['data' => $candidature]);
    }

    /**
     * Stream d'un document KYC privé — admin uniquement (groupe de routes
     * EnsureAdmin), chaque consultation journalisée (sans le chemin).
     */
    public function document(Request $request, string $id, string $type): StreamedResponse
    {
        abort_unless(isset(self::DOCUMENTS[$type]), 404, 'Document introuvable.');
        $candidature = CandidatureLivreur::findOrFail($id);
        $path = $candidature->getAttribute(self::DOCUMENTS[$type])
            ?: ($type === 'photo' ? $candidature->photo : null);
        abort_if(blank($path) || ! Storage::disk('local')->exists($path), 404, 'Document introuvable.');

        $adminId = (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');
        $this->audit->record('admin.livreur.document_consulte', $adminId !== '' ? $adminId : null, $request, [
            'candidature_id' => $id,
            'document' => $type,
        ]);

        return Storage::disk('local')->download($path);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, Statut::APPROVED);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, Statut::REJECTED);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, Statut::SUSPENDED);
    }

    public function reactivate(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, Statut::APPROVED);
    }

    private function transition(Request $request, string $id, string $target): JsonResponse
    {
        // Rejet : motif_refus obligatoire (Lot 2.2) — 422 sans motif.
        $data = $request->validate([
            'motif' => $target === Statut::REJECTED
                ? ['required', 'string', 'max:500']
                : ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $adminId = (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');
        $candidature = $this->service->transition(
            CandidatureLivreur::findOrFail($id), $target, $data['motif'] ?? null, $adminId, $request
        );

        return response()->json(['data' => $candidature->only(self::COLUMNS)]);
    }

    public function historique(string $id): JsonResponse
    {
        $candidature = CandidatureLivreur::findOrFail($id);
        return response()->json(['data' => $candidature->historique()
            ->get(['id', 'candidature_id', 'statut_precedent', 'statut_nouveau', 'motif',
                'motif_annulation', 'admin_id', 'created_at'])]);
    }
}
