<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\AbonnementResource;
use App\Models\Abonnement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AbonnementController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['formules' => [
            ['formule' => Abonnement::FORMULE_GRATUIT, 'prix_fcfa' => '0.00'],
            ['formule' => Abonnement::FORMULE_PRO, 'prix_fcfa' => (string) Abonnement::PRIX_PRO],
            ['formule' => Abonnement::FORMULE_LIVREUR, 'prix_fcfa' => (string) Abonnement::PRIX_LIVREUR],
        ]]);
    }

    /**
     * État des deux formules payantes (Lot 2).
     * - `abonnement` : compat ascendante = dernière ligne PRO (le champ
     *   historique « dernier abonnement » ne doit plus basculer sur une
     *   ligne livreur pending).
     * - `abonnements.{pro,livreur}` et `abonnement_pro` / `abonnement_livreur` :
     *   dernière ligne de chaque formule (id, formule, statut, reference,
     *   montant_fcfa, debut_at, fin_at, cancelled_at) ou null.
     * - `has_active_pro_plan` / `has_active_livreur_plan` : éligibilité
     *   courante (fonction du temps), source de vérité pour le frontend.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $pro = Abonnement::where('utilisateur_id', $user->id)
            ->where('formule', Abonnement::FORMULE_PRO)->latest()->first();
        $livreur = Abonnement::where('utilisateur_id', $user->id)
            ->where('formule', Abonnement::FORMULE_LIVREUR)->latest()->first();
        $resolve = fn (?Abonnement $a) => $a ? AbonnementResource::make($a)->resolve() : null;

        return response()->json([
            'abonnement' => $resolve($pro),
            'abonnement_pro' => $resolve($pro),
            'abonnement_livreur' => $resolve($livreur),
            'abonnements' => ['pro' => $resolve($pro), 'livreur' => $resolve($livreur)],
            'plan' => $user->plan_abonnement,
            'needs_plan' => $user->needsPlan(),
            'has_active_pro_plan' => $user->hasActiveProPlan(),
            'has_active_livreur_plan' => $user->hasActiveLivreurPlan(),
            'statut_livreur' => $user->statut_livreur,
        ]);
    }

    /**
     * Crée (ou réutilise) l'intention pending de la formule demandée et
     * renvoie le lien de paiement escrow. `formule` vaut « pro » par défaut
     * (compat ascendante) ou « livreur » (Lot 2 : approbation exigée).
     * Erreurs : 422 code=livreur_non_approuve | abonnement_livreur_deja_actif
     * | abonnement_livreur_resilie | abonnement_pro_deja_actif ; 502 si le
     * checkout escrow est indisponible.
     */
    public function upgrade(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $formule = $request->validate([
            'formule' => ['sometimes', 'nullable', Rule::in([Abonnement::FORMULE_PRO, Abonnement::FORMULE_LIVREUR])],
        ])['formule'] ?? Abonnement::FORMULE_PRO;
        $prix = Abonnement::prixPour($formule);

        if ($formule === Abonnement::FORMULE_LIVREUR) {
            if ($user->statut_livreur !== 'approved') {
                return response()->json([
                    'message' => 'Candidature livreur non approuvée : le paiement ne peut pas précéder l’approbation admin.',
                    'code' => 'livreur_non_approuve',
                ], 422);
            }
            // Période courante (payée, résiliée ou non) : la reconduction
            // n'est possible qu'à son échéance — jamais d'empilement par acheteur.
            $courante = Abonnement::query()
                ->where('utilisateur_id', $user->id)
                ->where('formule', Abonnement::FORMULE_LIVREUR)
                ->whereIn('statut', [Abonnement::STATUT_ACTIVE, Abonnement::STATUT_CANCELLED])
                ->whereNotNull('fin_at')->where('fin_at', '>', now())
                ->latest('fin_at')->first();
            if ($courante !== null) {
                return $courante->cancelled_at !== null
                    ? response()->json([
                        'message' => 'Abonnement livreur résilié : renouvellement possible à la fin du mois payé.',
                        'code' => 'abonnement_livreur_resilie',
                    ], 422)
                    : response()->json([
                        'message' => 'Votre abonnement livreur est déjà actif.',
                        'code' => 'abonnement_livreur_deja_actif',
                    ], 422);
            }
            $prefixe = 'DJASSA-LIV-';
        } else {
            if ($user->hasActiveProPlan()) {
                return response()->json(['message' => 'Votre formule Pro est déjà active.', 'code' => 'abonnement_pro_deja_actif'], 422);
            }
            $prefixe = 'DJASSA-PRO-';
        }

        $abonnement = $this->intentionPending($user, $formule, $prix, $prefixe);
        if ($abonnement === null) {
            return response()->json([
                'message' => 'Une intention de paiement est déjà en cours pour cette formule.',
                'code' => 'intention_pending_conflit',
            ], 409);
        }

        // Le checkout est délégué au service escrow via le port interne signé.
        try {
            $session = app(\App\Services\InternalApiClient::class)->checkoutAbonnement(
                $user->id, $abonnement->reference, (float) $prix
            );
        } catch (\RuntimeException) {
            return response()->json(['message' => 'Paiement indisponible pour le moment.'], 502);
        }

        $abonnement->update(['geniuspay_ref' => $session['geniuspay_ref'] ?? null]);

        return response()->json([
            'abonnement' => AbonnementResource::make($abonnement->fresh())->resolve(),
            'payment_url' => $session['payment_url'] ?? null,
            'reference' => $abonnement->reference,
        ]);
    }

    /**
     * Intention pending unique par (utilisateur, formule). Course entre
     * lecture et création : l'unique partiel en base lève une
     * QueryException — on réutilise alors l'intention gagnante, jamais de 500.
     */
    private function intentionPending(User $user, string $formule, int $prix, string $prefixe): ?Abonnement
    {
        $pending = fn () => Abonnement::query()
            ->where('utilisateur_id', $user->id)
            ->where('formule', $formule)
            ->where('statut', Abonnement::STATUT_PENDING)
            ->latest()->first();

        if (($a = $pending()) !== null) {
            return $a;
        }
        try {
            return Abonnement::create([
                'utilisateur_id' => $user->id, 'formule' => $formule,
                'montant_fcfa' => $prix, 'statut' => Abonnement::STATUT_PENDING,
                'reference' => $prefixe.strtoupper(bin2hex(random_bytes(6))),
            ]);
        } catch (QueryException) {
            return $pending(); // null si le conflit portait sur autre chose → 409 propre
        }
    }

    /**
     * `formule` absente = pro (comportement historique, complété par
     * cancelled_at pour le CHECK bidirectionnel). Formule livreur : pose
     * cancelled_at, l'accès court jusqu'à fin_at, rôle et plan pro intacts.
     */
    public function cancel(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $formule = $request->validate([
            'formule' => ['sometimes', 'nullable', Rule::in([Abonnement::FORMULE_PRO, Abonnement::FORMULE_LIVREUR])],
        ])['formule'] ?? Abonnement::FORMULE_PRO;

        if ($formule === Abonnement::FORMULE_LIVREUR) {
            Abonnement::where('utilisateur_id', $user->id)
                ->where('formule', Abonnement::FORMULE_LIVREUR)
                ->where('statut', Abonnement::STATUT_ACTIVE)
                ->update([
                    'statut' => Abonnement::STATUT_CANCELLED,
                    'cancelled_at' => now(),
                ]);

            return response()->json([
                'message' => 'Abonnement livreur résilié : accès jusqu’à la fin du mois payé.',
                'formule' => Abonnement::FORMULE_LIVREUR,
            ]);
        }

        Abonnement::where('utilisateur_id', $user->id)
            ->where('formule', Abonnement::FORMULE_PRO)
            ->where('statut', Abonnement::STATUT_ACTIVE)
            ->update([
                'statut' => Abonnement::STATUT_CANCELLED,
                'cancelled_at' => now(),
            ]);
        $user->forceFill([
            'plan_abonnement' => User::PLAN_GRATUIT,
            // La résiliation ne dégrade jamais un admin ni un livreur (V1.3).
            'role' => $user->isAdmin()
                ? User::ROLE_ADMIN
                : ($user->isLivreur() ? User::ROLE_LIVREUR : User::ROLE_PARTICULIER),
            'abonnement_actif_jusqu_au' => null,
        ])->save();

        return response()->json(['message' => 'Formule Pro résiliée.']);
    }
}
