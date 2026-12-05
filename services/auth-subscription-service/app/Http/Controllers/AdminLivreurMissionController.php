<?php

namespace App\Http\Controllers;

use App\Models\Livraison;
use App\Services\MissionLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Espace admin livreur : création/attribution de missions après vérification signée escrow (FR-56). */
class AdminLivreurMissionController extends Controller
{
    public function __construct(private readonly MissionLivreurService $missions) {}

    /**
     * POST /api/v1/admin/livreur/missions — body {transaction_ref, livreur_id}.
     * Vérifie l'éligibilité escrow (404 / 409 / 503) puis crée l'attribution (idempotente).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'transaction_ref' => ['required', 'string'],
            'livreur_id' => ['required', 'string'],
        ]);

        try {
            $mission = $this->missions->attribuer($data['transaction_ref'], $data['livreur_id']);
        } catch (ConflictHttpException) {
            return response()->json(['message' => 'Transaction escrow déjà attribuée, livreur non éligible ou attribution conflictuelle.'], 409);
        } catch (NotFoundHttpException) {
            return response()->json(['message' => 'Transaction escrow ou livreur introuvable.'], 404);
        } catch (RuntimeException) {
            return response()->json(['message' => 'Service escrow indisponible.'], 503);
        }

        return response()->json(['data' => $this->reponse($mission)], 201);
    }

    /** Projection minimale : aucun PIN, montant ni coordonnée privée ne transite par la mission. */
    private function reponse(Livraison $mission): array
    {
        return [
            'id' => $mission->id,
            'transaction_ref' => $mission->transaction_ref,
            'livreur_id' => $mission->livreur_id,
            'statut' => $mission->statut,
            'motif_annulation' => $mission->motif_annulation,
            'motif_refus' => $mission->motif_refus,
            'created_at' => $mission->created_at?->toIso8601String(),
            'updated_at' => $mission->updated_at?->toIso8601String(),
        ];
    }
}
