<?php

namespace App\Console\Commands;

use App\Models\Abonnement;
use App\Models\User;
use App\Services\RedisEventConsumer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConsumeAuthEvents extends Command
{
    protected $signature = 'auth:consume-events {--once : Traiter un lot puis quitter}';
    protected $description = 'Consomme payment.succeeded et active les abonnements Pro et livreur';

    public function __construct(private readonly RedisEventConsumer $consumer)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        do {
            $lastId = (string) Cache::get('djassa.auth.events.last_id', '0-0');
            $events = $this->consumer->read($lastId);

            foreach ($events as $entry) {
                $this->handleEvent(
                    (string) ($entry['fields']['event'] ?? ''),
                    json_decode($entry['fields']['payload'] ?? '{}', true) ?: []
                );
                $lastId = $entry['id'];
            }
            if ($events !== []) {
                Cache::put('djassa.auth.events.last_id', $lastId, now()->addDay());
            }
            if ($this->option('once')) {
                return self::SUCCESS;
            }
            sleep(1);
        } while (true);
    }

    /**
     * Activation sur payment.succeeded vérifié (contrat figé avec escrow :
     * metadata type=abonnement, formule et montant/devise dans le payload).
     * La ligne abonnement locale fait foi pour la formule — le payload
     * n'est jamais cru sur parole. Seul un pending s'active (rejeu d'un
     * événement déjà traité = no-op). Transaction courte, appel réseau
     * absent, ordre de verrou utilisateur → abonnement.
     * - livreur : ligne seule empilée (debut=max(now, fin_active),
     *   fin=debut+1 mois), users.role/plan/statut_livreur jamais touchés.
     * - pro : comportement historique (promotion vendeur_pro hors
     *   livreur/admin).
     */
    public function handleEvent(string $event, array $payload): void
    {
        if ($event !== 'payment.succeeded' || ($payload['type'] ?? null) !== 'abonnement') {
            return;
        }

        $reference = (string) ($payload['reference'] ?? '');
        if ($reference === '') {
            return;
        }
        $sonde = Abonnement::query()->select(['id', 'utilisateur_id'])
            ->where('reference', $reference)->orWhere('geniuspay_ref', $reference)->first();
        if ($sonde === null) {
            return;
        }

        $planLivreurActive = false;
        DB::transaction(function () use ($sonde, $reference, &$planLivreurActive): void {
            $cible = User::query()->whereKey($sonde->utilisateur_id)->lockForUpdate()->first();
            $abonnement = Abonnement::query()->whereKey($sonde->id)->lockForUpdate()->first();
            if ($cible === null || $abonnement === null
                || $abonnement->statut !== Abonnement::STATUT_PENDING) {
                return; // idempotent : déjà active, résiliée ou inconnue
            }

            $now = now();
            if ($abonnement->formule === Abonnement::FORMULE_LIVREUR) {
                $finActive = Abonnement::query()
                    ->where('utilisateur_id', $cible->id)
                    ->where('formule', Abonnement::FORMULE_LIVREUR)
                    ->where('statut', Abonnement::STATUT_ACTIVE)
                    ->whereKeyNot($abonnement->id)
                    ->whereNotNull('fin_at')
                    ->max('fin_at');
                $debut = $now;
                if ($finActive !== null) {
                    $fin = \Illuminate\Support\Carbon::parse($finActive);
                    if ($fin->isAfter($now)) {
                        $debut = $fin;
                    }
                }
                $abonnement->update([
                    'statut' => Abonnement::STATUT_ACTIVE,
                    'debut_at' => $debut,
                    'fin_at' => $debut->copy()->addMonth(),
                    'cancelled_at' => null,
                ]);
                Log::info('[Auth] Abonnement livreur activé', ['reference' => $reference]);
                $planLivreurActive = true;

                return;
            }

            if ($abonnement->formule !== Abonnement::FORMULE_PRO) {
                return;
            }
            $abonnement->update([
                'statut' => Abonnement::STATUT_ACTIVE,
                'debut_at' => $now,
                'fin_at' => $now->copy()->addMonth(),
                'cancelled_at' => null,
            ]);
            // V1.3 : un abonnement Pro ne promeut jamais un livreur (ni un admin) vers vendeur_pro.
            if (! in_array($cible->role, [User::ROLE_LIVREUR, User::ROLE_ADMIN], true)) {
                $cible->forceFill([
                    'plan_abonnement' => User::PLAN_PRO,
                    'role' => User::ROLE_VENDEUR_PRO,
                    'abonnement_actif_jusqu_au' => $now->copy()->addMonth(),
                ])->save();
            }
            Log::info('[Auth] Abonnement Pro activé', ['reference' => $reference]);
        });

        // Déclencheur attribution automatique : un plan fraîchement activé
        // peut débloquer des missions en attente (TX courte post-commit).
        if ($planLivreurActive) {
            app(\App\Services\MissionLivreurService::class)
                ->retenterMissionsEnAttentePourLivreur((string) $sonde->utilisateur_id);
        }
    }
}
