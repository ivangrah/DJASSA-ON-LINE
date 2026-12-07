<?php

namespace App\Http\Controllers;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Http\Requests\StoreCandidatureRequest;
use App\Models\CandidatureLivreur;
use App\Services\CandidatureLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Espace candidat : consultation de sa propre candidature et dépôt KYC
 * (multipart, documents sur le disque privé « local » — seuls les chemins
 * sont en base, jamais exposés ; téléchargement admin audité uniquement).
 * Une seule candidature active à la fois (index unique partiel existant) :
 * dépôt complet sur une pending déjà documentée → 422
 * candidature_active_existante ; une pending legacy sans documents
 * (inscription « souhaite devenir livreur ») est complétée sur place.
 */
class CandidatureLivreurController extends Controller
{
    private const COLUMNS = ['id', 'user_id', 'statut', 'ville', 'zone', 'photo', 'motif_rejet',
        'reviewed_at', 'statut_precedent', 'motif_annulation', 'created_at',
        'commune_residence', 'zones_couvertes', 'vehicule_type', 'vehicule_immatriculation',
        'telephone_mobile_money', 'motif_refus', 'revu_at'];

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
        $userId = $this->userId($request);
        $data = $request->validated();

        $existante = $this->service->forUser($userId);
        $active = $existante !== null && in_array($existante->statut, Statut::ACTIFS, true) ? $existante : null;
        // forUser() ne sélectionne jamais les *_path : présence du document lue séparément.
        $rectoPresent = $active !== null && CandidatureLivreur::query()
            ->whereKey($active->id)->whereNotNull('piece_recto_path')->exists();
        $completable = $active !== null
            && $active->statut === Statut::PENDING
            && ! $rectoPresent;
        if ($active !== null && ! $completable) {
            return response()->json([
                'message' => 'Une candidature livreur active existe déjà pour ce compte.',
                'code' => 'candidature_active_existante',
            ], 422);
        }

        $paths = [];
        try {
            foreach (['piece_recto', 'piece_verso', 'photo'] as $champ) {
                $fichier = $request->file($champ);
                // Extension dérivée du MIME deviné serveur, jamais du nom client (P2).
                $extension = strtolower($fichier->extension() ?: 'dat');
                $paths[$champ.'_path'] = $fichier->storeAs(
                    'candidatures/'.$userId,
                    (string) Str::uuid().'.'.$extension,
                    'local'
                );
            }
            $payload = array_merge(
                array_diff_key($data, array_flip(['piece_recto', 'piece_verso', 'photo'])),
                $paths
            );
            if (array_key_exists('telephone_mobile_money', $payload)) {
                $payload['telephone_mobile_money'] = $payload['telephone_mobile_money'] !== null
                    ? \App\Rules\TelephoneIvoirien::normaliser($payload['telephone_mobile_money']) : null;
            }
            $candidature = $completable
                ? $this->service->completeCandidature($active, $payload)
                : $this->service->create($userId, $payload);
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return response()->json(['data' => $candidature->only(self::COLUMNS)
            ?: $candidature->refresh()->only(self::COLUMNS)], 201);
    }
}
