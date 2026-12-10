<?php

namespace App\Http\Controllers;

use App\Models\CandidatureLivreur;
use App\Models\Livraison;
use App\Models\User;
use App\Services\MissionLivreurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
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

    /** POST /api/v1/livreur/missions/{id}/livree — en_cours → livree (remise confirmée à escrow, PIN saisi ensuite par le vendeur). */
    public function marquerLivree(Request $request, string $id): JsonResponse
    {
        return $this->action(fn (): Livraison => $this->missions->marquerLivree($id, (string) $request->user()->id));
    }

    /** POST /api/v1/livreur/missions/{id}/reprise — echec → en_cours. */
    public function reprendre(Request $request, string $id): JsonResponse
    {
        return $this->action(fn (): Livraison => $this->missions->reprendre($id, (string) $request->user()->id));
    }

    /**
     * Suivi d'une mission pour ses parties (Lot 2.2) : livreur assigné,
     * acheteur ou vendeur de la transaction escrow associée (résolus via
     * l'API interne signée escrow — la mission ne porte pas ces ids).
     * Tiers → 404 (anti-énumération). Aucun montant/PIN/adresse : projection
     * minimale historique + commune de destination si elle est portée.
     */
    public function suivi(Request $request, string $id): JsonResponse
    {
        $mission = $this->missionAutorisee($request, $id);
        $livreur = User::query()->select(['id', 'nom'])->find($mission->livreur_id);
        $historique = [['statut' => Livraison::STATUT_PROPOSEE, 'at' => $mission->created_at?->toIso8601String()]];
        if ($mission->updated_at !== null && $mission->created_at !== null
            && $mission->updated_at->gt($mission->created_at)) {
            $historique[] = ['statut' => $mission->statut, 'at' => $mission->updated_at->toIso8601String()];
        }

        return response()->json(['data' => [
            'id' => $mission->id,
            'transaction_ref' => $mission->transaction_ref,
            'statut' => $mission->statut,
            'commune_destination' => $mission->commune_destination,
            'historique' => $historique,
            'livreur' => [
                'prenom' => $livreur === null ? null
                    : (collect(explode(' ', trim((string) $livreur->nom)))->filter()->first() ?? ''),
                // Endpoint stream réservé aux parties — jamais d'URL publique permanente.
                'photo_endpoint' => '/api/v1/livreur/missions/'.$mission->id.'/livreur-photo',
            ],
            'created_at' => $mission->created_at?->toIso8601String(),
            'updated_at' => $mission->updated_at?->toIso8601String(),
        ]]);
    }

    /** Photo du livreur assigné, streamée du disque privé — parties de la mission uniquement. */
    public function photoLivreur(Request $request, string $id): StreamedResponse
    {
        $mission = $this->missionAutorisee($request, $id);
        $candidature = CandidatureLivreur::query()
            ->where('user_id', $mission->livreur_id)->where('statut', 'approved')
            ->latest()->first();
        $path = $candidature?->photo_path ?: $candidature?->photo;
        abort_if(blank($path) || ! Storage::disk('local')->exists($path), 404, 'Photo introuvable.');

        return Storage::disk('local')->download($path);
    }

    /**
     * GET /api/v1/livreur/missions/par-transaction/{transaction_ref} (Lot 3) :
     * résolution de la mission active par transaction pour les parties
     * (même fail-closed 404 que /suivi). Réponse minimale {id, statut} —
     * le détail reste /suivi.
     */
    public function parTransaction(Request $request, string $transactionRef): JsonResponse
    {
        $mission = Livraison::query()
            ->where('transaction_ref', $transactionRef)
            ->whereNotIn('statut', [Livraison::STATUT_REFUSEE, Livraison::STATUT_ANNULEE])
            ->first();
        abort_if($mission === null, 404, 'Mission introuvable.');
        $this->autoriserPartie($mission, (string) $request->user()->id);

        return response()->json(['data' => [
            'id' => $mission->id,
            'statut' => $mission->statut,
        ]]);
    }

    /** Mission visible par l'utilisateur : livreur assigné, ou acheteur/vendeur escrow de la transaction. */
    private function missionAutorisee(Request $request, string $id): Livraison
    {
        $mission = Livraison::find($id);
        abort_if($mission === null, 404, 'Mission introuvable.');
        $this->autoriserPartie($mission, (string) $request->user()->id);

        return $mission;
    }

    /** Parties de la mission : livreur assigné, ou acheteur/vendeur portés par la transaction escrow. */
    private function autoriserPartie(Livraison $mission, string $userId): void
    {
        if ($mission->livreur_id === $userId) {
            return;
        }
        // Parties de l'achat : ids portés par la transaction escrow (contrat
        // interne existant) — jamais devinés depuis la mission locale.
        try {
            $dutier = app(\App\Services\InternalApiClient::class)
                ->getTransaction((string) $mission->transaction_ref);
        } catch (\Throwable) {
            abort(404, 'Mission introuvable.');
        }
        $parties = array_filter([
            isset($dutier['acheteur_id']) ? (string) $dutier['acheteur_id'] : null,
            isset($dutier['vendeur_id']) ? (string) $dutier['vendeur_id'] : null,
        ]);
        abort_unless(in_array($userId, $parties, true), 404, 'Mission introuvable.');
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
