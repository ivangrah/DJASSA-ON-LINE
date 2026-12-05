<?php

namespace App\Services;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Models\Livraison;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Missions de livraison : création sur transaction escrow éligible, attribution,
 * actions livreur (accepter/refuser/démarrer/échec/reprise) et annulation.
 * Le livreur ne touche jamais à l'escrow : aucune action ici ne libère de fonds.
 */
class MissionLivreurService
{
    private const ETATS_ESCROW_ELIGIBLES = ['initiated', 'held'];

    public function __construct(private readonly InternalApiClient $internal) {}

    /** Vérifie l'éligibilité d'une transaction escrow (introuvable → 404, non éligible → 409, indisponible → RuntimeException/503). */
    public function transactionEstEligible(string $transactionRef): array
    {
        try {
            $transaction = $this->internal->getTransaction($transactionRef);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), '404')) {
                throw new NotFoundHttpException('Transaction escrow introuvable.');
            }
            throw $e;
        }

        if (! in_array((string) ($transaction['escrow_status'] ?? ''), self::ETATS_ESCROW_ELIGIBLES, true)) {
            throw new ConflictHttpException('Transaction escrow non éligible (statut : '.(string) ($transaction['escrow_status'] ?? 'null').').');
        }

        return $transaction;
    }

    /** Création idempotente d'une mission sur transaction escrow éligible (statut proposee). */
    public function creer(string $transactionRef, string $livreurId): Livraison
    {
        $this->transactionEstEligible($transactionRef);

        return $this->creerMissionAtomique($transactionRef, $livreurId);
    }

    /**
     * Attribution admin : mission créée pour un livreur approuvé et actif ; idempotente.
     * Une fois la mission enregistrée, escrow est prévenu que la remise devient
     * obligatoire avant toute libération (best effort, jamais bloquant).
     */
    public function attribuer(string $transactionRef, string $livreurId): Livraison
    {
        $this->transactionEstEligible($transactionRef);
        $mission = $this->attribuerEnBase($transactionRef, $livreurId);

        $this->appelerEscrow(
            fn () => $this->internal->marquerRemiseRequise($transactionRef),
            'remise-requise',
            $transactionRef,
        );

        return $mission;
    }

    /** Écriture de l'attribution (verrous + idempotence), sans appel réseau sous transaction. */
    private function attribuerEnBase(string $transactionRef, string $livreurId): Livraison
    {
        try {
            // Verrou transactionnel partagé : ligne livreur verrouillée puis ligne mission,
            // même ordre que la suspension → cohérence attribution/suspension, pas de deadlock.
            return DB::transaction(function () use ($transactionRef, $livreurId): Livraison {
                $livreur = User::query()->where('id', $livreurId)->lockForUpdate()->first();
                if ($livreur === null) {
                    throw new NotFoundHttpException('Livreur introuvable.');
                }
                if ($livreur->role !== User::ROLE_LIVREUR || $livreur->statut_livreur !== Statut::APPROVED || $livreur->statut !== 'actif') {
                    throw new ConflictHttpException('Livreur non approuvé ou non actif.');
                }

                // Une mission refusee/annulee reste en historique et ne bloque plus la transaction.
                $existante = $this->missionActivePourTransaction($transactionRef, true);
                if ($existante !== null) {
                    if ($existante->livreur_id !== $livreurId) {
                        throw new ConflictHttpException('Mission déjà attribuée à un autre livreur.');
                    }

                    return $existante;
                }

                // Limite de charge : le verrou sur la ligne livreur sérialise les attributions.
                $this->verifierLimiteMissionsActives($livreurId);

                return Livraison::create([
                    'transaction_ref' => $transactionRef,
                    'livreur_id' => $livreurId,
                    'statut' => Livraison::STATUT_PROPOSEE,
                ]);
            });
        } catch (QueryException) {
            // Violation de l'index UNIQUE partiel : relecture → idempotence ou attribution conflictuelle.
            $existante = $this->missionActivePourTransaction($transactionRef);
            if ($existante !== null && $existante->livreur_id === $livreurId) {
                return $existante;
            }

            throw new ConflictHttpException('Mission déjà attribuée à un autre livreur.');
        }
    }

    /**
     * Création atomique : transaction DB + index UNIQUE partiel + relecture en cas de
     * course concurrente. Une seule mission active par transaction ; idempotence ou
     * attribution conflictuelle.
     */
    private function creerMissionAtomique(string $transactionRef, string $livreurId): Livraison
    {
        try {
            return DB::transaction(function () use ($transactionRef, $livreurId): Livraison {
                $existante = $this->missionActivePourTransaction($transactionRef, true);
                if ($existante !== null) {
                    if ($existante->livreur_id !== $livreurId) {
                        throw new ConflictHttpException('Mission déjà attribuée à un autre livreur.');
                    }

                    return $existante;
                }

                $this->verifierLimiteMissionsActives($livreurId);

                return Livraison::create([
                    'transaction_ref' => $transactionRef,
                    'livreur_id' => $livreurId,
                    'statut' => Livraison::STATUT_PROPOSEE,
                ]);
            });
        } catch (QueryException) {
            // Violation de l'index UNIQUE partiel : relecture → idempotence ou attribution conflictuelle.
            $existante = $this->missionActivePourTransaction($transactionRef);
            if ($existante !== null && $existante->livreur_id === $livreurId) {
                return $existante;
            }

            throw new ConflictHttpException('Mission déjà attribuée à un autre livreur.');
        }
    }

    /**
     * Mission non terminale par refus/annulation pour une transaction.
     * C'est la portée couverte par l'index UNIQUE partiel.
     */
    private function missionActivePourTransaction(string $transactionRef, bool $verrou = false): ?Livraison
    {
        $query = Livraison::where('transaction_ref', $transactionRef)
            ->whereNotIn('statut', [Livraison::STATUT_REFUSEE, Livraison::STATUT_ANNULEE]);

        if ($verrou) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /** Refuse au-delà de 3 missions actives (proposee/acceptee/en_cours) pour un livreur. */
    private function verifierLimiteMissionsActives(string $livreurId): void
    {
        $actives = Livraison::query()
            ->where('livreur_id', $livreurId)
            ->whereIn('statut', Livraison::MISSIONS_COMPTABLES)
            ->count();

        if ($actives >= Livraison::MAX_MISSIONS_ACTIVES) {
            throw new ConflictHttpException('Limite de '.Livraison::MAX_MISSIONS_ACTIVES.' missions actives atteinte pour ce livreur.');
        }
    }

    public function missionsDuLivreur(string $livreurId): Collection
    {
        return Livraison::where('livreur_id', $livreurId)->orderByDesc('created_at')->get();
    }

    public function mission(string $missionId, string $livreurId): Livraison
    {
        $mission = Livraison::findOrFail($missionId);
        if ($mission->livreur_id !== $livreurId) {
            throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
        }

        return $mission;
    }

    /** Acceptation d'une mission proposée par le livreur assigné (idempotent si déjà acceptée). */
    public function accepter(string $missionId, string $livreurId): Livraison
    {
        return $this->transitionLivreur(
            $missionId,
            $livreurId,
            Livraison::STATUT_ACCEPTEE,
            [Livraison::STATUT_PROPOSEE],
            true
        );
    }

    /**
     * Refus d'une mission proposée par son livreur : la mission passe `refusee`
     * (non terminale pour la transaction) et l'admin peut réattribuer une nouvelle
     * mission. Idempotent : un second refus ne modifie ni le statut ni le motif.
     */
    public function refuser(string $missionId, string $livreurId, ?string $motif = null): Livraison
    {
        return $this->transitionLivreur(
            $missionId,
            $livreurId,
            Livraison::STATUT_REFUSEE,
            [Livraison::STATUT_PROPOSEE],
            true,
            $motif === null ? [] : ['motif_refus' => $motif]
        );
    }

    /** Démarrage de la livraison après acceptation (idempotent si déjà en cours). */
    public function demarrer(string $missionId, string $livreurId): Livraison
    {
        return $this->transitionLivreur(
            $missionId,
            $livreurId,
            Livraison::STATUT_EN_COURS,
            [Livraison::STATUT_ACCEPTEE],
            true
        );
    }

    /** Signalement d'un échec pendant la livraison ; une reprise reste possible (idempotent). */
    public function signalerEchec(string $missionId, string $livreurId): Livraison
    {
        return $this->transitionLivreur(
            $missionId,
            $livreurId,
            Livraison::STATUT_ECHEC,
            [Livraison::STATUT_EN_COURS],
            true
        );
    }

    /**
     * Reprise après échec : echec → en_cours, dans la limite de 3 tentatives.
     * Non idempotent : à l'état en_cours, impossible de distinguer une reprise déjà
     * faite d'un démarrage normal, donc la transition est refusée.
     *
     * Au-delà de la 3ᵉ tentative, la mission est annulée avec motif (documentée)
     * puis un 409 est renvoyé : aucune reprise supplémentaire n'est possible.
     */
    public function reprendre(string $missionId, string $livreurId): Livraison
    {
        if (! Str::isUuid($missionId)) {
            throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
        }

        $mission = DB::transaction(function () use ($missionId, $livreurId): Livraison {
            $mission = Livraison::whereKey($missionId)->lockForUpdate()->first();
            if ($mission === null || $mission->livreur_id !== $livreurId) {
                throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
            }
            if ($mission->statut !== Livraison::STATUT_ECHEC) {
                throw new ConflictHttpException('Transition de mission interdite.');
            }

            if ($mission->tentatives >= Livraison::MAX_TENTATIVES) {
                $mission->update([
                    'statut' => Livraison::STATUT_ANNULEE,
                    'motif_annulation' => 'Nombre maximal de tentatives de livraison atteint ('.Livraison::MAX_TENTATIVES.').',
                ]);

                return $mission->fresh();
            }

            $mission->update([
                'statut' => Livraison::STATUT_EN_COURS,
                'tentatives' => $mission->tentatives + 1,
            ]);

            return $mission->fresh();
        });

        if ($mission->statut === Livraison::STATUT_ANNULEE) {
            throw new ConflictHttpException('Nombre maximal de tentatives de livraison atteint : mission annulée.');
        }

        return $mission;
    }

    /**
     * Transition d'une mission par son livreur assigné : verrou ligne, contrôle de
     * propriété puis du statut courant. Aucun accès escrow, aucun montant, aucun PIN.
     * `$attributs` accompagne la transition (ex. motif_refus) ; en cas d'idempotence,
     * rien n'est réécrit.
     */
    private function transitionLivreur(
        string $missionId,
        string $livreurId,
        string $cible,
        array $depuis,
        bool $idempotent = false,
        array $attributs = []
    ): Livraison {
        if (! Str::isUuid($missionId)) {
            throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
        }

        return DB::transaction(function () use ($missionId, $livreurId, $cible, $depuis, $idempotent, $attributs): Livraison {
            $mission = Livraison::whereKey($missionId)->lockForUpdate()->first();
            if ($mission === null || $mission->livreur_id !== $livreurId) {
                throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
            }

            if ($mission->statut === $cible && $idempotent) {
                return $mission; // action déjà appliquée : aucun effet supplémentaire
            }
            if (! in_array($mission->statut, $depuis, true)) {
                throw new ConflictHttpException('Transition de mission interdite.');
            }

            $mission->update(['statut' => $cible, ...$attributs]);

            return $mission->fresh();
        });
    }

    /** Annulation des missions non terminales d'un livreur (utilisé à la suspension). */
    public function annulerMissions(string $livreurId, ?string $motif): int
    {
        if ($motif === null) {
            $motif = 'Suspension du compte livreur.';
        }

        // Verrou transactionnel partagé (même verrou ligne livreur → même ordre que l'attribution) + annulation atomique.
        return DB::transaction(function () use ($livreurId, $motif): int {
            User::query()->where('id', $livreurId)->lockForUpdate()->first();

            return DB::table('livraisons')
                ->where('livreur_id', $livreurId)
                ->whereIn('statut', Livraison::ACTIVES)
                ->update([
                    'statut' => Livraison::STATUT_ANNULEE,
                    'motif_annulation' => 'Suspension du compte livreur : '.$motif,
                    'updated_at' => now(),
                ]);
        });
    }

    /**
     * Transitions de mission strictement validées par la machine d'états (usage admin/interne).
     * Vers `livree`, la preuve de remise est poussée vers escrow (idempotent) APRÈS
     * le commit : un escrow indisponible ne remet jamais en cause la mission livrée.
     */
    public function transition(string $missionId, string $cible): Livraison
    {
        if (! Str::isUuid($missionId)) {
            throw new NotFoundHttpException('Mission introuvable.');
        }

        $mission = DB::transaction(function () use ($missionId, $cible): Livraison {
            $mission = Livraison::whereKey($missionId)->lockForUpdate()->firstOrFail();
            if ($mission->statut === $cible) {
                return $mission; // idempotence
            }
            if (! $mission->peutTransitionnerVers($cible)) {
                throw new ConflictHttpException('Transition de mission interdite.');
            }

            $mission->update(['statut' => $cible]);

            return $mission->fresh();
        });

        if ($mission->statut === Livraison::STATUT_LIVREE) {
            $this->appelerEscrow(
                fn () => $this->internal->confirmerRemise($mission->transaction_ref),
                'remise-confirmee',
                $mission->transaction_ref,
            );
        }

        return $mission;
    }

    /**
     * Appel escrow best effort : une indisponibilité n'annule jamais l'opération
     * locale déjà commitée. Deux tentatives (les endpoints escrow sont idempotents),
     * puis journalisation pour rejeu manuel.
     */
    private function appelerEscrow(callable $appel, string $evenement, string $transactionRef): void
    {
        for ($tentative = 1; $tentative <= 2; $tentative++) {
            try {
                $appel();

                return;
            } catch (\Throwable $e) {
                if ($tentative < 2) {
                    continue;
                }

                Log::warning('[Mission livreur] Escrow indisponible : '.$evenement.' non transmis, rejeu nécessaire', [
                    'transaction_ref' => $transactionRef,
                    'evenement' => $evenement,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
