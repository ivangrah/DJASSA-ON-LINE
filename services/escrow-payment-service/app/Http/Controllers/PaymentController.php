<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\InitPaymentRequest;
use App\Models\EncaissementCod;
use App\Models\Transaction;
use App\Services\FraisService;
use App\Services\GeniusPayService;
use App\Services\InternalApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        private readonly GeniusPayService $geniusPay,
        private readonly InternalApiClient $internal,
        private readonly FraisService $frais,
    ) {
    }

    public function init(InitPaymentRequest $request): JsonResponse
    {
        $type = $request->validated('type');
        $userId = (string) $request->header('X-User-Id');
        abort_unless($userId !== '', 401, 'Identité manquante.');

        // Idempotence : un double-clic (ou un retry) ne doit pas créer deux transactions.
        $idempotencyKey = (string) $request->header('Idempotency-Key', '');
        if ($idempotencyKey === '') {
            $idempotencyKey = (string) \Illuminate\Support\Str::uuid();
        }
        $existing = Transaction::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return response()->json($this->detailFinancier($existing) + [
                'payment_url' => null,
                'mock' => false,
                'geniuspay_ref' => $existing->geniuspay_ref,
                'transaction_id' => $existing->id,
                'idempotent' => true,
            ] + $this->resumeCod($existing) + $this->resumeCash($existing));
        }

        // Lot 2 — COD direct vendeur : type achat + livreur assigné AVANT
        // validation de la commande (le livreur est fourni par le flux
        // d'achat amont et porté par la requête ; aucun mécanisme
        // d'assignation n'existe dans le checkout actuel).
        $modePaiement = (string) ($request->validated('mode_paiement') ?? Transaction::MODE_PLATEFORME);
        $modeRemise = (string) ($request->validated('mode_remise') ?? 'main_propre');
        $livreurIdInitial = $request->validated('livreur_id');
        if ($modePaiement === Transaction::MODE_LIVRAISON) {
            if ($modeRemise !== 'livraison') {
                return response()->json([
                    'message' => 'Le paiement à la livraison suppose une remise par livraison.',
                    'erreur' => 'mode_remise_invalide',
                ], 422);
            }
            if ($type !== Transaction::TYPE_ACHAT) {
                return response()->json([
                    'message' => 'Le paiement à la livraison ne concerne que les achats.',
                    'erreur' => 'mode_paiement_invalide',
                ], 422);
            }
            if (empty($livreurIdInitial)) {
                return response()->json([
                    'message' => 'Un livreur assigné est requis pour un paiement à la livraison.',
                    'erreur' => 'mode_paiement_invalide',
                ], 422);
            }
        }
        // Cash à la remise en main propre : aucune livraison, aucun livreur,
        // aucun passage par GeniusPay ni le séquestre.
        if ($modePaiement === Transaction::MODE_COD) {
            if ($modeRemise !== 'main_propre') {
                return response()->json([
                    'message' => 'Le paiement en espèces suppose une remise en main propre.',
                    'erreur' => 'mode_remise_invalide',
                ], 422);
            }
            if ((int) $request->validated('livraison_fcfa', 0) > 0 || ! empty($livreurIdInitial)) {
                return response()->json([
                    'message' => 'Le paiement en espèces en main propre n’accepte ni frais de livraison ni livreur.',
                    'erreur' => 'mode_paiement_invalide',
                ], 422);
            }
        }

        $vendeurPro = false;
        $communeEnlevement = null;

        if ($type === Transaction::TYPE_ACHAT) {
            try {
                $article = $this->internal->getArticle((string) $request->validated('article_id'));
            } catch (\RuntimeException|ConnectionException $e) {
                // 404 catalogue (article inexistant) = refus métier propre ;
                // toute autre erreur = catalogue indisponible. Le message
                // interne (« Appel interne … ») ne remonte jamais au client.
                if ($e->getCode() === 404) {
                    return response()->json(['message' => 'Article introuvable.'], 404);
                }

                return response()->json(['message' => 'Catalogue momentanément indisponible. Réessayez dans quelques instants.'], 502);
            }
            if (($article['statut'] ?? 'published') !== 'published') {
                return response()->json(['message' => 'Article indisponible.'], 409);
            }
            $vendeurId = (string) ($article['utilisateur_id'] ?? '');
            if ($vendeurId !== '' && $vendeurId === $userId) {
                return response()->json(['message' => 'Vous ne pouvez pas acheter votre propre article.'], 422);
            }
            $prix = (int) round((float) ($article['prix_actuel'] ?? $article['prix'] ?? 0));
            // Pro détecté uniquement depuis le payload du catalogue (jamais sa base).
            $vendeurPro = $this->estVendeurPro($article);
            $offreId = null;
            $articleId = (string) $request->validated('article_id');
            // Source déjà chargée (payload catalogue de l'article, aucun
            // appel supplémentaire) : ville de l'article = commune d'enlèvement.
            $villeArticle = trim((string) ($article['ville'] ?? $article['commune'] ?? ''));
            $communeEnlevement = $villeArticle !== '' ? $villeArticle : null;
        } else {
            try {
                $offre = $this->internal->getOffre((string) $request->validated('offre_troc_id'));
            } catch (\RuntimeException|ConnectionException $e) {
                // Même patron que l'article ci-dessus : 404 = offre
                // introuvable, autre erreur = troc indisponible, sans
                // jamais exposer le message interne au client.
                if ($e->getCode() === 404) {
                    return response()->json(['message' => 'Offre de troc introuvable.'], 404);
                }

                return response()->json(['message' => 'Service de troc momentanément indisponible. Réessayez dans quelques instants.'], 502);
            }
            if (($offre['acheteur_id'] ?? null) !== $userId) {
                return response()->json(['message' => 'Seul l’auteur de la proposition peut régler la soulte.'], 403);
            }
            $vendeurId = (string) ($offre['vendeur_id'] ?? '');
            $prix = (int) round((float) ($offre['montant_contre_offre_fcfa'] ?? $offre['montant_soulte_fcfa'] ?? 0));
            $offreId = (string) $request->validated('offre_troc_id');
            $articleId = (string) ($offre['article_cible_id'] ?? '');
            $villeOffre = trim((string) ($offre['ville'] ?? $offre['commune'] ?? ''));
            $communeEnlevement = $villeOffre !== '' ? $villeOffre : null;
        }

        // Gate COD : un vendeur avec une créance COD impayée (payee mais
        // jamais réglée, reglee_at NULL) ne peut pas ouvrir de nouvelle
        // vente COD. Le séquestre plateforme classique reste ouvert.
        if ($modePaiement === Transaction::MODE_LIVRAISON) {
            // Requête partagée avec le gate de conversion (modèle, source unique).
            if (EncaissementCod::creanceImpayeeExistePourVendeur($vendeurId)) {
                return response()->json([
                    'message' => 'Une créance COD impayée bloque toute nouvelle vente à la livraison.',
                    'erreur' => 'creance_cod_impayee',
                ], 422);
            }
        }

        // Amendement Lot 2 — tarif forfaitaire du livreur par commune
        // (publié dans son dashboard auth AVANT les commandes), snapshoté ici :
        // il remplace la règle historique La+Lv quand il est disponible.
        //  - COD + commune : tarif absent (404) = 422, aucun encaissement ;
        //    erreur/timeout = 502, jamais de fallback silencieux ni de tarif inventé.
        //  - Plateforme + commune + tarif : frais de livraison = tarif snapshoté.
        //  - Plateforme sans tarif/commune : historique inchangé (log debug).
        //  - Commune absente (tous modes) : historique inchangé — repli voué à
        //    disparaître quand le front enverra toujours la commune.
        $commune = trim((string) ($request->validated('commune_destination') ?? ''));
        $tarifSnapshot = null;
        $livreurId = $request->validated('livreur_id');
        if ($commune !== '' && ! empty($livreurId)) {
            try {
                $tarifReponse = $this->internal->getLivreurTarif((string) $livreurId, $commune);
            } catch (\RuntimeException|ConnectionException) {
                return response()->json([
                    'message' => 'Tarif livreur momentanément indisponible.',
                    'erreur' => 'tarif_livreur_indisponible',
                ], 502);
            }

            if ($tarifReponse === null) {
                if ($modePaiement === Transaction::MODE_LIVRAISON) {
                    return response()->json([
                        'message' => 'Aucun tarif publié par le livreur pour cette commune.',
                        'erreur' => 'tarif_livreur_introuvable',
                    ], 422);
                }
                Log::debug('[Checkout] Tarif livreur absent pour la commune, règle historique appliquée', [
                    'livreur_id' => $livreurId,
                    'commune' => $commune,
                ]);
            } else {
                $montantBrut = $tarifReponse['montant_fcfa'] ?? null;
                if (! is_numeric($montantBrut) || (float) $montantBrut < 0) {
                    return response()->json([
                        'message' => 'Tarif livreur momentanément indisponible.',
                        'erreur' => 'tarif_livreur_indisponible',
                    ], 502);
                }
                // Convention checkout existante : frais en FCFA entiers.
                $tarifSnapshot = (int) round((float) $montantBrut);
            }
        }

        // Livraison optionnelle (défaut 0 = remise en main propre inchangée) :
        // L est intégralement à la charge de l'acheteur et suppose un livreur
        // désigné, faute de quoi la part livreur ne pourrait pas être versée
        // à la libération et l'invariant N = vendeur + livreur + C serait rompu.
        // Avec tarif snapshoté : La = tarif publié, Lv = 0 (règle ci-dessus).
        if ($tarifSnapshot !== null) {
            $partLivraisonAcheteur = $tarifSnapshot;
            $partLivraisonVendeur = 0;
        } else {
            $livraison = $this->frais->repartitionLivraison((int) $request->validated('livraison_fcfa', 0));
            $partLivraisonAcheteur = $livraison['acheteur']; // La
            $partLivraisonVendeur = $livraison['vendeur'];   // Lv
        }
        if ($partLivraisonAcheteur > 0 && ! $livreurId) {
            return response()->json(['message' => 'Un livreur doit être désigné pour facturer une livraison.'], 422);
        }
        $montantBloque = $prix + $partLivraisonAcheteur; // N

        $commission = $this->frais->commission($prix, $vendeurPro); // C
        $detail = $this->frais->calculer($montantBloque, $request->validated('operateur'));
        $montantTotal = $detail['montant_total']; // T

        if ($modePaiement === Transaction::MODE_COD) {
            // Cash main propre : les parties se règlent directement au
            // rendez-vous. Aucun mouvement plateforme, aucun encaissement COD.
            $transaction = Transaction::create([
                'acheteur_id' => $userId,
                'vendeur_id' => $vendeurId,
                'article_id' => $articleId,
                'offre_troc_id' => $offreId,
                'type' => $type,
                'mode_paiement' => Transaction::MODE_COD,
                'prix_produit' => $prix,
                'montant' => $montantBloque,
                'frais_escrow' => 0,
                'frais_operateur' => 0,
                'operateur' => null,
                'montant_total' => $montantBloque,
                'commission' => $commission,
                'vendeur_pro' => $vendeurPro,
                'part_livraison_acheteur' => 0,
                'part_livraison_vendeur' => 0,
                'part_vendeur' => max(0, $prix - $commission),
                'part_livreur' => 0,
                'livreur_id' => null,
                'escrow_status' => Transaction::ESCROW_INITIATED,
                'idempotency_key' => $idempotencyKey,
                'point_rendez_vous' => $request->validated('point_rendez_vous'),
                'rendez_vous_at' => $request->validated('rendez_vous_at'),
            ]);

            return response()->json([
                'payment_url' => null,
                'mock' => false,
                'geniuspay_ref' => null,
                'transaction_id' => $transaction->id,
                'montant' => (string) $montantBloque,
                'montant_total' => (string) $montantBloque,
            ] + $this->resumeCash($transaction));
        }

        if ($modePaiement === Transaction::MODE_LIVRAISON) {
            // COD direct vendeur : aucun passage par GeniusPay/séquestre.
            // Le montant dû à la porte est snapshoté côté serveur :
            // montant_attendu = prix + part livraison acheteur (N), SANS les
            // frais passerelle F (aucune transaction plateforme n'a lieu).
            // Part livreur snapshotée : tarif publié par commune si fourni,
            // sinon règle historique existante (La + Lv).
            $partLivreurDue = $tarifSnapshot ?? ($partLivraisonAcheteur + $partLivraisonVendeur);

            $transaction = DB::transaction(function () use ($userId, $vendeurId, $articleId, $type, $prix, $montantBloque, $commission, $vendeurPro, $partLivraisonAcheteur, $partLivraisonVendeur, $partLivreurDue, $livreurId, $idempotencyKey): Transaction {
                $tx = Transaction::create([
                    'acheteur_id' => $userId,
                    'vendeur_id' => $vendeurId,
                    'article_id' => $articleId,
                    'offre_troc_id' => null,
                    'type' => $type,
                    'mode_paiement' => Transaction::MODE_LIVRAISON,
                    'prix_produit' => $prix,
                    'montant' => $montantBloque,
                    'frais_escrow' => 0,
                    'frais_operateur' => 0,
                    'operateur' => null,
                    'montant_total' => $montantBloque,
                    'commission' => $commission,
                    'vendeur_pro' => $vendeurPro,
                    'part_livraison_acheteur' => $partLivraisonAcheteur,
                    'part_livraison_vendeur' => $partLivraisonVendeur,
                    'part_vendeur' => max(0, $prix - $commission - $partLivraisonVendeur),
                    'part_livreur' => $partLivreurDue,
                    'livreur_id' => $livreurId,
                    'escrow_status' => Transaction::ESCROW_INITIATED,
                    'idempotency_key' => $idempotencyKey,
                ]);

                EncaissementCod::create([
                    'transaction_id' => $tx->id,
                    'statut' => EncaissementCod::STATUT_ASSIGNEE,
                    'mode_encaissement' => EncaissementCod::MODE_DIRECT_VENDEUR,
                    // CHECK migration : ^DJASSA-COD-[A-Za-z0-9-]+$
                    'reference_presentee' => 'DJASSA-COD-'.strtoupper((string) $tx->id),
                    'montant_attendu' => $montantBloque,
                    'commission_due' => $commission,
                    'part_livreur_due' => $partLivreurDue,
                    'tentatives_presentations' => 0,
                ]);

                return $tx;
            });

            // Lot 3 : création système de la mission livreur, best-effort
            // APRÈS le commit (jamais dans la TX PG, jamais bloquant).
            if ($commune !== '') {
                $this->declencherCreationMission($transaction, $commune, $communeEnlevement);
            }

            $enc = $transaction->encaissementCod()->firstOrFail();

            return response()->json([
                'payment_url' => null,
                'mock' => false,
                'geniuspay_ref' => null,
                'transaction_id' => $transaction->id,
                'mode_paiement' => Transaction::MODE_LIVRAISON,
                'montant' => (string) $montantBloque,
                'montant_total' => (string) $montantBloque,
                'montant_attendu' => (string) $enc->montant_attendu,
                'commission' => (string) $enc->commission_due,
                'part_livreur' => (string) $enc->part_livreur_due,
                'encaissement_id' => $enc->id,
                'reference_presentee' => $enc->reference_presentee,
                'statut_encaissement' => $enc->statut,
                'livreur_id' => $livreurId,
                'commune_destination' => $commune !== '' ? $commune : null,
                'tarif_snapshot_fcfa' => $tarifSnapshot !== null ? (string) $tarifSnapshot : null,
            ]);
        }

        $transaction = Transaction::create([
            'acheteur_id' => $userId,
            'vendeur_id' => $vendeurId,
            'article_id' => $articleId,
            'offre_troc_id' => $offreId,
            'type' => $type,
            'mode_paiement' => Transaction::MODE_PLATEFORME,
            'prix_produit' => $prix,
            'montant' => $montantBloque,
            'frais_escrow' => $detail['frais_geniuspay'] + $detail['frais_operateur'],
            'frais_operateur' => $detail['frais_operateur'],
            'operateur' => $detail['operateur'],
            'montant_total' => $montantTotal,
            'commission' => $commission,
            'vendeur_pro' => $vendeurPro,
            'part_livraison_acheteur' => $partLivraisonAcheteur,
            'part_livraison_vendeur' => $partLivraisonVendeur,
            'part_vendeur' => max(0, $prix - $commission - $partLivraisonVendeur),
            // null quand une livraison est facturée : la part livreur est alors
            // recalculée à la libération (La + Lv) par EscrowService — sauf
            // tarif snapshoté par commune, aligné ici sur le forfait publié.
            'part_livreur' => $tarifSnapshot ?? ($partLivraisonAcheteur > 0 ? null : 0),
            'livreur_id' => $livreurId,
            'escrow_status' => Transaction::ESCROW_INITIATED,
            'idempotency_key' => $idempotencyKey,
        ]);

        // Lot 3 : création système de la mission livreur, best-effort après
        // création de la transaction (jamais bloquant pour le checkout).
        if ($commune !== '') {
            $this->declencherCreationMission($transaction, $commune, $communeEnlevement);
        }

        $reference = 'DJASSA-'.strtoupper($type).'-'.$transaction->id;
        // GeniusPay encaisse T (prix + part livraison acheteur + frais), converti en centimes par le service.
        $session = $this->geniusPay->initiate((float) $montantTotal, $reference, [
            'description' => 'Séquestre Djassa Online',
            'metadata' => ['transaction_id' => $transaction->id],
        ]);
        $transaction->update(['geniuspay_ref' => $session['geniuspay_ref']]);

        return response()->json([
            'payment_url' => $session['payment_url'],
            'montant' => (string) $montantTotal,
            'mock' => $session['mock'],
            'geniuspay_ref' => $session['geniuspay_ref'],
            'transaction_id' => $transaction->id,
        ] + $this->detailFinancier($transaction));
    }

    /** Résumé COD pour les réponses de checkout (nouvelle ou idempotente). */
    private function resumeCod(Transaction $tx): array
    {
        if (($tx->mode_paiement ?? Transaction::MODE_PLATEFORME) !== Transaction::MODE_LIVRAISON) {
            return [];
        }

        $enc = $tx->encaissementCod()->first();
        if ($enc === null) {
            return ['mode_paiement' => Transaction::MODE_LIVRAISON];
        }

        return [
            'mode_paiement' => Transaction::MODE_LIVRAISON,
            'montant_attendu' => (string) $enc->montant_attendu,
            'reference_presentee' => $enc->reference_presentee,
            'statut_encaissement' => $enc->statut,
            'encaissement_id' => $enc->id,
        ];
    }

    /** Résumé cash main propre pour les réponses de checkout (nouvelle ou idempotente). */
    private function resumeCash(Transaction $tx): array
    {
        if (($tx->mode_paiement ?? '') !== Transaction::MODE_COD) {
            return [];
        }

        return [
            'mode_paiement' => Transaction::MODE_COD,
            'escrow_status' => $tx->escrow_status,
            'point_rendez_vous' => $tx->point_rendez_vous,
            'rendez_vous_at' => $tx->rendez_vous_at?->toIso8601String(),
            'rendez_vous_accepte_at' => $tx->rendez_vous_accepte_at?->toIso8601String(),
            'cash_confirme_acheteur_at' => $tx->cash_confirme_acheteur_at?->toIso8601String(),
            'cash_confirme_vendeur_at' => $tx->cash_confirme_vendeur_at?->toIso8601String(),
        ];
    }

    /**
     * Lot 3 — déclencheur best-effort de création de la mission livreur
     * système (auth), APRÈS commit/création de la transaction. Tout échec
     * est loggé (transaction_id seul) et absorbé : le checkout ne change
     * jamais pour ça ; la mission se créera au plus tard à la conversion.
     */
    private function declencherCreationMission(Transaction $transaction, string $communeDestination, ?string $communeEnlevement): void
    {
        try {
            $this->internal->creerMissionLivraison((string) $transaction->id, $communeEnlevement, $communeDestination);
        } catch (\Throwable $e) {
            Log::warning('[Checkout] Création de la mission livreur échouée (best-effort)', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Flag Pro : boutique présente ou rôle Pro dans le payload catalogue. */
    private function estVendeurPro(array $article): bool
    {
        if (! empty($article['boutique_id']) || ! empty($article['boutique'])) {
            return true;
        }

        $role = $article['role'] ?? $article['user_role'] ?? null;

        return $role === 'vendeur_pro' || ! empty($article['is_pro']) || ! empty($article['vendeur_pro']);
    }

    /**
     * Détail financier affiché à l'acheteur (T, N, F, C). Les montants sont
     * figés à la création et ne changent plus ensuite.
     *
     * @return array<string, mixed>
     */
    private function detailFinancier(Transaction $tx): array
    {
        $fraisOperateur = (int) round((float) $tx->frais_operateur);
        $fraisGeniuspay = (int) round((float) $tx->frais_escrow) - $fraisOperateur;
        $montantBloque = (int) round((float) $tx->montant);
        $montantTotal = $tx->montant_total !== null
            ? (int) round((float) $tx->montant_total)
            : $montantBloque + $fraisOperateur + $fraisGeniuspay;

        return [
            'montant' => (string) $montantTotal,
            'montant_total' => (string) $montantTotal,
            'montant_bloque' => (string) $montantBloque,
            'frais_geniuspay' => (string) $fraisGeniuspay,
            'frais_operateur' => (string) $fraisOperateur,
            'frais' => [
                'geniuspay' => (string) $fraisGeniuspay,
                'operateur' => (string) $fraisOperateur,
                'total' => (string) ($fraisOperateur + $fraisGeniuspay),
            ],
            'operateur' => $tx->operateur,
            'commission' => (string) (int) round((float) $tx->commission),
            'vendeur_pro' => (bool) $tx->vendeur_pro,
        ];
    }
}
