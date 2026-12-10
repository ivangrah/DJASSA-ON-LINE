<?php

namespace App\Http\Controllers;

use App\Models\CandidatureLivreur;
use App\Models\LivreurTarif;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grille tarifaire du livreur (Lot 2.2).
 * Règle tranchée : modifiable dès l'approbation admin (statut_livreur=
 * approved), avant même le paiement de l'abonnement ; en revanche
 * l'éligibilité aux missions exige en plus un plan actif et — quand la
 * commune de destination est connue à l'attribution — un tarif actif
 * pour cette commune. Communes limitées aux zones_couvertes approuvées.
 */
class LivreurTarifController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (($r = $this->approvedOrRefusal($user)) !== null) {
            return $r;
        }

        return response()->json(['data' => $this->grille($user->id)]);
    }

    /** Remplacement complet de la grille active : body {tarifs:[{commune, montant_fcfa}]}. */
    public function replace(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (($r = $this->approvedOrRefusal($user)) !== null) {
            return $r;
        }

        $data = $request->validate([
            'tarifs' => ['required', 'array'],
            'tarifs.*.commune' => ['required', 'string', 'max:80'],
            'tarifs.*.montant_fcfa' => ['required', 'numeric', 'gt:0'],
        ]);

        $zones = $this->zonesApprouvees($user->id);
        $vues = [];
        $lignes = [];
        foreach ($data['tarifs'] as $i => $tarif) {
            $commune = trim((string) $tarif['commune']);
            $cle = LivreurTarif::normaliserCommune($commune);
            if (in_array($cle, $vues, true)) {
                throw ValidationException::withMessages([
                    'tarifs.'.$i.'.commune' => 'Commune en double dans la grille.',
                ]);
            }
            $vues[] = $cle;
            if (! in_array($cle, $zones, true)) {
                return response()->json([
                    'message' => 'La commune « '.$commune.' » n’est pas dans vos zones couvertes approuvées.',
                    'code' => 'commune_hors_zone',
                ], 422);
            }
            $lignes[] = [
                'commune' => $commune,
                'montant_fcfa' => bcadd((string) $tarif['montant_fcfa'], '0', 2),
            ];
        }

        DB::transaction(function () use ($user, $lignes): void {
            LivreurTarif::where('livreur_id', $user->id)->delete();
            foreach ($lignes as $ligne) {
                LivreurTarif::create([
                    'livreur_id' => $user->id,
                    'commune' => $ligne['commune'],
                    'montant_fcfa' => $ligne['montant_fcfa'],
                    'actif' => true,
                ]);
            }
        });

        // Déclencheur attribution automatique : un tarif fraîchement publié
        // peut débloquer des missions en attente pour ce livreur.
        app(\App\Services\MissionLivreurService::class)
            ->retenterMissionsEnAttentePourLivreur($user->id);

        return response()->json(['data' => $this->grille($user->id)]);
    }

    /**
     * Devis tarif livreur pour le récap commande (Bankai §2) : meilleur candidat
     * auto pour la commune, LECTURE SEULE. Réponse toujours 200 si la commune
     * est valide : {data:{disponible, tarif_snapshot_fcfa}} — jamais livreur_id
     * ni aucune donnée du livreur.
     */
    public function devis(Request $request): JsonResponse
    {
        $data = $request->validate([
            'commune_destination' => ['required', 'string', 'max:100'],
        ]);

        $designe = app(\App\Services\MissionLivreurService::class)
            ->designerAutomatiquement(null, $data['commune_destination']);

        return response()->json(['data' => [
            'disponible' => $designe !== null,
            'tarif_snapshot_fcfa' => $designe['tarif_snapshot_fcfa'] ?? null,
        ]]);
    }

    private function approvedOrRefusal(User $user): ?JsonResponse
    {
        if ($user->statut_livreur !== 'approved') {
            return response()->json([
                'message' => 'Tarifs réservés aux livreurs approuvés.',
                'code' => 'livreur_non_approuve',
            ], 403);
        }

        return null;
    }

    /** @return string[] communes normalisées des zones couvertes approuvées */
    private function zonesApprouvees(string $userId): array
    {
        $candidature = CandidatureLivreur::query()
            ->where('user_id', $userId)->where('statut', 'approved')
            ->latest()->first();
        $zones = $candidature?->zones_couvertes ?? [];

        return array_map(
            fn (mixed $z): string => LivreurTarif::normaliserCommune((string) $z),
            is_array($zones) ? $zones : []
        );
    }

    private function grille(string $userId): array
    {
        return LivreurTarif::query()
            ->where('livreur_id', $userId)
            ->orderBy('commune')
            ->get(['commune', 'montant_fcfa', 'actif'])
            ->map(fn (LivreurTarif $t): array => [
                'commune' => $t->commune,
                'montant_fcfa' => (string) $t->montant_fcfa,
                'actif' => (bool) $t->actif,
            ])->all();
    }
}
