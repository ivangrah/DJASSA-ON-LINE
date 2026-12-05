<?php

namespace App\Http\Controllers;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Models\CandidatureLivreur;
use App\Services\CandidatureLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Gestion administrative des candidatures : liste paginée + transitions tracées. */
class AdminCandidatureLivreurController extends Controller
{
    private const COLUMNS = ['id', 'user_id', 'statut', 'ville', 'zone', 'photo', 'motif_rejet',
        'reviewed_at', 'reviewed_by', 'statut_precedent', 'motif_annulation', 'created_at'];

    public function __construct(private readonly CandidatureLivreurService $service) {}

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
        $data = $request->validate([
            'motif' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $adminId = (string) $request->header('X-User-Id', '') ?: (string) ($request->user()?->id ?? '');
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
