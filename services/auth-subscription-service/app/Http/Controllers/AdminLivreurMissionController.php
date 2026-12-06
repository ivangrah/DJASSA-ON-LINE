<?php

namespace App\Http\Controllers;

use App\Models\Livraison;
use App\Models\User;
use App\Services\AuditService;
use App\Services\MissionLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Espace admin livreur : création/attribution de missions après vérification signée escrow (FR-56).
 * Attribution automatique par le système (décision 2026-12-06) : `livreur_id`
 * absent = moteur auto ; présent = override manuel journalisé (exception).
 */
class AdminLivreurMissionController extends Controller
{
    public function __construct(
        private readonly MissionLivreurService $missions,
        private readonly AuditService $audit,
    ) {}

    /**
     * POST /api/v1/admin/livreur/missions — body {transaction_ref, livreur_id?, communes?}.
     * Sans livreur_id : attribution automatique (201 assignée, 202 ligne
     * en_attente persistée si aucun éligible — Lot 2.3).
     * Avec livreur_id : override manuel aux mêmes gates, audité admin.*.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'transaction_ref' => ['required', 'string'],
            'livreur_id' => ['nullable', 'string'],
            'commune_enlevement' => ['nullable', 'string', 'max:80'],
            'commune_destination' => ['nullable', 'string', 'max:80'],
        ]);
        $adminId = (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');

        try {
            if (empty($data['livreur_id'])) {
                $mission = $this->missions->creerAutomatique(
                    $data['transaction_ref'],
                    $data['commune_enlevement'] ?? null,
                    $data['commune_destination'] ?? null
                );
                if ($mission->statut === Livraison::STATUT_EN_ATTENTE) {
                    return response()->json(['data' => $this->reponse($mission, 'automatique')], 202);
                }

                return response()->json(['data' => $this->reponse($mission, 'automatique')], 201);
            }

            $mission = $this->missions->attribuer(
                $data['transaction_ref'], $data['livreur_id'],
                $data['commune_enlevement'] ?? null, $data['commune_destination'] ?? null
            );
            $this->audit->record('admin.mission.attribution_manuelle', $adminId !== '' ? $adminId : null, $request, [
                'transaction_ref' => $data['transaction_ref'],
                'livreur_id' => $data['livreur_id'],
                'mission_id' => $mission->id,
            ]);
        } catch (ConflictHttpException) {
            return response()->json(['message' => 'Transaction escrow déjà attribuée, livreur non éligible ou attribution conflictuelle.'], 409);
        } catch (NotFoundHttpException) {
            return response()->json(['message' => 'Transaction escrow ou livreur introuvable.'], 404);
        } catch (RuntimeException) {
            return response()->json(['message' => 'Service escrow indisponible.'], 503);
        }

        return response()->json(['data' => $this->reponse($mission, 'manuelle')], 201);
    }

    /**
     * POST /api/v1/admin/livreur/missions/{id}/assigner — override sur une
     * mission EXISTANTE en proposee uniquement (mêmes gates que
     * l'attribution, snapshot recalculé) ; mission acceptée/démarrée/
     * en cours/terminale → 409. Audité admin.*.
     */
    public function assigner(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'livreur_id' => ['required', 'string'],
        ]);
        $adminId = (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');

        try {
            $mission = $this->missions->reassignerManuellement($id, $data['livreur_id']);
        } catch (NotFoundHttpException) {
            return response()->json(['message' => 'Mission ou livreur introuvable.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
        $this->audit->record('admin.mission.assignation_manuelle', $adminId !== '' ? $adminId : null, $request, [
            'mission_id' => $mission->id,
            'livreur_id' => $data['livreur_id'],
            'transaction_ref' => $mission->transaction_ref,
        ]);

        return response()->json(['data' => $this->reponse($mission, 'manuelle')]);
    }

    /**
     * GET /api/v1/admin/livreur/missions — supervision paginée (même
     * enveloppe data/meta que les listes admin du service), filtre statut
     * (en_attente inclus : livreur_id/prenom null, commune_enlevement réelle).
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'statut' => ['nullable', 'string', 'max:20'],
        ]);
        $q = Livraison::query()->select([
            'id', 'transaction_ref', 'livreur_id', 'statut', 'commune_enlevement', 'commune_destination',
            'tarif_snapshot_fcfa', 'created_at', 'updated_at',
        ]);
        if (! empty($data['statut'])) {
            $q->where('statut', $data['statut']);
        }
        $page = $q->latest()->paginate(20);
        $prenoms = User::query()
            ->whereIn('id', collect($page->items())->pluck('livreur_id')->unique()->all())
            ->get(['id', 'nom'])
            ->mapWithKeys(fn (User $u): array => [
                $u->id => collect(explode(' ', trim((string) $u->nom)))->filter()->first() ?? '',
            ]);

        $rows = collect($page->items())->map(fn (Livraison $m): array => [
            'id' => $m->id,
            'transaction_ref' => $m->transaction_ref,
            'statut' => $m->statut,
            'livreur_id' => $m->livreur_id,
            'livreur_prenom' => $m->livreur_id !== null ? $prenoms->get($m->livreur_id) : null,
            'commune_enlevement' => $m->commune_enlevement,
            'commune_destination' => $m->commune_destination,
            'tarif_snapshot_fcfa' => $m->tarif_snapshot_fcfa !== null ? (string) $m->tarif_snapshot_fcfa : null,
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
        ])->values();

        return response()->json(['data' => $rows, 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    /**
     * GET /api/v1/admin/livreur/missions/candidats?commune_enlevement=&commune_destination=
     * Classement des candidats éligibles (residence > zone > aucune) — aide à
     * l'attribution admin et à l'override.
     */
    public function candidats(Request $request): JsonResponse
    {
        $data = $request->validate([
            'commune_enlevement' => ['nullable', 'string', 'max:80'],
            'commune_destination' => ['nullable', 'string', 'max:80'],
        ]);

        return response()->json(['data' => $this->missions->classementCandidats(
            $data['commune_enlevement'] ?? null,
            $data['commune_destination'] ?? null
        )]);
    }

    /** Projection minimale : aucun PIN, montant ni coordonnée privée ne transite par la mission. */
    private function reponse(Livraison $mission, string $mode): array
    {
        return [
            'id' => $mission->id,
            'transaction_ref' => $mission->transaction_ref,
            'livreur_id' => $mission->livreur_id,
            'statut' => $mission->statut,
            'motif_annulation' => $mission->motif_annulation,
            'motif_refus' => $mission->motif_refus,
            'commune_enlevement' => $mission->commune_enlevement,
            'commune_destination' => $mission->commune_destination,
            'mode_attribution' => $mode,
            'created_at' => $mission->created_at?->toIso8601String(),
            'updated_at' => $mission->updated_at?->toIso8601String(),
        ];
    }
}
