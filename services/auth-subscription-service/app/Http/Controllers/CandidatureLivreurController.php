<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCandidatureRequest;
use App\Services\CandidatureLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Espace candidat : consultation de sa propre candidature et dépôt idempotent. */
class CandidatureLivreurController extends Controller
{
    private const COLUMNS = ['id', 'user_id', 'statut', 'ville', 'zone', 'photo', 'motif_rejet',
        'reviewed_at', 'statut_precedent', 'motif_annulation', 'created_at'];

    public function __construct(private readonly CandidatureLivreurService $service) {}

    private function userId(Request $request): string
    {
        // Priorité au compte authentifié : un X-User-Id client falsifié est ignoré
        // dès que la requête porte un jeton valide (le gateway écrase aussi ces headers).
        return (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');
    }

    public function show(Request $request): JsonResponse
    {
        $candidature = $this->service->forUser($this->userId($request));
        abort_unless($candidature !== null, 404, 'Aucune candidature.');

        return response()->json(['data' => $candidature->only(self::COLUMNS)]);
    }

    public function store(StoreCandidatureRequest $request): JsonResponse
    {
        $candidature = $this->service->create($this->userId($request), $request->validated());

        return response()->json(['data' => $candidature->only(self::COLUMNS)], 201);
    }
}
