<?php

namespace App\Http\Controllers;

use App\Models\Livraison;
use App\Services\MissionLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Espace livreur : missions de livraison propres au livreur authentifié (X-User-Id via gateway). */
class LivreurMissionController extends Controller
{
    public function __construct(private readonly MissionLivreurService $missions) {}

    public function index(Request $request): JsonResponse
    {
        $livreurId = (string) $request->user()->id;
        $rows = $this->missions->missionsDuLivreur($livreurId)->map(fn (Livraison $m) => $this->reponse($m))->values();

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $mission = $this->missions->mission($id, (string) $request->user()->id);

        return response()->json(['data' => $this->reponse($mission)]);
    }

    /** POST /api/v1/livreur/missions/{id}/accept — proposee → acceptee. */
    public function accepter(Request $request, string $id): JsonResponse
    {
        return $this->action(fn (): Livraison => $this->missions->accepter($id, (string) $request->user()->id));
    }

    /** POST /api/v1/livreur/missions/{id}/refuse — proposee → refusee (réattribuable, motif optionnel). */
    public function refuser(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'motif' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->action(fn (): Livraison => $this->missions->refuser(
            $id,
            (string) $request->user()->id,
            $data['motif'] ?? null
        ));
    }

    /** POST /api/v1/livreur/missions/{id}/start — acceptee → en_cours. */
    public function demarrer(Request $request, string $id): JsonResponse
    {
        return $this->action(fn (): Livraison => $this->missions->demarrer($id, (string) $request->user()->id));
    }

    /** POST /api/v1/livreur/missions/{id}/echec — en_cours → echec. */
    public function signalerEchec(Request $request, string $id): JsonResponse
    {
        return $this->action(fn (): Livraison => $this->missions->signalerEchec($id, (string) $request->user()->id));
    }

    /** POST /api/v1/livreur/missions/{id}/reprise — echec → en_cours. */
    public function reprendre(Request $request, string $id): JsonResponse
    {
        return $this->action(fn (): Livraison => $this->missions->reprendre($id, (string) $request->user()->id));
    }

    /** Exécute une action livreur et traduit les refus métier en 404 (propriété) ou 409 (transition). */
    private function action(callable $callback): JsonResponse
    {
        try {
            return response()->json(['data' => $this->reponse($callback())]);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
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
