<?php

namespace App\Services;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Models\CandidatureLivreur;
use App\Models\Livraison;
use App\Models\LivreurTarif;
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

    public function __construct(
        private readonly InternalApiClient $internal,
        private readonly AuditService $audit,
    ) {}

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
     * Lot 2.2 : si la commune de destination est connue, elle exige un tarif
     * actif publié pour cette commune et fige son montant en snapshot.
     */
    public function attribuer(
        string $transactionRef,
        string $livreurId,
        ?string $communeEnlevement = null,
        ?string $communeDestination = null
    ): Livraison {
        $this->transactionEstEligible($transactionRef);
        $mission = $this->attribuerEnBase($transactionRef, $livreurId, $communeDestination, $communeEnlevement);

        $this->appelerEscrow(
            fn () => $this->internal->marquerRemiseRequise($transactionRef),
            'remise-requise',
            $transactionRef,
        );

        return $mission;
    }

    /** Écriture de l'attribution (verrous + idempotence), sans appel réseau sous transaction. */
    private function attribuerEnBase(string $transactionRef, string $livreurId, ?string $communeDestination = null, ?string $communeEnlevement = null): Livraison
    {
        try {
            // Verrou transactionnel partagé : ligne livreur verrouillée puis ligne mission,
            // même ordre que la suspension → cohérence attribution/suspension, pas de deadlock.
            return DB::transaction(function () use ($transactionRef, $livreurId, $communeDestination, $communeEnlevement): Livraison {
                $livreur = User::query()->where('id', $livreurId)->lockForUpdate()->first();
                if ($livreur === null) {
                    throw new NotFoundHttpException('Livreur introuvable.');
                }
                if ($livreur->role !== User::ROLE_LIVREUR || $livreur->statut_livreur !== Statut::APPROVED || $livreur->statut !== 'actif'
                    || ! $livreur->hasActiveLivreurPlan()) {
                    throw new ConflictHttpException('Livreur non approuvé, non actif ou sans abonnement livreur en cours.');
                }

                // Une mission refusee/annulee reste en historique et ne bloque plus la transaction.
                $existante = $this->missionActivePourTransaction($transactionRef, true);
                if ($existante !== null && $existante->statut === Livraison::STATUT_EN_ATTENTE) {
                    // Exception manuelle sur attente : l'admin adopte la ligne
                    // (l'endpoint assigner, lui, reste réservé aux proposee).
                    $destination = $communeDestination !== null && trim($communeDestination) !== ''
                        ? trim($communeDestination)
                        : trim((string) ($existante->commune_destination ?? ''));
                    $snapshot = null;
                    if ($destination !== '') {
                        $snapshot = $this->tarifActif($livreurId, $destination);
                        if ($snapshot === null) {
                            throw new ConflictHttpException('Aucun tarif actif du livreur pour la commune de destination.');
                        }
                    }
                    $this->verifierLimiteMissionsActives($livreurId);
                    $existante->update([
                        'livreur_id' => $livreurId,
                        'statut' => Livraison::STATUT_PROPOSEE,
                        'tarif_snapshot_fcfa' => $snapshot,
                        'commune_enlevement' => $communeEnlevement !== null && trim($communeEnlevement) !== ''
                            ? trim($communeEnlevement) : $existante->commune_enlevement,
                        'commune_destination' => $destination !== '' ? $destination : null,
                    ]);

                    return $existante->fresh();
                }
                if ($existante !== null) {
                    if ($existante->livreur_id !== $livreurId) {
                        throw new ConflictHttpException('Mission déjà attribuée à un autre livreur.');
                    }

                    return $existante;
                }

                // Lot 2.2 : destination connue ⇒ tarif actif exigé, figé en snapshot.
                $destination = $communeDestination !== null ? trim($communeDestination) : '';
                $snapshot = null;
                if ($destination !== '') {
                    $snapshot = $this->tarifActif($livreurId, $destination);
                    if ($snapshot === null) {
                        throw new ConflictHttpException('Aucun tarif actif du livreur pour la commune de destination.');
                    }
                }

                // Limite de charge : le verrou sur la ligne livreur sérialise les attributions.
                $this->verifierLimiteMissionsActives($livreurId);

                return Livraison::create([
                    'transaction_ref' => $transactionRef,
                    'livreur_id' => $livreurId,
                    'statut' => Livraison::STATUT_PROPOSEE,
                    'commune_enlevement' => $communeEnlevement !== null && trim($communeEnlevement) !== '' ? trim($communeEnlevement) : null,
                    'commune_destination' => $destination !== '' ? $destination : null,
                    'tarif_snapshot_fcfa' => $snapshot,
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
                // Même porte que l'attribution admin (Lot 2) : livreur approuvé,
                // actif et abonnement en cours ; verrou utilisateur d'abord.
                $livreur = User::query()->where('id', $livreurId)->lockForUpdate()->first();
                if ($livreur === null) {
                    throw new NotFoundHttpException('Livreur introuvable.');
                }
                if ($livreur->role !== User::ROLE_LIVREUR || $livreur->statut_livreur !== Statut::APPROVED || $livreur->statut !== 'actif'
                    || ! $livreur->hasActiveLivreurPlan()) {
                    throw new ConflictHttpException('Livreur non approuvé, non actif ou sans abonnement livreur en cours.');
                }

                $existante = $this->missionActivePourTransaction($transactionRef, true);
                if ($existante !== null) {
                    if ($existante->statut === Livraison::STATUT_EN_ATTENTE) {
                        // Même adoption manuelle que l'attribution admin (Lot 2.3).
                        $this->verifierLimiteMissionsActives($livreurId);
                        $existante->update([
                            'livreur_id' => $livreurId,
                            'statut' => Livraison::STATUT_PROPOSEE,
                        ]);

                        return $existante->fresh();
                    }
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

    /** Montant du tarif actif d'un livreur pour une commune (null si aucun). */
    public function tarifActif(string $livreurId, string $commune): ?string
    {
        $tarif = LivreurTarif::query()
            ->where('livreur_id', $livreurId)
            ->where('actif', true)
            ->whereRaw('LOWER(TRIM(commune)) = ?', [LivreurTarif::normaliserCommune($commune)])
            ->first();

        return $tarif === null ? null : (string) $tarif->montant_fcfa;
    }

    /**
     * Marqueur de correspondance d'un candidat (Lot 2.2) :
     * residence (commune_residence = enlèvement) avant zone (zones_couvertes
     * contient enlèvement ou destination, ou résidence = destination),
     * sinon aucune. Communes inconnues ⇒ aucune, jamais d'erreur.
     */
    public static function correspondance(?string $communeResidence, array $zonesCouvertes, ?string $enlevement, ?string $destination): string
    {
        $norm = fn (?string $v): string => LivreurTarif::normaliserCommune((string) $v);
        $residence = $communeResidence !== null && trim($communeResidence) !== '' ? $norm($communeResidence) : null;
        $enlev = $enlevement !== null && trim($enlevement) !== '' ? $norm($enlevement) : null;
        $dest = $destination !== null && trim($destination) !== '' ? $norm($destination) : null;
        if ($enlev === null && $dest === null) {
            return 'aucune';
        }
        if ($residence !== null && $enlev !== null && $residence === $enlev) {
            return 'residence';
        }
        $zones = array_map($norm, array_map(fn ($z): string => (string) $z, $zonesCouvertes));
        if (($enlev !== null && in_array($enlev, $zones, true))
            || ($dest !== null && in_array($dest, $zones, true))
            || ($residence !== null && $dest !== null && $residence === $dest)) {
            return 'zone';
        }

        return 'aucune';
    }

    // ------------------------------------------------------------------
    // Attribution automatique (décision 2026-12-06 : le système assigne,
    // l'admin ne fait que l'exception/override journalisé).
    //
    // Lot 2.3 (migration 2026_12_06_000007) : l'attente est désormais
    // persistée — ligne `en_attente` (livreur_id NULL), communes d'enlèvement
    // et de destination conservées, livreurs_exclus accumulés (refuseurs).
    // L'assignation d'une ligne en attente = UPDATE de cette même ligne
    // vers proposee dans la TX verrouillée, jamais de doublon. Les
    // transactions antérieures au lot (refusee sans ligne active) restent
    // retentées par les déclencheurs via leur historique refusee.
    // Notification v1 = in-app uniquement (la mission proposee apparaît
    // dans l'espace du livreur), aucun push.
    // ------------------------------------------------------------------

    /** Tier d'auto-assignation (null = « aucune » = jamais éligible en auto). */
    public static function tierAutomatique(?string $residence, array $zones, ?string $enlevement, ?string $destination): ?int
    {
        $norm = fn (?string $v): string => LivreurTarif::normaliserCommune((string) $v);
        $res = $residence !== null && trim($residence) !== '' ? $norm($residence) : null;
        $enl = $enlevement !== null && trim($enlevement) !== '' ? $norm($enlevement) : null;
        $dst = $destination !== null && trim($destination) !== '' ? $norm($destination) : null;
        if ($enl === null && $dst === null) {
            return null;
        }
        if ($enl !== null && $res !== null && $res === $enl) {
            return 0; // 1) résidence = enlèvement
        }
        $zonesN = array_map($norm, array_map(fn ($z): string => (string) $z, $zones));
        if ($enl !== null && in_array($enl, $zonesN, true)) {
            return 1; // 2) zones couvre l'enlèvement
        }
        if ($dst !== null && (in_array($dst, $zonesN, true) || ($res !== null && $res === $dst))) {
            return 2; // 3) zones couvre la destination ou résidence = destination
        }

        return null;
    }

    /** Livreurs ayant déjà refusé une mission de cette transaction (historique refusee). */
    public function livreursExclusPourTransaction(string $transactionRef): array
    {
        return Livraison::query()
            ->where('transaction_ref', $transactionRef)
            ->where('statut', Livraison::STATUT_REFUSEE)
            ->pluck('livreur_id')->unique()->values()->all();
    }

    /**
     * Création automatique d'une mission : transaction escrow éligible →
     * meilleur candidat auto-assigné ; sinon ligne `en_attente` persistée
     * (communes conservées, exclusions = historique des refus), jamais
     * d'erreur ni de doublon (unique partiel → relecture de la gagnante).
     */
    public function creerAutomatique(string $transactionRef, ?string $communeEnlevement = null, ?string $communeDestination = null): Livraison
    {
        $this->transactionEstEligible($transactionRef);
        $mission = $this->assignerAutomatiquement($transactionRef, $communeEnlevement, $communeDestination);
        if ($mission !== null) {
            return $mission;
        }
        $attente = $this->creerLigneEnAttente(
            $transactionRef, $communeEnlevement, $communeDestination,
            $this->livreursExclusPourTransaction($transactionRef)
        );
        $this->audit->record('mission.en_attente', null, null, [
            'transaction_ref' => $transactionRef,
            'mission_id' => $attente->id,
            'commune_enlevement' => $communeEnlevement,
            'commune_destination' => $communeDestination,
        ]);

        return $attente;
    }

    /**
     * Désignation auto lecture seule (lot livreur auto) : meilleur candidat
     * éligible pour une destination donnée, sans aucune écriture — l'appelant
     * (escrow, avant création de TX) fige livreur + tarif snapshoté, puis la
     * mission sera créée avec ce même livreur (attribuer() revalide sous verrou).
     * Mêmes gates que tenterCreationAssigne : candidatsAutoClasses (rôle,
     * approuvé, actif, plan, tier) puis tarif actif et charge < MAX.
     *
     * @return array{livreur_id: string, tarif_snapshot_fcfa: int}|null
     */
    public function designerAutomatiquement(?string $communeEnlevement, string $communeDestination): ?array
    {
        foreach ($this->candidatsAutoClasses($communeEnlevement, $communeDestination, []) as $candidat) {
            if ($candidat['charge'] >= Livraison::MAX_MISSIONS_ACTIVES) {
                continue;
            }
            $tarif = $this->tarifActif($candidat['livreur_id'], $communeDestination);
            if ($tarif !== null) {
                return [
                    'livreur_id' => $candidat['livreur_id'],
                    'tarif_snapshot_fcfa' => (int) $tarif,
                ];
            }
        }

        return null;
    }

    /** Ligne d'attente persistée sous verrou ; course → ligne gagnante relue, jamais de 500. */
    private function creerLigneEnAttente(
        string $transactionRef,
        ?string $communeEnlevement,
        ?string $communeDestination,
        array $exclus
    ): Livraison {
        try {
            return DB::transaction(function () use ($transactionRef, $communeEnlevement, $communeDestination, $exclus): Livraison {
                $existante = $this->missionActivePourTransaction($transactionRef, true);
                if ($existante !== null) {
                    return $existante;
                }

                return Livraison::create([
                    'transaction_ref' => $transactionRef,
                    'livreur_id' => null,
                    'statut' => Livraison::STATUT_EN_ATTENTE,
                    'commune_enlevement' => $communeEnlevement !== null && trim($communeEnlevement) !== '' ? trim($communeEnlevement) : null,
                    'commune_destination' => $communeDestination !== null && trim($communeDestination) !== '' ? trim($communeDestination) : null,
                    'livreurs_exclus' => array_values(array_unique($exclus)),
                ]);
            });
        } catch (QueryException) {
            $existante = $this->missionActivePourTransaction($transactionRef);
            if ($existante !== null) {
                return $existante;
            }
            throw new ConflictHttpException('Mission déjà créée pour cette transaction.');
        }
    }

    /**
     * Assigne automatiquement la transaction si aucune mission active
     * n'existe pour elle (jamais de réassignation d'une mission déjà
     * assignée/acceptée/démarrée). Retourne la mission existante ou créée,
     * null si aucun éligible. L'appel escrow remise-requise est best
     * effort APRÈS le commit de création.
     */
    public function assignerAutomatiquement(
        string $transactionRef,
        ?string $communeEnlevement = null,
        ?string $communeDestination = null,
        array $exclus = []
    ): ?Livraison {
        $existante = $this->missionActivePourTransaction($transactionRef);
        $exclus = array_values(array_unique([...$exclus, ...$this->livreursExclusPourTransaction($transactionRef)]));
        if ($existante !== null && $existante->statut !== Livraison::STATUT_EN_ATTENTE) {
            return $existante; // jamais de réassignation d'une mission déjà assignée
        }
        $mission = $existante !== null
            ? $this->assignerLigneEnAttente($existante, $communeEnlevement, $communeDestination, $exclus)
            : $this->tenterCreationAssigne($transactionRef, $communeEnlevement, $communeDestination, $exclus);
        if ($mission !== null && $mission->statut === Livraison::STATUT_PROPOSEE) {
            $this->appelerEscrow(
                fn () => $this->internal->marquerRemiseRequise($transactionRef),
                'remise-requise',
                $transactionRef,
            );
        }

        return $mission;
    }

    /**
     * Bascule d'une ligne en_attente existante vers proposee pour le
     * meilleur candidat — UPDATE de la même ligne dans la TX verrouillée
     * (communes persistées réutilisées quand l'appelant ne les fournit
     * pas : les tiers 0/1 redeviennent possibles sur l'attente initiale).
     */
    private function assignerLigneEnAttente(
        Livraison $attente,
        ?string $communeEnlevement,
        ?string $communeDestination,
        array $exclus
    ): ?Livraison {
        $enl = trim((string) ($communeEnlevement ?? $attente->commune_enlevement ?? ''));
        $dst = trim((string) ($communeDestination ?? $attente->commune_destination ?? ''));
        $exclus = array_values(array_unique([
            ...$exclus,
            ...((array) ($attente->livreurs_exclus ?? [])),
        ]));
        foreach ($this->candidatsAutoClasses($enl !== '' ? $enl : null, $dst !== '' ? $dst : null, $exclus) as $candidat) {
            try {
                $assignee = DB::transaction(function () use ($attente, $enl, $dst, $exclus, $candidat): ?Livraison {
                    $ligne = Livraison::whereKey($attente->id)->lockForUpdate()->first();
                    if ($ligne === null || $ligne->statut !== Livraison::STATUT_EN_ATTENTE) {
                        return $ligne; // course : déjà assignée entre-temps (ou disparue)
                    }
                    $livreur = User::query()->whereKey($candidat['livreur_id'])->lockForUpdate()->first();
                    if ($livreur === null
                        || $livreur->role !== User::ROLE_LIVREUR
                        || $livreur->statut_livreur !== Statut::APPROVED
                        || $livreur->statut !== 'actif'
                        || ! $livreur->hasActiveLivreurPlan()) {
                        return null;
                    }
                    $snapshot = null;
                    if ($dst !== '') {
                        $snapshot = $this->tarifActif($livreur->id, $dst);
                        if ($snapshot === null) {
                            return null;
                        }
                    }
                    $charge = Livraison::query()
                        ->where('livreur_id', $livreur->id)
                        ->whereIn('statut', Livraison::MISSIONS_COMPTABLES)->count();
                    if ($charge >= Livraison::MAX_MISSIONS_ACTIVES) {
                        return null;
                    }
                    $ligne->update([
                        'livreur_id' => $livreur->id,
                        'statut' => Livraison::STATUT_PROPOSEE,
                        'tarif_snapshot_fcfa' => $snapshot,
                        'commune_enlevement' => $enl !== '' ? $enl : $ligne->commune_enlevement,
                        'commune_destination' => $dst !== '' ? $dst : $ligne->commune_destination,
                        'livreurs_exclus' => $exclus,
                    ]);
                    $this->audit->record('mission.auto_assignee', null, null, [
                        'transaction_ref' => (string) $ligne->transaction_ref,
                        'mission_id' => $ligne->id,
                        'livreur_id' => $livreur->id,
                        'tier' => $candidat['tier'],
                        'commune_destination' => $dst !== '' ? $dst : $ligne->commune_destination,
                        'tarif_snapshot_fcfa' => $snapshot,
                    ]);

                    return $ligne->fresh();
                });
            } catch (QueryException) {
                return $this->missionActivePourTransaction((string) $attente->transaction_ref);
            }
            if ($assignee !== null) {
                return $assignee;
            }
        }

        return null;
    }

    /**
     * Re-tente l'assignation des missions en attente — déclencheurs
     * différés (activation de plan, PUT tarifs, approbation) :
     * 1) lignes `en_attente` persistées (Lot 2.3, communes conservées) ;
     * 2) historique pré-2.3 : transactions refusee sans ligne active
     *    (enlèvement perdu, priorisation sur la destination seule).
     * Retourne le nombre de missions nouvellement assignées.
     */
    public function retenterMissionsEnAttentePourLivreur(string $livreurId): int
    {
        $assignees = 0;
        $traitees = [];
        foreach (Livraison::query()->where('statut', Livraison::STATUT_EN_ATTENTE)
                     ->orderBy('created_at')->get(['id', 'transaction_ref']) as $attente) {
            $traitees[] = (string) $attente->transaction_ref;
            $mission = $this->assignerAutomatiquement((string) $attente->transaction_ref);
            if ($mission !== null && $mission->statut === Livraison::STATUT_PROPOSEE) {
                $assignees++;
            }
        }

        $refs = Livraison::query()
            ->where('statut', Livraison::STATUT_REFUSEE)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('livraisons as actives')
                ->whereColumn('actives.transaction_ref', 'livraisons.transaction_ref')
                ->whereNotIn('actives.statut', [Livraison::STATUT_REFUSEE, Livraison::STATUT_ANNULEE]))
            ->orderBy('created_at')
            ->pluck('transaction_ref')->unique()->values()
            ->reject(fn ($ref): bool => in_array((string) $ref, $traitees, true))->values();

        foreach ($refs as $ref) {
            $derniereRefusee = Livraison::query()
                ->where('transaction_ref', $ref)->where('statut', Livraison::STATUT_REFUSEE)
                ->latest('created_at')->first();
            $mission = $this->assignerAutomatiquement(
                (string) $ref, null, $derniereRefusee?->commune_destination
            );
            if ($mission !== null && $mission->statut === Livraison::STATUT_PROPOSEE) {
                $assignees++;
            }
        }

        return $assignees;
    }

    /**
     * Override admin sur une mission EXISTANTE en proposee uniquement :
     * mêmes gates que l'attribution (approuvé, actif, plan, tarif si
     * destination connue, capacité), snapshot recalculé. Toute autre
     * mission (acceptée/démarrée/en cours/terminale) → 409.
     */
    public function reassignerManuellement(string $missionId, string $livreurId): Livraison
    {
        if (! Str::isUuid($missionId)) {
            throw new NotFoundHttpException('Mission introuvable.');
        }

        return DB::transaction(function () use ($missionId, $livreurId): Livraison {
            $mission = Livraison::whereKey($missionId)->lockForUpdate()->first();
            if ($mission === null) {
                throw new NotFoundHttpException('Mission introuvable.');
            }
            if ($mission->statut !== Livraison::STATUT_PROPOSEE) {
                throw new ConflictHttpException('Seule une mission proposée (non acceptée) peut être réassignée.');
            }
            $livreur = User::query()->whereKey($livreurId)->lockForUpdate()->first();
            if ($livreur === null) {
                throw new NotFoundHttpException('Livreur introuvable.');
            }
            if ($livreur->role !== User::ROLE_LIVREUR || $livreur->statut_livreur !== Statut::APPROVED
                || $livreur->statut !== 'actif' || ! $livreur->hasActiveLivreurPlan()) {
                throw new ConflictHttpException('Livreur non approuvé, non actif ou sans abonnement livreur en cours.');
            }
            $destination = trim((string) ($mission->commune_destination ?? ''));
            $snapshot = null;
            if ($destination !== '') {
                $snapshot = $this->tarifActif($livreurId, $destination);
                if ($snapshot === null) {
                    throw new ConflictHttpException('Aucun tarif actif du livreur pour la commune de destination.');
                }
            }
            if ($livreur->id !== $mission->livreur_id) {
                $this->verifierLimiteMissionsActives($livreurId);
            }
            $mission->update([
                'livreur_id' => $livreur->id,
                'tarif_snapshot_fcfa' => $snapshot,
            ]);

            return $mission->fresh();
        });
    }

    /** Candidats auto classés : tier, puis moins de missions actives, puis candidature la plus ancienne. */
    private function candidatsAutoClasses(?string $enlevement, ?string $destination, array $exclus): array
    {
        $candidats = User::query()
            ->where('role', User::ROLE_LIVREUR)
            ->where('statut_livreur', Statut::APPROVED)
            ->where('statut', 'actif')
            ->whereNotIn('id', $exclus)
            ->get(['id', 'created_at']);
        if ($candidats->isEmpty()) {
            return [];
        }
        $ids = $candidats->pluck('id')->all();
        $candidatures = CandidatureLivreur::query()
            ->whereIn('user_id', $ids)->where('statut', Statut::APPROVED)
            ->orderByDesc('created_at')
            ->get(['user_id', 'commune_residence', 'zones_couvertes', 'created_at'])
            ->groupBy('user_id')->map(fn ($rows) => $rows->first());
        $charges = Livraison::query()
            ->whereIn('livreur_id', $ids)
            ->whereIn('statut', Livraison::MISSIONS_COMPTABLES)
            ->selectRaw('livreur_id, COUNT(*) as nb')
            ->groupBy('livreur_id')->pluck('nb', 'livreur_id');

        $classes = [];
        foreach ($candidats as $livreur) {
            if (! $livreur->hasActiveLivreurPlan()) {
                continue;
            }
            $candidature = $candidatures->get($livreur->id);
            if ($candidature === null) {
                continue;
            }
            $zones = is_array($candidature->zones_couvertes) ? $candidature->zones_couvertes : [];
            $tier = self::tierAutomatique($candidature->commune_residence, $zones, $enlevement, $destination);
            if ($tier === null) {
                continue;
            }
            $classes[] = [
                'livreur_id' => $livreur->id,
                'tier' => $tier,
                'charge' => (int) ($charges->get($livreur->id) ?? 0),
                'candidature_at' => $candidature->created_at,
                'utilisateur_at' => $livreur->created_at,
            ];
        }
        usort($classes, function (array $a, array $b): int {
            if ($a['tier'] !== $b['tier']) {
                return $a['tier'] <=> $b['tier'];
            }
            if ($a['charge'] !== $b['charge']) {
                return $a['charge'] <=> $b['charge'];
            }
            $cmp = $a['candidature_at'] <=> $b['candidature_at'];

            return $cmp !== 0 ? $cmp : $a['utilisateur_at'] <=> $b['utilisateur_at'];
        });

        return $classes;
    }

    /**
     * Tente de créer la ligne assignée au meilleur candidat (re-vérification
     * complète des gates sous verrou utilisateur). Aucun appel réseau ici :
     * les appelants notifient escrow après commit.
     */
    private function tenterCreationAssigne(
        string $transactionRef,
        ?string $communeEnlevement,
        ?string $communeDestination,
        array $exclus
    ): ?Livraison {
        $destination = $communeDestination !== null ? trim($communeDestination) : '';
        foreach ($this->candidatsAutoClasses($communeEnlevement, $communeDestination, $exclus) as $candidat) {
            try {
                $creee = DB::transaction(function () use ($transactionRef, $destination, $communeEnlevement, $exclus, $candidat): ?Livraison {
                    $livreur = User::query()->whereKey($candidat['livreur_id'])->lockForUpdate()->first();
                    if ($livreur === null
                        || $livreur->role !== User::ROLE_LIVREUR
                        || $livreur->statut_livreur !== Statut::APPROVED
                        || $livreur->statut !== 'actif'
                        || ! $livreur->hasActiveLivreurPlan()) {
                        return null;
                    }
                    if ($this->missionActivePourTransaction($transactionRef, true) !== null) {
                        return null; // course : déjà assignée entre-temps
                    }
                    $snapshot = null;
                    if ($destination !== '') {
                        $snapshot = $this->tarifActif($livreur->id, $destination);
                        if ($snapshot === null) {
                            return null;
                        }
                    }
                    $charge = Livraison::query()
                        ->where('livreur_id', $livreur->id)
                        ->whereIn('statut', Livraison::MISSIONS_COMPTABLES)->count();
                    if ($charge >= Livraison::MAX_MISSIONS_ACTIVES) {
                        return null;
                    }
                    $mission = Livraison::create([
                        'transaction_ref' => $transactionRef,
                        'livreur_id' => $livreur->id,
                        'statut' => Livraison::STATUT_PROPOSEE,
                        'commune_enlevement' => $communeEnlevement !== null && trim($communeEnlevement) !== '' ? trim($communeEnlevement) : null,
                        'commune_destination' => $destination !== '' ? $destination : null,
                        'tarif_snapshot_fcfa' => $snapshot,
                        'livreurs_exclus' => array_values(array_unique($exclus)),
                    ]);
                    $this->audit->record('mission.auto_assignee', null, null, [
                        'transaction_ref' => $transactionRef,
                        'livreur_id' => $livreur->id,
                        'tier' => $candidat['tier'],
                        'commune_destination' => $destination !== '' ? $destination : null,
                        'tarif_snapshot_fcfa' => $snapshot,
                    ]);

                    return $mission;
                });
            } catch (QueryException) {
                return $this->missionActivePourTransaction($transactionRef); // unique partiel : perdant de course
            }
            if ($creee !== null) {
                return $creee;
            }
        }

        return null;
    }

    /**
     * Classement des candidats éligibles à une attribution (admin, Lot 2.2) :
     * livreurs approuvés, actifs, avec abonnement livreur en cours, triés
     * residence > zone > aucune, puis moins de missions actives, puis
     * candidature la plus ancienne (même départage que le moteur auto).
     *
     * @return array<int, array<string, mixed>>
     */
    public function classementCandidats(?string $communeEnlevement = null, ?string $communeDestination = null): array
    {
        $candidats = User::query()
            ->where('role', User::ROLE_LIVREUR)
            ->where('statut_livreur', Statut::APPROVED)
            ->where('statut', 'actif')
            ->get(['id', 'nom']);
        if ($candidats->isEmpty()) {
            return [];
        }
        $ids = $candidats->pluck('id')->all();
        $candidatures = CandidatureLivreur::query()
            ->whereIn('user_id', $ids)->where('statut', Statut::APPROVED)
            ->orderByDesc('created_at')
            ->get(['user_id', 'commune_residence', 'zones_couvertes'])
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->first());

        $rangs = ['residence' => 0, 'zone' => 1, 'aucune' => 2];
        $lignes = [];
        foreach ($candidats as $livreur) {
            if (! $livreur->hasActiveLivreurPlan()) {
                continue;
            }
            $candidature = $candidatures->get($livreur->id);
            $residence = $candidature?->commune_residence;
            $zones = is_array($candidature?->zones_couvertes) ? $candidature->zones_couvertes : [];
            $marqueur = self::correspondance($residence, $zones, $communeEnlevement, $communeDestination);
            $lignes[] = [
                'rang' => $rangs[$marqueur],
                'charge' => Livraison::query()->where('livreur_id', $livreur->id)
                    ->whereIn('statut', Livraison::MISSIONS_COMPTABLES)->count(),
                'candidature_at' => $candidature?->created_at,
                'data' => [
                    'livreur_id' => $livreur->id,
                    'prenom' => collect(explode(' ', trim((string) $livreur->nom)))->filter()->first() ?? '',
                    'correspondance' => $marqueur,
                    'commune_residence' => $residence,
                    'zones_couvertes' => $zones,
                    'tarif_destination' => $communeDestination !== null && trim($communeDestination) !== ''
                        ? $this->tarifActif($livreur->id, $communeDestination)
                        : null,
                ],
            ];
        }
        usort($lignes, function (array $a, array $b): int {
            if ($a['rang'] !== $b['rang']) {
                return $a['rang'] <=> $b['rang'];
            }
            if ($a['charge'] !== $b['charge']) {
                return $a['charge'] <=> $b['charge'];
            }

            return $a['candidature_at'] <=> $b['candidature_at'];
        });

        return array_map(fn (array $l): array => $l['data'], $lignes);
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
            true,
            [],
            true
        );
    }

    /**
     * Refus d'une mission proposée par son livreur : la mission passe `refusee`
     * (non bloquante pour la transaction) et le système assigne aussitôt le
     * suivant éligible dans la même transaction (refuseurs exclus :
     * historique refusee + livreurs_exclus accumulés, reportés sur la
     * nouvelle ligne) ; sans suivant, une ligne `en_attente` succède avec
     * les communes de la ligne refusée et les exclusions accumulées.
     * Idempotent : un second refus ne modifie ni le statut ni le motif.
     */
    public function refuser(string $missionId, string $livreurId, ?string $motif = null): Livraison
    {
        if (! Str::isUuid($missionId)) {
            throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
        }

        $txRef = null;
        $successeur = null;
        $mission = DB::transaction(function () use ($missionId, $livreurId, $motif, &$txRef, &$successeur): Livraison {
            $mission = Livraison::whereKey($missionId)->lockForUpdate()->first();
            if ($mission === null || $mission->livreur_id !== $livreurId) {
                throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
            }
            if ($mission->statut === Livraison::STATUT_REFUSEE) {
                return $mission; // rejeu idempotent : aucun effet supplémentaire
            }
            if ($mission->statut !== Livraison::STATUT_PROPOSEE) {
                throw new ConflictHttpException('Transition de mission interdite.');
            }
            $txRef = (string) $mission->transaction_ref;
            $mission->update([
                'statut' => Livraison::STATUT_REFUSEE,
                ...($motif === null ? [] : ['motif_refus' => $motif]),
            ]);
            $exclus = array_values(array_unique([
                ...((array) ($mission->livreurs_exclus ?? [])),
                ...$this->livreursExclusPourTransaction($txRef),
            ]));
            $successeur = $this->tenterCreationAssigne(
                $txRef, $mission->commune_enlevement, $mission->commune_destination, $exclus
            ) ?? $this->creerLigneEnAttente(
                $txRef, $mission->commune_enlevement, $mission->commune_destination, $exclus
            );

            return $mission->fresh();
        });

        if ($successeur !== null && $successeur->statut === Livraison::STATUT_PROPOSEE && $txRef !== null) {
            $this->appelerEscrow(
                fn () => $this->internal->marquerRemiseRequise($txRef),
                'remise-requise',
                $txRef,
            );
        }

        return $mission;
    }

    /** Démarrage de la livraison après acceptation (idempotent si déjà en cours). */
    public function demarrer(string $missionId, string $livreurId): Livraison
    {
        return $this->transitionLivreur(
            $missionId,
            $livreurId,
            Livraison::STATUT_EN_COURS,
            [Livraison::STATUT_ACCEPTEE],
            true,
            [],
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
     * Marquer livrée par le livreur assigné : en_cours → livree (idempotent,
     * plan non exigé — sortie de clôture), puis confirmation de remise
     * poussée à escrow APRÈS commit (best-effort idempotent comme
     * transition()) ; aucun PIN/montant — le PIN reste saisi par le vendeur.
     */
    public function marquerLivree(string $missionId, string $livreurId): Livraison
    {
        $mission = $this->transitionLivreur(
            $missionId,
            $livreurId,
            Livraison::STATUT_LIVREE,
            [Livraison::STATUT_EN_COURS],
            true
        );

        if ($mission->statut === Livraison::STATUT_LIVREE) {
            $this->appelerEscrow(
                fn () => $this->internal->confirmerRemise($mission->transaction_ref),
                'remise-confirmee',
                (string) $mission->transaction_ref
            );
        }

        return $mission;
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
     *
     * Lot 2 : `$exigerPlanLivreur` (acceptation, démarrage) ne s'applique qu'à
     * une transition réelle — jamais à un rejeu idempotent d'une action déjà
     * appliquée avant expiration, et jamais aux sorties de clôture
     * (refus/échec/reprise/livrée restent possibles plan expiré).
     */
    private function transitionLivreur(
        string $missionId,
        string $livreurId,
        string $cible,
        array $depuis,
        bool $idempotent = false,
        array $attributs = [],
        bool $exigerPlanLivreur = false
    ): Livraison {
        if (! Str::isUuid($missionId)) {
            throw new NotFoundHttpException('Mission introuvable pour ce livreur.');
        }

        return DB::transaction(function () use ($missionId, $livreurId, $cible, $depuis, $idempotent, $attributs, $exigerPlanLivreur): Livraison {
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
            if ($exigerPlanLivreur) {
                $livreur = User::query()->select(['id'])->whereKey($livreurId)->first();
                if ($livreur === null || ! $livreur->hasActiveLivreurPlan()) {
                    throw new ConflictHttpException('Abonnement livreur inactif ou expiré.');
                }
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
