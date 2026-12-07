<?php

namespace App\Services;

use App\Exceptions\CodConversionException;
use App\Models\EncaissementCod;
use App\Models\Transaction;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * COD direct vendeur (Lot 2) — transitions verrouillées et règlement saga.
 *
 * Invariants :
 *  - l'acteur vient TOUJOURS du header X-User-Id validé par la gateway,
 *    jamais du corps de la requête ;
 *  - la transaction reste escrow_status=initiated (trigger migration) :
 *    aucun argent plateforme ne transite, le livreur ne constate que sa
 *    mission, l'acheteur paie le VENDEUR en Mobile Money direct ;
 *  - chaque transition prend un verrou de ligne transaction + encaissement
 *    dans une TX courte, jamais d'HTTP dans la TX ouverte ;
 *  - le règlement (débit vendeur puis crédit livreur) part APRÈS le commit
 *    de `payee`, avec clés d'idempotence cod-settle:{id}:vendeur/livreur —
 *    un rejeu de confirmer-paiement reprend la saga sans double mouvement.
 */
class CodService
{
    public function __construct(
        private readonly InternalApiClient $internal,
        private readonly GeniusPayService $geniusPay,
    ) {
    }

    /**
     * Conversion plateforme→COD après attribution du livreur (Lot 3).
     *
     * Ordre final des gardes : acteur acheteur (403) → transaction
     * plateforme/achat/initiated (409 conversion_impossible) → créance COD
     * impayée du vendeur (409 creance_cod_impayee, avant tout appel externe)
     * → mission auth proposee|acceptee avec livreur (409
     * livreur_non_assigne) → tarif snapshot mission ou endpoint tarif
     * (409 tarif_livreur_introuvable / 502 tarif_livreur_indisponible) →
     * TX courte sous lockForUpdate : re-contrôle, mode_paiement=livraison
     * (trigger DBA 000008 : plateforme→livraison initiated→initiated seul),
     * création de l'encaissement assignee. Course/unicité → 409 propre.
     */
    public function convertir(string $transactionId, string $acteurId, string $communeDestination): EncaissementCod
    {
        /** @var Transaction $tx */
        $tx = Transaction::findOrFail($transactionId);

        if ($acteurId !== $tx->acheteur_id) {
            throw new CodConversionException('Seul l\'acheteur peut convertir la transaction en paiement à la livraison.', 403, 'acheteur_requis');
        }
        $this->assertConvertible($tx);

        // Gate créance COD (arbitrage chef) : avant tout appel externe —
        // acheteur → état → créance → mission → tarif. La créance ne dépend
        // que du vendeur de la transaction (requête partagée avec le gate
        // du checkout COD direct, modèle EncaissementCod).
        if (EncaissementCod::creanceImpayeeExistePourVendeur((string) $tx->vendeur_id)) {
            throw new CodConversionException('Une créance COD impayée bloque la conversion en paiement à la livraison.', 409, 'creance_cod_impayee');
        }

        try {
            $mission = $this->internal->getMissionParTransaction((string) $tx->id);
        } catch (RuntimeException|ConnectionException) {
            throw new CodConversionException('Mission livreur momentanément indisponible.', 502, 'livreur_indisponible');
        }

        $livreurId = $mission['livreur_id'] ?? null;
        // Arbitrage chef : proposee ET acceptee (livreur déjà engagé) passent ;
        // en_attente et tout autre statut restent livreur_non_assigne.
        if ($mission === null || ! in_array($mission['statut'] ?? null, ['proposee', 'acceptee'], true) || $livreurId === null || trim((string) $livreurId) === '') {
            throw new CodConversionException('Aucun livreur assigné à cette transaction.', 409, 'livreur_non_assigne');
        }
        $livreurId = (string) $livreurId;

        // Tarif : snapshot de la mission si présent, sinon forfait publié.
        $snapshotBrut = $mission['tarif_snapshot_fcfa'] ?? null;
        if ($snapshotBrut !== null && $snapshotBrut !== '') {
            if (! is_numeric($snapshotBrut) || (float) $snapshotBrut < 0) {
                throw new CodConversionException('Tarif livreur momentanément indisponible.', 502, 'tarif_livreur_indisponible');
            }
            $tarif = (int) round((float) $snapshotBrut);
        } else {
            try {
                $tarifReponse = $this->internal->getLivreurTarif($livreurId, $communeDestination);
            } catch (RuntimeException|ConnectionException) {
                throw new CodConversionException('Tarif livreur momentanément indisponible.', 502, 'tarif_livreur_indisponible');
            }
            if ($tarifReponse === null) {
                throw new CodConversionException('Aucun tarif publié par le livreur pour cette commune.', 409, 'tarif_livreur_introuvable');
            }
            $montantBrut = $tarifReponse['montant_fcfa'] ?? null;
            if (! is_numeric($montantBrut) || (float) $montantBrut < 0) {
                throw new CodConversionException('Tarif livreur momentanément indisponible.', 502, 'tarif_livreur_indisponible');
            }
            $tarif = (int) round((float) $montantBrut);
        }

        try {
            return DB::transaction(function () use ($transactionId, $livreurId, $tarif): EncaissementCod {
                /** @var Transaction $verrouillee */
                $verrouillee = Transaction::query()->lockForUpdate()->findOrFail($transactionId);
                $this->assertConvertible($verrouillee);

                if (EncaissementCod::query()->where('transaction_id', $verrouillee->id)->exists()) {
                    throw new CodConversionException('Un encaissement COD existe déjà pour cette transaction.', 409, 'conversion_impossible');
                }

                // Décomposition existante : prix snapshot + tarif (remplace
                // la part livraison actuelle), commission selon la règle en place.
                $prix = $verrouillee->prix_produit !== null
                    ? (float) $verrouillee->prix_produit
                    : max(0.0, (float) $verrouillee->montant - (float) $verrouillee->part_livraison_acheteur);
                $montantAttendu = round($prix + $tarif, 2);
                $commissionDue = round(max(0.0, (float) ($verrouillee->commission ?? 0)), 2);

                $verrouillee->update([
                    'mode_paiement' => Transaction::MODE_LIVRAISON,
                    'livreur_id' => $livreurId,
                    'part_livraison_acheteur' => $tarif,
                    'part_livreur' => $tarif,
                    'montant' => $montantAttendu,
                    'montant_total' => $montantAttendu,
                    'frais_escrow' => 0,
                    'frais_operateur' => 0,
                    'operateur' => null,
                ]);

                $enc = EncaissementCod::create([
                    'transaction_id' => $verrouillee->id,
                    'statut' => EncaissementCod::STATUT_ASSIGNEE,
                    'mode_encaissement' => EncaissementCod::MODE_DIRECT_VENDEUR,
                    'reference_presentee' => 'DJASSA-COD-'.strtoupper((string) $verrouillee->id),
                    'montant_attendu' => $montantAttendu,
                    'commission_due' => $commissionDue,
                    'part_livreur_due' => $tarif,
                    'tentatives_presentations' => 0,
                ]);

                Log::info('[COD] Transaction plateforme convertie en paiement à la livraison', [
                    'transaction_id' => $verrouillee->id,
                ]);

                return $enc;
            });
        } catch (QueryException $e) {
            // Course/unicité (23505) ou rejet du trigger de mode (23514) :
            // conversion impossible propre, jamais un 500.
            if (in_array((string) ($e->errorInfo[0] ?? ''), ['23505', '23514'], true)) {
                throw new CodConversionException('La conversion en paiement à la livraison est impossible.', 409, 'conversion_impossible');
            }
            throw $e;
        }
    }

    private function assertConvertible(Transaction $tx): void
    {
        if ($tx->mode_paiement !== Transaction::MODE_PLATEFORME
            || $tx->type !== Transaction::TYPE_ACHAT
            || $tx->escrow_status !== Transaction::ESCROW_INITIATED) {
            throw new CodConversionException('La conversion en paiement à la livraison est impossible pour cette transaction.', 409, 'conversion_impossible');
        }
    }

    /** Lecture : expiration paresseuse appliquée, parties uniquement (+ admin). */
    public function consulter(string $transactionId, string $acteurId, string $acteurRole): EncaissementCod
    {
        return DB::transaction(function () use ($transactionId, $acteurId, $acteurRole): EncaissementCod {
            [$tx, $enc] = $this->verrouiller($transactionId);
            $this->expirerSiDepassee($enc);

            $partie = $acteurId === $tx->acheteur_id
                || $acteurId === $tx->vendeur_id
                || ($tx->livreur_id !== null && $acteurId === (string) $tx->livreur_id)
                || $acteurRole === 'admin';
            if (! $partie) {
                throw new RuntimeException('Accès réservé aux parties de la transaction.', 403);
            }

            return $enc->refresh();
        });
    }

    /** assignee → presentee (livreur assigné uniquement) ; expiration +24 h, tentative++. */
    public function presenter(string $transactionId, string $acteurId): EncaissementCod
    {
        return DB::transaction(function () use ($transactionId, $acteurId): EncaissementCod {
            [$tx, $enc] = $this->verrouiller($transactionId);
            $this->expirerSiDepassee($enc);

            $this->assertActeur($tx->livreur_id !== null && $acteurId === (string) $tx->livreur_id, 'Seul le livreur assigné peut présenter l\'encaissement.');
            $this->assertStatut($enc, EncaissementCod::STATUT_ASSIGNEE);

            if ($enc->tentatives_presentations >= EncaissementCod::MAX_TENTATIVES) {
                $enc->update(['statut' => EncaissementCod::STATUT_ECHOUEE, 'presentee_at' => null, 'presentee_expire_at' => null]);
                throw new RuntimeException('Nombre maximal de présentations atteint.', 409);
            }

            $enc->update([
                'statut' => EncaissementCod::STATUT_PRESENTEE,
                'presentee_at' => now(),
                'presentee_expire_at' => now()->addHours(24),
                'tentatives_presentations' => $enc->tentatives_presentations + 1,
            ]);

            return $enc->refresh();
        });
    }

    /** presentee → confirmee_acheteur (acheteur uniquement, référence MM unique). */
    public function confirmerReception(string $transactionId, string $acteurId, string $referenceMobileMoney, string $operateur): EncaissementCod
    {
        try {
            return DB::transaction(function () use ($transactionId, $acteurId, $referenceMobileMoney, $operateur): EncaissementCod {
                [$tx, $enc] = $this->verrouiller($transactionId);
                $this->expirerSiDepassee($enc);

                $this->assertActeur($acteurId === $tx->acheteur_id, 'Seul l\'acheteur peut confirmer la réception du paiement.');
                $this->assertStatut($enc, EncaissementCod::STATUT_PRESENTEE);

                // Unicité métier vérifiée sous verrou ; l'index partiel DB
                // reste le filet de sécurité concurrent (catch ci-dessous).
                $doublon = EncaissementCod::query()
                    ->where('reference_mobile_money', $referenceMobileMoney)
                    ->whereKeyNot($enc->id)
                    ->exists();
                if ($doublon) {
                    throw new RuntimeException('Cette référence Mobile Money est déjà utilisée.', 422);
                }

                $enc->update([
                    'statut' => EncaissementCod::STATUT_CONFIRMEE_ACHETEUR,
                    'reference_mobile_money' => $referenceMobileMoney,
                    'operateur' => $operateur,
                    'confirmee_acheteur_at' => now(),
                    'confirmee_acheteur_par' => $acteurId,
                ]);

                return $enc->refresh();
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505' && str_contains($e->getMessage(), 'reference_mm')) {
                throw new RuntimeException('Cette référence Mobile Money est déjà utilisée.', 422);
            }
            throw $e;
        }
    }

    /**
     * confirmee_acheteur → payee (vendeur uniquement, montant_recue = attendu
     * au centime), puis règlement saga APRÈS le commit.
     *
     * Rejeu sur `payee` déjà acquis : même montant exigé, règlement rejoué
     * avec les mêmes clés (aucun double débit/crédit).
     *
     * @return array{encaissement: EncaissementCod, reglement: string} reglement: regle|creance|en_attente
     */
    public function confirmerPaiement(string $transactionId, string $acteurId, string $montantRecue): array
    {
        $resultat = DB::transaction(function () use ($transactionId, $acteurId, $montantRecue): array {
            [$tx, $enc] = $this->verrouiller($transactionId);
            $this->expirerSiDepassee($enc);

            $this->assertActeur($acteurId === $tx->vendeur_id, 'Seul le vendeur peut confirmer l\'encaissement du paiement.');

            // Comparaison exacte en centimes (bcmath) — aucun cast flottant (P1-2).
            if ($this->geniusPay->fcfaVersCentimesExact($montantRecue) !== $this->geniusPay->fcfaVersCentimesExact((string) $enc->montant_attendu)) {
                throw new RuntimeException('Le montant reçu ne correspond pas au montant attendu.', 422);
            }

            if ($enc->statut === EncaissementCod::STATUT_PAYEE) {
                return ['transaction' => $tx, 'encaissement' => $enc, 'rejeu' => true];
            }

            $this->assertStatut($enc, EncaissementCod::STATUT_CONFIRMEE_ACHETEUR);

            $enc->update([
                'statut' => EncaissementCod::STATUT_PAYEE,
                'montant_recue' => $enc->montant_attendu,
                'confirmee_vendeur_at' => now(),
                'confirmee_vendeur_par' => $acteurId,
                'payee_at' => now(),
            ]);

            return ['transaction' => $tx, 'encaissement' => $enc->refresh(), 'rejeu' => false];
        });

        // Hors transaction ouverte : débit vendeur puis crédit livreur.
        $reglement = $this->regler($resultat['encaissement'], $resultat['transaction']);

        return ['encaissement' => $resultat['encaissement']->refresh(), 'reglement' => $reglement];
    }

    /** presentee → refusee_porte (acheteur uniquement, terminal). */
    public function refuserPorte(string $transactionId, string $acteurId, string $motif, ?string $motifLibre): EncaissementCod
    {
        return DB::transaction(function () use ($transactionId, $acteurId, $motif, $motifLibre): EncaissementCod {
            [$tx, $enc] = $this->verrouiller($transactionId);
            $this->expirerSiDepassee($enc);

            $this->assertActeur($acteurId === $tx->acheteur_id, 'Seul l\'acheteur peut refuser la livraison à la porte.');
            $this->assertStatut($enc, EncaissementCod::STATUT_PRESENTEE);

            $enc->update([
                'statut' => EncaissementCod::STATUT_REFUSEE_PORTE,
                'refusee_at' => now(),
                'motif_refus' => $motif,
                'motif_refus_libre' => $motifLibre !== null ? mb_substr($motifLibre, 0, 255) : null,
            ]);

            return $enc->refresh();
        });
    }

    /** Projetion API minimale : jamais la référence Mobile Money en clair. */
    public function resume(EncaissementCod $enc): array
    {
        $enc->loadMissing('transaction');
        $tx = $enc->transaction;

        return [
            'id' => $enc->id,
            'transaction_id' => $enc->transaction_id,
            'statut' => $enc->statut,
            'mode_encaissement' => $enc->mode_encaissement,
            'mode_paiement' => $tx?->mode_paiement,
            'reference_presentee' => $enc->reference_presentee,
            'operateur' => $enc->operateur,
            'montant_attendu' => $enc->montant_attendu !== null ? (string) $enc->montant_attendu : null,
            'montant_recue' => $enc->montant_recue !== null ? (string) $enc->montant_recue : null,
            'commission_due' => (string) $enc->commission_due,
            'part_livreur_due' => (string) $enc->part_livreur_due,
            'tentatives_presentations' => (int) $enc->tentatives_presentations,
            'presentee_at' => $enc->presentee_at?->toIso8601String(),
            'presentee_expire_at' => $enc->presentee_expire_at?->toIso8601String(),
            'confirmee_acheteur_at' => $enc->confirmee_acheteur_at?->toIso8601String(),
            'confirmee_vendeur_at' => $enc->confirmee_vendeur_at?->toIso8601String(),
            'payee_at' => $enc->payee_at?->toIso8601String(),
            'refusee_at' => $enc->refusee_at?->toIso8601String(),
            'motif_refus' => $enc->motif_refus,
            'regle_mode' => $enc->regle_mode,
            'reglee_at' => $enc->reglee_at?->toIso8601String(),
            'regle_reference' => $enc->regle_reference,
            'acheteur_id' => $tx?->acheteur_id,
            'vendeur_id' => $tx?->vendeur_id,
            'livreur_id' => $tx?->livreur_id,
        ];
    }

    /**
     * Règlement saga (appelé HORS transaction PG, pattern payout existant) :
     *  1. débit wallet vendeur (commission_due + part_livreur_due) — clé
     *     `cod-settle:{encaissement_id}:vendeur` ;
     *  2. crédit wallet livreur (part_livreur_due) — clé symétrique, seulement
     *     après un débit vendeur réussi (le vendeur a encaissé la part
     *     livraison à la porte) ;
     *  3. marquage regle_mode/reglee_at en TX courte.
     *
     * Échec du débit (422 solde insuffisant) : `payee` reste acquis, la
     * créance est tracée par regle_mode/reglee_at NULL (gate checkout COD),
     * aucun crédit livreur. Erreur inconnue : règlement `en_attente`,
     * reprise par rejeu de confirmer-paiement (clés idempotentes).
     */
    private function regler(EncaissementCod $enc, Transaction $tx): string
    {
        $enc->refresh();
        if ($enc->reglee_at !== null) {
            return 'regle';
        }

        $commission = round((float) $enc->commission_due, 2);
        $partLivreur = round((float) $enc->part_livreur_due, 2);
        $totalDu = round($commission + $partLivreur, 2);

        if ($totalDu <= 0) {
            $this->marquerRegle($enc, EncaissementCod::REGLE_RENONCEE, null);

            return 'regle';
        }

        try {
            $this->internal->debitWallet(
                (string) $tx->vendeur_id,
                $totalDu,
                'cod-settle:'.$enc->id.':vendeur',
                (string) $tx->id,
                'encaissement_cod',
                (string) $enc->id,
            );
        } catch (RuntimeException $e) {
            if ($e->getCode() === 422) {
                Log::warning('[COD] Règlement vendeur refusé : créance COD tracée', [
                    'encaissement_id' => $enc->id,
                    'transaction_id' => $tx->id,
                ]);

                return 'creance';
            }
            Log::error('[COD] Règlement vendeur en attente (erreur inconnue)', [
                'encaissement_id' => $enc->id,
                'transaction_id' => $tx->id,
                'error' => $e->getMessage(),
            ]);

            return 'en_attente';
        }

        if ($partLivreur > 0 && $tx->livreur_id !== null) {
            try {
                $this->internal->creditWallet(
                    (string) $tx->livreur_id,
                    $partLivreur,
                    'cod-settle:'.$enc->id.':livreur',
                    'credit',
                    (string) $tx->id,
                    'encaissement_cod',
                    (string) $enc->id,
                );
            } catch (RuntimeException $e) {
                // Débit vendeur déjà passé (idempotent au rejeu) : la reprise
                // rejouera débit (sans effet) puis ce crédit, même clé.
                Log::error('[COD] Crédit livreur en attente', [
                    'encaissement_id' => $enc->id,
                    'transaction_id' => $tx->id,
                    'error' => $e->getMessage(),
                ]);

                return 'en_attente';
            }
        }

        $this->marquerRegle($enc, EncaissementCod::REGLE_WALLET_DEBIT, 'cod-settle:'.$enc->id.':vendeur');

        return 'regle';
    }

    private function marquerRegle(EncaissementCod $enc, string $mode, ?string $reference): void
    {
        DB::transaction(function () use ($enc, $mode, $reference): void {
            /** @var EncaissementCod $verrouille */
            $verrouille = EncaissementCod::query()->lockForUpdate()->findOrFail($enc->id);
            if ($verrouille->reglee_at === null) {
                $verrouille->update([
                    'regle_mode' => $mode,
                    'reglee_at' => now(),
                    'regle_reference' => $reference,
                ]);
            }
        });
    }

    /**
     * Verrouillage transaction puis encaissement (ordre constant anti-deadlock).
     *
     * @return array{0: Transaction, 1: EncaissementCod}
     */
    private function verrouiller(string $transactionId): array
    {
        /** @var Transaction $tx */
        $tx = Transaction::query()->lockForUpdate()->findOrFail($transactionId);

        /** @var ?EncaissementCod $enc */
        $enc = EncaissementCod::query()->lockForUpdate()->where('transaction_id', $tx->id)->first();
        if ($enc === null) {
            throw new RuntimeException('Aucun encaissement COD pour cette transaction.', 404);
        }

        return [$tx, $enc];
    }

    /** Expiration paresseuse : presentee expirée → assignee (<3) ou echouee (=3). */
    private function expirerSiDepassee(EncaissementCod $enc): void
    {
        if ($enc->statut !== EncaissementCod::STATUT_PRESENTEE
            || $enc->presentee_expire_at === null
            || ! $enc->presentee_expire_at->isPast()) {
            return;
        }

        $enc->update([
            'statut' => $enc->tentatives_presentations < EncaissementCod::MAX_TENTATIVES
                ? EncaissementCod::STATUT_ASSIGNEE
                : EncaissementCod::STATUT_ECHOUEE,
            'presentee_at' => null,
            'presentee_expire_at' => null,
        ]);
    }

    private function assertActeur(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new RuntimeException($message, 403);
        }
    }

    private function assertStatut(EncaissementCod $enc, string $attendu): void
    {
        if ($enc->statut !== $attendu) {
            throw new RuntimeException('Transition COD impossible depuis le statut '.$enc->statut.'.', 409);
        }
    }
}
