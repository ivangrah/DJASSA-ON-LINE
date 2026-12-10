<?php

namespace App\Services;

use App\Http\Resources\TransactionResource;
use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Séquestre & PIN — aucun accès direct aux modèles des autres domaines (Phase 2 §4).
 * Les effets cross-domaines passent par InternalApiClient (HTTP signé) et
 * RedisStreamPublisher (événements), avec le PIN jamais exposé hors du service.
 */
class EscrowService
{
    public function __construct(
        private readonly GeniusPayService $geniusPay,
        private readonly InternalApiClient $internal,
        private readonly RedisStreamPublisher $events,
    ) {
    }

    public function genererPin(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    /** Longueur minimale du pepper, alignée sur le contrôle de démarrage (AppServiceProvider). */
    private const PIN_PEPPER_MIN_LENGTH = 32;

    /**
     * Pepper serveur du PIN, ou null s'il est absent/trop court (< 32 car.).
     * Source unique du seuil pour le mint comme pour la vérification.
     */
    private function pinPepperValide(): ?string
    {
        $pepper = (string) config('services.security.pin_pepper', '');

        return strlen($pepper) >= self::PIN_PEPPER_MIN_LENGTH ? $pepper : null;
    }

    /**
     * Pepper exigé avant toute création (mint) de PIN : fail-closed, jamais
     * de hachage sans pepper. Code 500 : erreur de configuration, pas un
     * état métier (les appelants webhook la laissent remonter pour rejeu).
     */
    private function pinPepperOuException(): string
    {
        $pepper = $this->pinPepperValide();
        if ($pepper === null) {
            throw new RuntimeException(
                'PIN_PEPPER absent ou trop court ('.self::PIN_PEPPER_MIN_LENGTH.' caractères minimum) : génération du PIN refusée.',
                500,
            );
        }

        return $pepper;
    }

    /** Hachage bcrypt + pepper serveur (jamais de PIN en clair en base). */
    private function hashPin(string $pin): string
    {
        return Hash::make($pin.$this->pinPepperOuException());
    }

    /**
     * Vérification avec pepper OBLIGATOIRE : sans pepper valide (>= 32 car.),
     * la vérification échoue toujours (aucun repli sur un hash sans pepper).
     */
    private function checkPin(string $pin, string $hash): bool
    {
        $pepper = $this->pinPepperValide();
        if ($pepper === null) {
            return false;
        }

        return Hash::check($pin.$pepper, $hash);
    }

    /** Clé de limitation par IP : jamais l'IP en clair dans la clé de cache. */
    private function ipThrottleKey(?string $ip): ?string
    {
        return $ip === null ? null : 'pin-verify|'.hash('sha256', $ip);
    }

    /**
     * initiated → held ; génère le PIN haché. Retourne le PIN en clair UNE seule fois.
     *
     * Transaction courte avec verrou : l'état relu en base fait foi (jamais
     * l'instance éventuellement périmée de l'appelant), le pepper est exigé
     * AVANT toute génération, et les effets externes (HTTP interne,
     * événement) partent après le commit — aucun réseau sous verrou.
     */
    public function marquerHeld(Transaction $transaction): ?string
    {
        $resultat = DB::transaction(function () use ($transaction): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($tx->escrow_status === Transaction::ESCROW_HELD) {
                return ['pin' => null, 'transaction' => $tx];
            }
            if ($tx->escrow_status !== Transaction::ESCROW_INITIATED) {
                throw new RuntimeException('État incompatible avec la retenue des fonds ('.$tx->escrow_status.').');
            }

            // Fail-closed au mint : exception avant toute création de PIN.
            $this->pinPepperOuException();
            $pin = $this->genererPin();
            $tx->update([
                'escrow_status' => Transaction::ESCROW_HELD,
                'pin_hash' => $this->hashPin($pin),
                'pin_attempts' => 0,
                'held_at' => now(),
            ]);

            return ['pin' => $pin, 'transaction' => $tx->refresh()];
        });

        $tx = $resultat['transaction'];
        if ($resultat['pin'] === null) {
            return null;
        }

        if ($tx->article_id) {
            $this->internal->setArticleStatut($tx->article_id, 'reserved');
        }

        // Le PIN n'est PAS publié : il reste confiné dans ce service (D4).
        $this->events->publish('escrow.held', [
            'transaction_id' => $tx->id,
            'reference' => $tx->geniuspay_ref,
            'montant' => (string) $tx->montant,
            'user_id' => $tx->acheteur_id,
            'acheteur_id' => $tx->acheteur_id,
            'vendeur_id' => $tx->vendeur_id,
        ]);

        return $resultat['pin'];
    }

    /**
     * Marque la remise comme obligatoire avant toute libération (mission livreur
     * attribuée). Idempotent : un second appel ne change rien.
     */
    public function marquerRemiseRequise(Transaction $transaction): Transaction
    {
        if ($transaction->remise_requise) {
            return $transaction;
        }

        $transaction->update(['remise_requise' => true]);

        return $transaction->refresh();
    }

    /**
     * Enregistre la preuve de remise. Idempotent : une remise déjà confirmée
     * n'est jamais réécrite ni republiée. Refusé si la transaction est annulée
     * (échec de paiement) ou remboursée.
     */
    public function confirmerRemise(Transaction $transaction): Transaction
    {
        return DB::transaction(function () use ($transaction): Transaction {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if (in_array($tx->escrow_status, [Transaction::ESCROW_REFUNDED, Transaction::ESCROW_FAILED], true)) {
                throw new RuntimeException('Transaction annulée ou remboursée : la remise ne peut plus être confirmée.', 409);
            }
            if ($tx->remise_confirmee_at !== null) {
                return $tx; // idempotent : aucun second événement
            }

            $tx->update(['remise_confirmee_at' => now()]);

            $this->events->publish('escrow.delivery_confirmed', [
                'transaction_id' => $tx->id,
                'reference' => $tx->geniuspay_ref,
                'livreur_id' => $tx->livreur_id,
                'remise_confirmee_at' => $tx->remise_confirmee_at?->toIso8601String(),
                'user_id' => $tx->vendeur_id,
                'acheteur_id' => $tx->acheteur_id,
                'vendeur_id' => $tx->vendeur_id,
            ]);

            return $tx->refresh();
        });
    }

    /**
     * held → disputed : ouvre un litige SANS jamais libérer de fonds.
     *
     * Idempotent : une transaction déjà en litige (ou terminale) n'est pas
     * modifiée et la méthode retourne null. Le verrou de ligne empêche deux
     * passages concurrents (cron + arbitrage) d'ouvrir deux fois le litige.
     */
    public function ouvrirLitige(Transaction $transaction, string $motif): ?Transaction
    {
        return DB::transaction(function () use ($transaction, $motif): ?Transaction {
            /** @var ?Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->find($transaction->id);
            if ($tx === null || $tx->escrow_status !== Transaction::ESCROW_HELD || ! $tx->peutTransitionnerVers(Transaction::ESCROW_DISPUTED)) {
                return null;
            }

            $tx->update([
                'escrow_status' => Transaction::ESCROW_DISPUTED,
                'disputed_at' => now(),
                'motif_litige' => mb_substr($motif, 0, 160),
            ]);

            $this->events->publish('escrow.disputed', [
                'transaction_id' => $tx->id,
                'reference' => $tx->geniuspay_ref,
                'motif' => $tx->motif_litige,
                'montant' => (string) $tx->montant,
                'user_id' => $tx->acheteur_id,
                'acheteur_id' => $tx->acheteur_id,
                'vendeur_id' => $tx->vendeur_id,
            ]);

            return $tx->refresh();
        });
    }

    /** Vérifie le PIN du vendeur et libère les fonds. $ip est optionnelle (appels internes signés). */
    public function verifierPin(Transaction $transaction, string $vendeurId, string $pin, ?string $ip = null): Transaction
    {
        $throttleKey = $this->ipThrottleKey($ip);
        if ($throttleKey !== null && RateLimiter::tooManyAttempts($throttleKey, (int) config('services.security.pin_ip_attempts', 5))) {
            throw new RuntimeException('Trop de tentatives de PIN depuis cette adresse. Réessayez plus tard.', 429);
        }

        $resultat = DB::transaction(function () use ($transaction, $vendeurId, $pin, $throttleKey): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($tx->vendeur_id !== $vendeurId) {
                throw new RuntimeException('Seul le vendeur de la transaction peut valider le code PIN.');
            }
            if ($tx->escrow_status === Transaction::ESCROW_RELEASED) {
                // Idempotent : la libération est déjà committée, mais les
                // crédits wallet sont rejoués hors transaction ci-dessous
                // (clé unique par transaction/bénéficiaire/rôle côté auth :
                // aucun double crédit si la première réponse s'est perdue).
                [$partVendeurIdem, $partLivreurIdem] = $this->repartitionEffective($tx);
                $creditsIdem = [];
                if ($partVendeurIdem > 0) {
                    $creditsIdem[] = ['user_id' => $tx->vendeur_id, 'montant' => $partVendeurIdem, 'role' => Reversement::ROLE_VENDEUR];
                }
                if ($tx->livreur_id !== null && $partLivreurIdem > 0) {
                    $creditsIdem[] = ['user_id' => (string) $tx->livreur_id, 'montant' => $partLivreurIdem, 'role' => Reversement::ROLE_LIVREUR];
                }

                return ['transaction' => $tx, 'credits' => $creditsIdem];
            }
            if ($tx->escrow_status !== Transaction::ESCROW_HELD) {
                throw new RuntimeException('Les fonds ne sont pas bloqués (statut : '.$tx->escrow_status.').');
            }
            // Aucun déblocage sans preuve de remise quand une mission livreur existe.
            if ($tx->remise_requise && $tx->remise_confirmee_at === null) {
                throw new RuntimeException('Remise non confirmée : la libération des fonds est impossible avant confirmation de la livraison.', 409);
            }
            if ($tx->pin_attempts >= Transaction::PIN_MAX_TENTATIVES) {
                throw new RuntimeException('Code PIN bloqué après 5 tentatives erronées.', 423);
            }
            if (! $tx->pin_hash || ! $this->checkPin($pin, $tx->pin_hash)) {
                $tx->increment('pin_attempts');
                if ($throttleKey !== null) {
                    RateLimiter::hit($throttleKey, (int) config('services.security.pin_ip_decay_seconds', 900));
                }
                $tentatives = $tx->refresh()->pin_attempts;
                throw new RuntimeException(sprintf('Code PIN incorrect (%d/%d tentatives).', $tentatives, Transaction::PIN_MAX_TENTATIVES));
            }

            if (! $this->geniusPay->releaseFunds($tx->geniuspay_ref ?? ('LOCAL-'.$tx->id))) {
                throw new RuntimeException('GeniusPay n’a pas confirmé la libération des fonds.');
            }

            // Répartition figée à la création : les frais F ont déjà été payés par
            // l'acheteur (T = N + F) et ne sont jamais déduits une seconde fois.
            // Un remboursement partiel antérieur réduit d'abord la part du vendeur.
            [$partVendeur, $partLivreur, $commission] = $this->repartitionEffective($tx);

            $tx->update([
                'escrow_status' => Transaction::ESCROW_RELEASED,
                'released_at' => now(),
                'commission_encaissee' => $commission, // comptabilisée seulement à la libération
            ]);

            // Les crédits wallet partent APRÈS le commit (saga, aucun HTTP
            // dans une transaction PG ouverte pour l'argent) : la liste est
            // retournée par la transaction et rejouée à l'identique si la
            // libération est déjà committée — auth déduplique par clé.
            $credits = [];
            if ($partVendeur > 0) {
                $credits[] = ['user_id' => $tx->vendeur_id, 'montant' => $partVendeur, 'role' => Reversement::ROLE_VENDEUR];
            }
            if ($tx->livreur_id !== null && $partLivreur > 0) {
                $credits[] = ['user_id' => (string) $tx->livreur_id, 'montant' => $partLivreur, 'role' => Reversement::ROLE_LIVREUR];
            }

            if ($tx->article_id) {
                $this->internal->setArticleStatut($tx->article_id, 'sold');
            }
            if ($tx->offre_troc_id) {
                $this->internal->completeOffre($tx->offre_troc_id);
            }
            $this->events->publish('escrow.released', [
                'transaction_id' => $tx->id,
                'vendeur_id' => $tx->vendeur_id,
                'montant' => (string) $tx->montant,
                'montant_bloque' => (string) $tx->montant,
                'part_vendeur' => (string) $partVendeur,
                'part_livreur' => (string) $partLivreur,
                'commission' => (string) $commission,
                'rembourse' => (string) $tx->rembourse,
                'article_id' => $tx->article_id,
                'offre_troc_id' => $tx->offre_troc_id,
                'user_id' => $tx->vendeur_id,
                'acheteur_id' => $tx->acheteur_id,
                'vendeur_id' => $tx->vendeur_id,
            ]);

            return ['transaction' => $tx->refresh(), 'credits' => $credits];
        });

        // Hors transaction ouverte : crédit wallet idempotent par
        // (transaction, bénéficiaire, rôle). Si cet appel échoue, la
        // libération reste committée et un rejeu du PIN la complète —
        // jamais un second crédit (ledger auth).
        $tx = $resultat['transaction'];
        foreach ($resultat['credits'] as $credit) {
            $this->internal->creditWallet(
                $credit['user_id'],
                $credit['montant'],
                'escrow-release:'.$tx->id.':'.$credit['role'],
                'credit',
                $tx->id,
                'transaction',
                $tx->id,
            );
        }

        return $tx;
    }

    /**
     * Arbitrage admin d'un litige : disputed → released, sans PIN.
     *
     * Même patron que verifierPin : verrou de ligne sur l'état relu en base,
     * releaseFunds GeniusPay avant transition (échec = aucun changement
     * d'état), répartition effective figée, puis effets APRÈS le commit
     * (statut article, offre de troc, événement, crédits wallet idempotents
     * par clé escrow-release:{transaction}:{role}). Un rejeu sur une
     * transaction déjà released ne rappelle jamais GeniusPay et ne republie
     * jamais l'événement : seuls les crédits wallet sont rejoués, dédupliqués
     * côté auth par leur clé. Le motif_litige d'origine n'est jamais écrasé.
     *
     * Idempotence par état + clés wallet déterministes (escrow-release:{tx}:{role}) ;
     * la clé client est exigée mais NON persistée ni détectée en réemploi
     * cross-transaction — réserve d'audit tracée, stockage dédié en lot pré-prod
     * séparé. Un rejeu sur transaction déjà libérée répond 200 idempotent sans
     * second appel GeniusPay.
     *
     * @return array{statut: string, idempotent: bool, transaction: array<string, mixed>}
     */
    public function libererParArbitrageAdmin(Transaction $transaction, string $motif, string $idempotencyKey, ?string $acteurId = null): array
    {
        if ($idempotencyKey === '') {
            throw new RuntimeException('Clé d’idempotence obligatoire pour une libération par arbitrage administratif.');
        }

        $motifArbitrage = mb_substr($motif, 0, 255);

        $resultat = DB::transaction(function () use ($transaction): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($tx->escrow_status === Transaction::ESCROW_RELEASED) {
                // Rejeu idempotent : la libération est déjà committée, les
                // crédits wallet sont rejoués hors transaction ci-dessous
                // (même liste que la branche released de verifierPin).
                [$partVendeurIdem, $partLivreurIdem, $commissionIdem] = $this->repartitionEffective($tx);
                $creditsIdem = [];
                if ($partVendeurIdem > 0) {
                    $creditsIdem[] = ['user_id' => $tx->vendeur_id, 'montant' => $partVendeurIdem, 'role' => Reversement::ROLE_VENDEUR];
                }
                if ($tx->livreur_id !== null && $partLivreurIdem > 0) {
                    $creditsIdem[] = ['user_id' => (string) $tx->livreur_id, 'montant' => $partLivreurIdem, 'role' => Reversement::ROLE_LIVREUR];
                }

                return [
                    'transaction' => $tx,
                    'credits' => $creditsIdem,
                    'transitionne' => false,
                    'idempotent' => true,
                    'part_vendeur' => $partVendeurIdem,
                    'part_livreur' => $partLivreurIdem,
                    'commission' => $commissionIdem,
                ];
            }

            if ($tx->escrow_status !== Transaction::ESCROW_DISPUTED) {
                throw new RuntimeException('Seul un séquestre disputé peut être libéré par arbitrage administratif', 409);
            }
            if (! $tx->peutTransitionnerVers(Transaction::ESCROW_RELEASED)) {
                throw new RuntimeException('Seul un séquestre disputé peut être libéré par arbitrage administratif', 409);
            }
            // Aucun déblocage sans preuve de remise quand une mission livreur existe.
            if ($tx->remise_requise && $tx->remise_confirmee_at === null) {
                throw new RuntimeException('Remise non confirmée : la libération des fonds est impossible avant confirmation de la livraison.', 409);
            }

            if (! $this->geniusPay->releaseFunds($tx->geniuspay_ref ?? ('LOCAL-'.$tx->id))) {
                throw new RuntimeException('GeniusPay n’a pas confirmé la libération des fonds.');
            }

            [$partVendeur, $partLivreur, $commission] = $this->repartitionEffective($tx);

            $tx->update([
                'escrow_status' => Transaction::ESCROW_RELEASED,
                'released_at' => now(),
                'commission_encaissee' => $commission, // comptabilisée seulement à la libération
                // motif_litige volontairement inchangé : trace du litige d'origine.
            ]);

            $credits = [];
            if ($partVendeur > 0) {
                $credits[] = ['user_id' => $tx->vendeur_id, 'montant' => $partVendeur, 'role' => Reversement::ROLE_VENDEUR];
            }
            if ($tx->livreur_id !== null && $partLivreur > 0) {
                $credits[] = ['user_id' => (string) $tx->livreur_id, 'montant' => $partLivreur, 'role' => Reversement::ROLE_LIVREUR];
            }

            return [
                'transaction' => $tx->refresh(),
                'credits' => $credits,
                'transitionne' => true,
                'idempotent' => false,
                'part_vendeur' => $partVendeur,
                'part_livreur' => $partLivreur,
                'commission' => $commission,
            ];
        });

        $tx = $resultat['transaction'];

        if ($resultat['transitionne']) {
            // Hors transaction ouverte : effets cross-domaines après commit,
            // comme verifierPin — un échec ici ne rollbacke pas la libération
            // committée, un rejeu idempotent la complète.
            if ($tx->article_id) {
                $this->internal->setArticleStatut($tx->article_id, 'sold');
            }
            if ($tx->offre_troc_id) {
                $this->internal->completeOffre($tx->offre_troc_id);
            }
            $this->events->publish('escrow.released', [
                'transaction_id' => $tx->id,
                'vendeur_id' => $tx->vendeur_id,
                'montant' => (string) $tx->montant,
                'montant_bloque' => (string) $tx->montant,
                'part_vendeur' => (string) $resultat['part_vendeur'],
                'part_livreur' => (string) $resultat['part_livreur'],
                'commission' => (string) $resultat['commission'],
                'rembourse' => (string) $tx->rembourse,
                'article_id' => $tx->article_id,
                'offre_troc_id' => $tx->offre_troc_id,
                'user_id' => $tx->vendeur_id,
                'acheteur_id' => $tx->acheteur_id,
                'liberation' => 'arbitrage_admin',
                'admin_id' => $acteurId,
            ]);

            // Journal de sécurité uniquement sur la transition réelle :
            // le rejeu idempotent ne bouge pas d'argent.
            SecurityLog::event('escrow.admin_force_release', [
                'transaction_id' => $tx->id,
                'admin_id' => $acteurId,
                'motif' => $motifArbitrage,
                'idempotent' => $resultat['idempotent'],
                'idempotency_key_hash' => hash('sha256', $idempotencyKey),
            ], 'warning');
        }

        // Crédit wallet idempotent par (transaction, bénéficiaire, rôle),
        // rejoué à l'identique sur le rejeu — jamais un second crédit (ledger auth).
        foreach ($resultat['credits'] as $credit) {
            $this->internal->creditWallet(
                $credit['user_id'],
                $credit['montant'],
                'escrow-release:'.$tx->id.':'.$credit['role'],
                'credit',
                $tx->id,
                'transaction',
                $tx->id,
            );
        }

        return [
            'statut' => Transaction::ESCROW_RELEASED,
            'idempotent' => $resultat['idempotent'],
            'transaction' => TransactionResource::make($tx->refresh())->resolve(),
        ];
    }

    /**
     * Part du vendeur : P − C − Lv. Figée à la création ; recalculée pour les
     * anciennes lignes qui n'ont pas encore les champs financiers.
     */
    private function partVendeur(Transaction $tx): float
    {
        if ($tx->part_vendeur !== null) {
            return max(0.0, (float) $tx->part_vendeur);
        }

        $prix = (float) ($tx->prix_produit ?? $tx->montant);

        return max(0.0, $prix - (float) $tx->commission - (float) $tx->part_livraison_vendeur);
    }

    /** Part du livreur : L seulement si une mission livreur existe sur la transaction. */
    private function partLivreur(Transaction $tx): float
    {
        if ($tx->livreur_id === null) {
            return 0.0;
        }
        if ($tx->part_livreur !== null) {
            return max(0.0, (float) $tx->part_livreur);
        }

        return max(0.0, (float) $tx->part_livraison_acheteur + (float) $tx->part_livraison_vendeur);
    }

    /**
     * Répartition effective à la libération : une somme déjà remboursée à
     * l'acheteur ne peut pas être versée en plus aux bénéficiaires.
     * Le vendeur absorbe d'abord, puis le livreur, puis la commission, de sorte
     * que N = versé vendeur + versé livreur + commission + remboursé.
     *
     * @return array{0: float, 1: float, 2: float} [vendeur, livreur, commission]
     */
    private function repartitionEffective(Transaction $tx): array
    {
        $vendeur = $this->partVendeur($tx);
        $livreur = $this->partLivreur($tx);
        $commission = max(0.0, (float) $tx->commission);
        $aRembourser = max(0.0, (float) $tx->rembourse);

        $pris = min($vendeur, $aRembourser);
        $vendeur -= $pris;
        $aRembourser -= $pris;

        $pris = min($livreur, $aRembourser);
        $livreur -= $pris;
        $aRembourser -= $pris;

        $commission -= min($commission, $aRembourser);

        return [round($vendeur, 2), round($livreur, 2), round($commission, 2)];
    }

    /** Clé du verrou consultatif PostgreSQL sérialisant les mouvements de trésorerie. */
    private const TRESORERIE_LOCK_KEY = 780000;

    /**
     * Rembourse l'acheteur depuis le séquestre (`held`/`disputed`) ou depuis la
     * trésorerie plateforme après distribution (`released`).
     *
     * Règles :
     *  - jamais plus que les fonds réellement disponibles ;
     *  - depuis le séquestre : partiel sans changement d'état si la commande
     *    continue, total → `refunded` ;
     *  - après distribution : aucun solde négatif fictif, la trésorerie est
     *    dérivée des commissions encaissées moins les remboursements engagés ;
     *    insuffisante → refus (traitement manuel, jamais de dette inventée) ;
     *  - les frais GeniusPay F ne sont jamais déduits : le séquestre ne
     *    contient que N (T = N + F), aucune double déduction possible ;
     *  - idempotence par clé : un rejeu d'un remboursement terminé ne rappelle
     *    jamais GeniusPay ; une `demande` orpheline (crash après commit de
     *    l'intention) est reprise avec la même clé, jamais en double.
     *
     * @return array{statut: string, idempotent: bool, remboursement: array<string, mixed>, transaction: array<string, mixed>}
     */
    public function rembourser(
        Transaction $transaction,
        string $montant,
        string $motif,
        string $idempotencyKey,
        ?string $acteurId = null,
        ?string $imputabilite = null,
    ): array {
        // P1-2 : montant décimal exact converti en centimes bcmath à la
        // frontière ; le corps conserve ses calculs existants sur le
        // montant ainsi borné (≤ 2 décimales, conversion unique).
        $centimes = $this->geniusPay->fcfaVersCentimesExact($montant);
        $montant = $centimes / 100;

        if ($idempotencyKey === '') {
            throw new RuntimeException('Clé d’idempotence obligatoire pour un remboursement.');
        }
        if ($centimes <= 0) {
            throw new RuntimeException('Le montant remboursé doit être strictement positif.');
        }
        if ($imputabilite !== null && ! in_array($imputabilite, ['vendeur', 'acheteur'], true)) {
            throw new RuntimeException('Imputabilité invalide (vendeur ou acheteur attendu).');
        }

        // Phase A (tx courte) : intention `demande` COMMITTÉE avant tout
        // appel réseau (même patron que payerBeneficiaires). La ligne survit
        // à un crash ou un échec externe : la trace n'est jamais perdue dans
        // un rollback. Le verrou consultatif trésorerie ne vit que le temps
        // de cette phase ; la phase A suivante voit la demande déjà engagée
        // (tresorerieDisponible compte `demande`), jamais deux fois le solde.
        $phaseA = DB::transaction(function () use ($transaction, $montant, $motif, $idempotencyKey, $acteurId, $imputabilite): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            // Rejeu de la même clé : résultat figé, aucun second appel
            // GeniusPay — sauf `demande` orpheline d'un crash entre la phase
            // A et la phase C, reprise ci-dessous avec la même clé (le
            // fournisseur déduplique par Idempotency-Key).
            $existing = Remboursement::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                if ($existing->transaction_id !== $tx->id) {
                    throw new RuntimeException('Clé d’idempotence déjà utilisée pour une autre transaction.');
                }
                if ($existing->statut !== Remboursement::STATUT_DEMANDE) {
                    return [
                        'termine' => [
                            'statut' => $existing->statut,
                            'idempotent' => true,
                            'remboursement' => $existing->toArray(),
                            'transaction' => $tx->refresh()->toArray(),
                        ],
                    ];
                }

                return ['remboursement_id' => $existing->id, 'transaction_id' => $tx->id, 'reference' => $tx->geniuspay_ref ?? ('LOCAL-'.$tx->id)];
            }

            if (in_array($tx->escrow_status, [Transaction::ESCROW_HELD, Transaction::ESCROW_DISPUTED], true)) {
                $source = Remboursement::SOURCE_SEQUESTRE;
                $disponible = max(0.0, round((float) $tx->montant - (float) $tx->rembourse, 2));
            } elseif ($tx->escrow_status === Transaction::ESCROW_RELEASED) {
                // Sérialise les remboursements trésorerie : jamais deux fois le même solde.
                DB::select('SELECT pg_advisory_xact_lock(?)', [self::TRESORERIE_LOCK_KEY]);
                $source = Remboursement::SOURCE_TRESORERIE;
                $disponible = $this->tresorerieDisponible();
            } else {
                throw new RuntimeException('Aucun fonds remboursable pour une transaction au statut '.$tx->escrow_status.'.');
            }

            if ($montant > $disponible + 0.005) {
                throw new RuntimeException(sprintf(
                    'Remboursement refusé : %s FCFA demandés pour %s FCFA disponibles (%s).',
                    $this->formater($montant), $this->formater($disponible), $source
                ));
            }

            $remboursement = Remboursement::create([
                'transaction_id' => $tx->id,
                'montant' => $montant,
                'source' => $source,
                'statut' => Remboursement::STATUT_DEMANDE,
                'idempotency_key' => $idempotencyKey,
                'motif' => mb_substr($motif, 0, 255),
                'imputabilite' => $imputabilite,
                'acteur_id' => $acteurId,
            ]);

            return ['remboursement_id' => $remboursement->id, 'transaction_id' => $tx->id, 'reference' => $tx->geniuspay_ref ?? ('LOCAL-'.$tx->id)];
        });

        if (isset($phaseA['termine'])) {
            return $phaseA['termine'];
        }

        // Phase B (HORS transaction ouverte) : appel GeniusPay, même clé
        // d'idempotence. Un échec externe ne peut plus effacer la demande
        // committée en phase A.
        try {
            $resultat = $this->geniusPay->refund(
                $phaseA['reference'],
                $montant,
                $idempotencyKey,
                $motif,
            );
        } catch (\Throwable $e) {
            // Exception inattendue : l'intention reste committée en `demande`
            // provisoire → marquée `inconnu` (jamais `echoue` sur un doute),
            // puis l'erreur remonte à l'appelant.
            DB::transaction(function () use ($phaseA, $e): void {
                $r = Remboursement::query()->lockForUpdate()->find($phaseA['remboursement_id']);
                if ($r !== null && $r->statut === Remboursement::STATUT_DEMANDE) {
                    $r->update([
                        'statut' => Remboursement::STATUT_INCONNU,
                        'message' => mb_substr($e->getMessage(), 0, 255),
                    ]);
                }
            });

            throw $e;
        }

        // Phase C (tx courte) : transition depuis `demande` uniquement. Un
        // webhook payment.refunded arrivé entre-temps garde la main (même
        // ordre de verrouillage transaction → remboursement que le webhook :
        // aucun double comptage, aucune inversion de verrous).
        return DB::transaction(function () use ($phaseA, $resultat): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($phaseA['transaction_id']);
            $remboursement = Remboursement::query()->lockForUpdate()->findOrFail($phaseA['remboursement_id']);

            if ($remboursement->statut === Remboursement::STATUT_DEMANDE) {
                if ($resultat['statut'] === 'succeeded') {
                    $this->appliquerRemboursementReussi($tx, $remboursement, $resultat['reference']);
                } else {
                    $remboursement->update([
                        'statut' => $resultat['statut'] === 'failed' ? Remboursement::STATUT_ECHOUE : Remboursement::STATUT_INCONNU,
                        'message' => $resultat['message'],
                    ]);
                }
            }

            return [
                'statut' => $remboursement->refresh()->statut,
                'idempotent' => false,
                'remboursement' => $remboursement->toArray(),
                'transaction' => $tx->refresh()->toArray(),
            ];
        });
    }

    /**
     * Applique la confirmation d'un remboursement réussi, que la réponse vienne
     * de l'appel direct ou du webhook `payment.refunded` : même règle de
     * comptage, jamais deux fois le même montant dans l'invariant.
     */
    private function appliquerRemboursementReussi(Transaction $tx, Remboursement $remboursement, ?string $referenceGeniusPay): void
    {
        $source = $remboursement->source;
        $montant = round((float) $remboursement->montant, 2);

        // Disponible AVANT ce remboursement : distingue un remboursement total
        // d'un partiel sans dépendre du moment où la confirmation arrive.
        $disponibleAvant = $source === Remboursement::SOURCE_SEQUESTRE
            ? max(0.0, round((float) $tx->montant - (float) $tx->rembourse, 2))
            : null;
        $total = $disponibleAvant !== null && abs($montant - $disponibleAvant) < 0.005;

        $remboursement->update(array_filter([
            'statut' => Remboursement::STATUT_REUSSI,
            'geniuspay_refund_ref' => $referenceGeniusPay,
        ], fn ($valeur) => $valeur !== null));

        $statut = match (true) {
            $source === Remboursement::SOURCE_TRESORERIE => Transaction::REMBOURSEMENT_TRESORERIE,
            $total => Transaction::REMBOURSEMENT_TOTAL,
            default => Transaction::REMBOURSEMENT_PARTIEL,
        };

        $changements = ['statut_remboursement' => $statut];
        if ($source === Remboursement::SOURCE_SEQUESTRE) {
            // Seul l'argent du séquestre entre dans l'invariant.
            $changements['rembourse'] = round((float) $tx->rembourse + $montant, 2);
            // Jamais de retour en arrière : un état terminal (released, refunded,
            // failed) n'est pas écrasé par une confirmation tardive.
            if ($total && in_array($tx->escrow_status, [Transaction::ESCROW_HELD, Transaction::ESCROW_DISPUTED], true)) {
                $changements['escrow_status'] = Transaction::ESCROW_REFUNDED;
                $changements['refunded_at'] = now();
            }
        }
        $tx->update($changements);

        $this->events->publish('escrow.refunded', [
            'transaction_id' => $tx->id,
            'reference' => $tx->geniuspay_ref,
            'montant' => (string) $montant,
            'source' => $source,
            'total' => $total,
            'rembourse' => (string) $tx->rembourse,
            'user_id' => $tx->acheteur_id,
            'acheteur_id' => $tx->acheteur_id,
            'vendeur_id' => $tx->vendeur_id,
        ]);
    }

    /**
     * Confirme un remboursement depuis le webhook `payment.refunded`.
     *
     * - un remboursement déjà réussi n'est jamais recompté (référence complétée) ;
     * - un remboursement échoué est terminal et n'est jamais requalifié ;
     * - un remboursement d'état inconnu (timeout de l'appel direct) est compté
     *   ici une seule fois, avec la même règle que l'appel direct.
     */
    public function confirmerRemboursementParWebhook(Transaction $transaction, ?string $referenceGeniusPay = null, ?int $montantCentimesWebhook = null, ?string $deviseWebhook = null): ?Remboursement
    {
        return DB::transaction(function () use ($transaction, $referenceGeniusPay, $montantCentimesWebhook, $deviseWebhook): ?Remboursement {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            $remboursement = null;
            if ($referenceGeniusPay !== null) {
                $remboursement = Remboursement::query()
                    ->where('geniuspay_refund_ref', $referenceGeniusPay)
                    ->first();
            }
            if (! $remboursement) {
                $remboursement = Remboursement::query()
                    ->where('transaction_id', $tx->id)
                    ->whereIn('statut', [Remboursement::STATUT_DEMANDE, Remboursement::STATUT_INCONNU])
                    ->orderByDesc('created_at')
                    ->first();
            }
            if (! $remboursement && $referenceGeniusPay !== null) {
                // Référence arrivée après coup : compléter la trace déjà confirmée.
                $remboursement = Remboursement::query()
                    ->where('transaction_id', $tx->id)
                    ->where('statut', Remboursement::STATUT_REUSSI)
                    ->whereNull('geniuspay_refund_ref')
                    ->orderByDesc('created_at')
                    ->first();
            }
            if (! $remboursement || $remboursement->transaction_id !== $tx->id) {
                Log::warning('[Remboursement] Webhook payment.refunded sans remboursement correspondant', [
                    'transaction_id' => $tx->id,
                ]);

                return null;
            }

            /** @var Remboursement $remboursement */
            $remboursement = Remboursement::query()->lockForUpdate()->findOrFail($remboursement->id);

            // Contrôle webhook (P0) : quand le payload fournit montant/devise,
            // ils doivent égaler le remboursement LOCAL (centimes bcmath
            // exacts, devise XOF du checkout). Divergent ou partiel = rejet
            // avant tout comptage ; la transaction courte est rollbackée.
            if ($montantCentimesWebhook !== null || $deviseWebhook !== null) {
                $attenduCentimes = $this->geniusPay->fcfaVersCentimesExact((string) $remboursement->montant);
                if ($deviseWebhook === null || strtoupper(trim($deviseWebhook)) !== 'XOF' || $montantCentimesWebhook !== $attenduCentimes) {
                    throw new RuntimeException('Montant ou devise du remboursement incohérent avec la transaction locale.', 422);
                }
            }

            if ($remboursement->statut === Remboursement::STATUT_REUSSI) {
                if ($referenceGeniusPay !== null && $remboursement->geniuspay_refund_ref === null) {
                    $remboursement->update(['geniuspay_refund_ref' => $referenceGeniusPay]);
                }

                return $remboursement->refresh();
            }

            if ($remboursement->statut === Remboursement::STATUT_ECHOUE) {
                Log::warning('[Remboursement] Webhook payment.refunded ignoré : remboursement déjà échoué', [
                    'remboursement_id' => $remboursement->id,
                ]);

                return null;
            }

            $this->appliquerRemboursementReussi($tx, $remboursement, $referenceGeniusPay);

            return $remboursement->refresh();
        });
    }

    /**
     * Verse vendeur et/ou livreur après distribution (`released`) — saga
     * wallet → payout (schéma gelé DBA, aucun HTTP dans une tx PG ouverte) :
     *
     *  1. transaction courte : le reversement `demande` est inséré et
     *     COMMIT (clé d'idempotence unique = verrou d'intention) ;
     *  2. débit wallet atomique côté auth (solde insuffisant → refus net,
     *     aucun appel GeniusPay), hors transaction ;
     *  3. appel GeniusPay avec la même clé d'idempotence, hors transaction ;
     *  4. transaction courte : statut reussi/echoue/inconnu. Compensation
     *     UNIQUEMENT sur échec confirmé (failed), jamais sur `inconnu`
     *     (réconciliation seule) — crédit ledger unique côté auth.
     *
     * Un rejeu reprend la saga au stade marqué sur le reversement : jamais
     * de second débit, jamais de second payout, jamais de double
     * compensation. Le statut principal d'un échec compensé reste `echoue`
     * (`wallet_compense_at` + `compensation_key` en portent la preuve).
     *
     * @param array<string, array{operateur: string, numero: string, titulaire?: string}> $recipients par rôle (vendeur, livreur)
     * @return array{statut: string, idempotent: bool, reversements: array<int, array<string, mixed>>}
     */
    public function payerBeneficiaires(
        Transaction $transaction,
        array $recipients,
        string $idempotencyKey,
        ?string $acteurId = null,
    ): array {
        if ($idempotencyKey === '') {
            throw new RuntimeException('Clé d’idempotence obligatoire pour un reversement.');
        }

        // Phase 0 (tx courte) : état, répartition, validation des
        // coordonnées AVANT toute création — jamais un versement suivi d'un refus.
        $phase0 = DB::transaction(function () use ($transaction, $recipients): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($tx->escrow_status !== Transaction::ESCROW_RELEASED) {
                throw new RuntimeException('Les fonds ne sont pas distribués (statut : '.$tx->escrow_status.').');
            }

            [$partVendeur, $partLivreur] = $this->repartitionEffective($tx);
            $beneficiaires = [['role' => Reversement::ROLE_VENDEUR, 'id' => $tx->vendeur_id, 'montant' => $partVendeur]];
            if ($tx->livreur_id !== null && $partLivreur > 0) {
                $beneficiaires[] = ['role' => Reversement::ROLE_LIVREUR, 'id' => (string) $tx->livreur_id, 'montant' => $partLivreur];
            }

            if (array_sum(array_column($beneficiaires, 'montant')) <= 0) {
                throw new RuntimeException('Aucun montant à reverser pour cette transaction.');
            }

            foreach ($beneficiaires as $b) {
                if ($b['montant'] <= 0) {
                    continue;
                }
                $recipient = $recipients[$b['role']] ?? null;
                if (! is_array($recipient) || empty($recipient['operateur']) || empty($recipient['numero'])) {
                    throw new RuntimeException('Coordonnées de reversement manquantes pour le bénéficiaire '.$b['role'].'.');
                }
            }

            return ['transaction_id' => $tx->id, 'beneficiaires' => $beneficiaires];
        });

        $resultats = [];
        $nouveaux = 0;

        foreach ($phase0['beneficiaires'] as $b) {
            if ($b['montant'] <= 0) {
                continue;
            }

            $cle = $idempotencyKey.':'.$b['role'];
            $recipient = $recipients[$b['role']];
            $transactionId = (string) $phase0['transaction_id'];

            // Étape 1 (tx courte) : intention `demande` committée. L'index
            // partiel unique (transaction, rôle) + la clé unique rendent un
            // second versement impossible ; un reversement actif est repris.
            $phase1 = DB::transaction(function () use ($transactionId, $b, $cle, $recipient, $acteurId): array {
                Transaction::query()->lockForUpdate()->findOrFail($transactionId);

                $existant = Reversement::query()->where('idempotency_key', $cle)->first();
                if ($existant) {
                    return ['reversement' => $existant, 'cree' => false];
                }

                $actif = Reversement::query()
                    ->where('transaction_id', $transactionId)
                    ->where('role_beneficiaire', $b['role'])
                    ->whereIn('statut', [Reversement::STATUT_DEMANDE, Reversement::STATUT_REUSSI, Reversement::STATUT_INCONNU])
                    ->first();
                if ($actif) {
                    return ['reversement' => $actif, 'cree' => false];
                }

                $reversement = Reversement::create([
                    'transaction_id' => $transactionId,
                    'beneficiaire_id' => $b['id'],
                    'role_beneficiaire' => $b['role'],
                    'montant' => round($b['montant'], 2),
                    'operateur' => $recipient['operateur'],
                    'destination' => $this->masquerNumero((string) $recipient['numero']),
                    'statut' => Reversement::STATUT_DEMANDE,
                    'idempotency_key' => $cle,
                    'compensation_key' => $cle.':compensation',
                    'acteur_id' => $acteurId,
                ]);

                return ['reversement' => $reversement, 'cree' => true];
            });

            $reversement = $phase1['reversement'];
            if ($phase1['cree']) {
                $nouveaux++;
            }

            // Reprise d'une compensation interrompue (crash entre l'échec
            // confirmé et la compensation) : idempotente côté auth.
            if ($reversement->statut === Reversement::STATUT_ECHOUE) {
                $this->compenserReversementEchoue($reversement);
                $resultats[] = $reversement->refresh();
                continue;
            }
            if ($reversement->statut !== Reversement::STATUT_DEMANDE) {
                // reussi | inconnu : jamais de second payout.
                $resultats[] = $reversement;
                continue;
            }

            // Étape 2 (hors tx) : débit wallet atomique avant tout payout.
            if ($reversement->wallet_debite_at === null) {
                try {
                    $debit = $this->internal->debitWallet(
                        $b['id'],
                        (float) $reversement->montant,
                        $cle.':debit',
                        $transactionId,
                        'reversement',
                        $reversement->id,
                    );
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== 422) {
                        // Réponse inconnue : l'intention `demande` reste
                        // committée, un rejeu reprendra le débit avec la
                        // même clé (auth déduplique) — jamais de payout.
                        throw $e;
                    }
                    // Solde insuffisant : refus propre, aucun appel payout.
                    DB::transaction(function () use ($reversement, $e): void {
                        /** @var Reversement $r */
                        $r = Reversement::query()->lockForUpdate()->findOrFail($reversement->id);
                        if ($r->statut === Reversement::STATUT_DEMANDE) {
                            $r->update(['statut' => Reversement::STATUT_ECHOUE, 'message' => mb_substr($e->getMessage(), 0, 255)]);
                        }
                    });
                    $reversement->refresh();
                    $this->events->publish('escrow.payout', [
                        'transaction_id' => $transactionId,
                        'beneficiaire_id' => $b['id'],
                        'role' => $b['role'],
                        'montant' => (string) $reversement->montant,
                        'statut' => $reversement->statut,
                        'user_id' => $b['id'],
                    ]);
                    $resultats[] = $reversement;
                    continue;
                }

                DB::transaction(function () use ($reversement, $debit): void {
                    /** @var Reversement $r */
                    $r = Reversement::query()->lockForUpdate()->findOrFail($reversement->id);
                    if ($r->wallet_debite_at === null) {
                        $r->update([
                            'wallet_debite_at' => now(),
                            'wallet_entry_ref' => $debit['ecriture_id'] ?? null,
                        ]);
                    }
                });
                $reversement->refresh();
            }

            // Étape 3 (hors tx) : appel GeniusPay, même clé d'idempotence.
            $resultat = $this->geniusPay->payout(
                (float) $reversement->montant,
                $recipient,
                'DJASSA-PAYOUT-'.strtoupper($b['role']).'-'.$transactionId,
                $cle,
            );

            // Étape 4 (tx courte) : transition depuis `demande` uniquement —
            // un webhook arrivé entre-temps garde la main.
            $nouveauStatut = match ($resultat['statut']) {
                'succeeded' => Reversement::STATUT_REUSSI,
                'failed' => Reversement::STATUT_ECHOUE,
                default => Reversement::STATUT_INCONNU,
            };
            $transitionne = DB::transaction(function () use ($reversement, $nouveauStatut, $resultat): bool {
                /** @var Reversement $r */
                $r = Reversement::query()->lockForUpdate()->findOrFail($reversement->id);
                if ($r->statut !== Reversement::STATUT_DEMANDE) {
                    return false;
                }
                $r->update(match ($nouveauStatut) {
                    Reversement::STATUT_REUSSI => ['statut' => Reversement::STATUT_REUSSI, 'payout_ref' => $resultat['reference']],
                    Reversement::STATUT_ECHOUE => ['statut' => Reversement::STATUT_ECHOUE, 'message' => $resultat['message']],
                    default => ['statut' => Reversement::STATUT_INCONNU, 'message' => $resultat['message']],
                });

                return true;
            });
            $reversement->refresh();

            // Compensation UNIQUEMENT sur échec confirmé (hors tx, une fois).
            if ($transitionne && $nouveauStatut === Reversement::STATUT_ECHOUE) {
                $this->compenserReversementEchoue($reversement);
                $reversement->refresh();
            }

            $this->events->publish('escrow.payout', [
                'transaction_id' => $transactionId,
                'beneficiaire_id' => $b['id'],
                'role' => $b['role'],
                'montant' => (string) $reversement->montant,
                'statut' => $reversement->statut,
                'user_id' => $b['id'],
            ]);

            $resultats[] = $reversement;
        }

        $statuts = array_map(fn (Reversement $r) => $r->statut, $resultats);

        return [
            'statut' => $this->statutGlobal($statuts),
            'idempotent' => $nouveaux === 0,
            'reversements' => array_map(fn (Reversement $r) => $r->toArray(), $resultats),
        ];
    }

    /**
     * Compensation wallet d'un reversement en échec CONFIRMÉ : recrédite le
     * bénéficiaire une seule fois (clé de compensation unique côté auth +
     * `wallet_compense_at` daté ici). Sans débit préalable, déjà compensé,
     * ou reversement legacy sans `compensation_key` : aucun effet.
     *
     * Appelée hors transaction PG (HTTP auth) par le payout comme par le
     * webhook payout.failed, et rejouable sans risque : un crash entre le
     * crédit auth et le marquage local est résorbé au rejeu (auth
     * déduplique par `cle_compensation`).
     */
    public function compenserReversementEchoue(Reversement $reversement): void
    {
        $reversement->refresh();
        if ($reversement->statut !== Reversement::STATUT_ECHOUE
            || $reversement->wallet_debite_at === null
            || $reversement->wallet_compense_at !== null
            || $reversement->compensation_key === null) {
            return;
        }

        $this->internal->creditWallet(
            $reversement->beneficiaire_id,
            (float) $reversement->montant,
            $reversement->compensation_key,
            'compensation',
            (string) $reversement->transaction_id,
            'reversement',
            $reversement->id,
        );

        DB::transaction(function () use ($reversement): void {
            /** @var Reversement $r */
            $r = Reversement::query()->lockForUpdate()->findOrFail($reversement->id);
            if ($r->wallet_compense_at === null) {
                $r->update(['wallet_compense_at' => now()]);
            }
        });

        $reversement->refresh();
    }

    /**
     * Trésorerie plateforme disponible : commissions réellement encaissées
     * moins les remboursements trésorerie engagés (demandés, réussis ou
     * d'état inconnu). Jamais de solde négatif.
     */
    public function tresorerieDisponible(): float
    {
        $encaisse = (float) Transaction::query()
            ->whereNotNull('commission_encaissee')
            ->sum('commission_encaissee');

        $engage = (float) Remboursement::query()
            ->where('source', Remboursement::SOURCE_TRESORERIE)
            ->whereIn('statut', [Remboursement::STATUT_DEMANDE, Remboursement::STATUT_REUSSI, Remboursement::STATUT_INCONNU])
            ->sum('montant');

        return max(0.0, round($encaisse - $engage, 2));
    }

    /** Statut agrégé d'un lot de mouvements : inconnu > échoué > partiel > réussi. */
    private function statutGlobal(array $statuts): string
    {
        if ($statuts === []) {
            return Remboursement::STATUT_ECHOUE;
        }
        if (in_array(Remboursement::STATUT_INCONNU, $statuts, true)) {
            return Remboursement::STATUT_INCONNU;
        }
        if (in_array(Remboursement::STATUT_ECHOUE, $statuts, true)) {
            return in_array(Remboursement::STATUT_REUSSI, $statuts, true) ? 'partiel' : Remboursement::STATUT_ECHOUE;
        }

        return Remboursement::STATUT_REUSSI;
    }

    /** Masque un numéro Mobile Money : seuls les 4 derniers chiffres restent lisibles. */
    private function masquerNumero(string $numero): string
    {
        $chiffres = preg_replace('/\D/', '', $numero) ?? '';

        return '****'.substr($chiffres, -4);
    }

    private function formater(float $montant): string
    {
        return number_format($montant, 2, ',', ' ');
    }

    /**
     * initiated → failed uniquement : un événement tardif n'écrase jamais un
     * état final. L'état est relu sous verrou en base (jamais l'instance
     * éventuellement périmée de l'appelant) ; l'événement part après commit.
     */
    public function marquerEchec(Transaction $transaction): Transaction
    {
        $resultat = DB::transaction(function () use ($transaction): array {
            /** @var Transaction $tx */
            $tx = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($tx->escrow_status !== Transaction::ESCROW_INITIATED) {
                Log::warning('[Escrow] payment.failed ignoré : la transaction n’est plus en attente de paiement', [
                    'transaction_id' => $tx->id,
                    'escrow_status' => $tx->escrow_status,
                ]);

                return ['transaction' => $tx, 'transitionne' => false];
            }

            $tx->update(['escrow_status' => Transaction::ESCROW_FAILED]);

            return ['transaction' => $tx->refresh(), 'transitionne' => true];
        });

        $tx = $resultat['transaction'];
        if ($resultat['transitionne']) {
            $this->events->publish('payment.failed', [
                'transaction_id' => $tx->id,
                'reference' => $tx->geniuspay_ref,
                'user_id' => $tx->acheteur_id,
                'acheteur_id' => $tx->acheteur_id,
                'vendeur_id' => $tx->vendeur_id,
            ]);
        }

        return $tx;
    }
}
