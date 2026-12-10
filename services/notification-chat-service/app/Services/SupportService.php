<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\SupportAuditLog;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Service client — logique métier des tickets.
 *
 * Principes :
 * - l'utilisateur est l'UNIQUE source de vérité de son ticket (comparaison
 *   stricte du demandeur_id, pas de rôle admin) ;
 * - l'action admin est journalisée dans support_audit_log (append-only) ;
 * - la réponse admin notifie le demandeur (in-app immédiat + email via la
 *   file Redis : l'appel HTTP ne fait jamais d'envoi synchrone, règle 17) ;
 * - le support n'appelle JAMAIS l'escrow : un ticket `probleme_paiement`
 *   est une DEMANDE D'ARBITRAGE (les fonds restent bloqués), pas un
 *   mouvement de fonds. Voir marqueurArbitrage() et l'arbitrage Option A.
 */
class SupportService
{
    public function __construct(
        private readonly SupportTargetService $targets,
        private readonly RedisQueue $queue,
    ) {}

    /**
     * Ouvre un ticket pour un demandeur (rôle déjà validé par le contrôleur).
     *
     * @param array<string,mixed> $donnees
     */
    public function ouvrir(string $demandeurId, string $demandeurRole, array $donnees): SupportTicket
    {
        $ticket = DB::transaction(function () use ($demandeurId, $demandeurRole, $donnees) {
            $ticket = SupportTicket::create([
                'demandeur_id' => $demandeurId,
                'demandeur_role' => $demandeurRole,
                'categorie' => $donnees['categorie'],
                'sujet' => $donnees['sujet'],
                'statut' => SupportTicket::STATUT_OUVERT,
                'priorite' => $donnees['priorite'] ?? SupportTicket::PRIORITE_NORMALE,
                'reference_metier' => $donnees['reference_metier'] ?? null,
            ]);

            SupportMessage::create([
                'ticket_id' => $ticket->id,
                'auteur_id' => $demandeurId,
                'auteur_role' => $demandeurRole,
                'auteur_type' => SupportMessage::AUTEUR_DEMANDEUR,
                'contenu' => $donnees['message'],
                'canal_diffusion' => 'in_app',
            ]);

            return $ticket;
        });

        $this->journaliser($ticket, $demandeurId, $demandeurRole, SupportAuditLog::ACTION_TICKET_CREATED, [
            'categorie' => $ticket->categorie,
            'priorite' => $ticket->priorite,
        ], $donnees['request'] ?? null);

        // Accusé de réception : in-app immédiat + email asynchrone.
        $this->notifierDemandeur($ticket, $donnees['request'] ?? null);

        return $ticket->fresh(['messages']);
    }

    /**
     * Ajoute un message au fil. `$estAdmin` détermine l'auteur et le passage
     * du ticket en « traité ».
     *
     * @param array<string,mixed> $donnees
     */
    public function repondre(SupportTicket $ticket, string $auteurId, string $auteurRole, bool $estAdmin, array $donnees, ?Request $request = null): SupportMessage
    {
        $message = DB::transaction(function () use ($ticket, $auteurId, $auteurRole, $estAdmin, $donnees) {
            $message = SupportMessage::create([
                'ticket_id' => $ticket->id,
                'auteur_id' => $auteurId,
                'auteur_role' => $auteurRole,
                'auteur_type' => $estAdmin ? SupportMessage::AUTEUR_ADMIN : SupportMessage::AUTEUR_DEMANDEUR,
                'contenu' => $donnees['message'],
                'canal_diffusion' => 'in_app',
            ]);

            // Une réponse admin fait passer le ticket en « traité » (sauf s'il
            // est clos : la base l'interdit via la contrainte de clôture).
            if ($estAdmin && $ticket->statut === SupportTicket::STATUT_OUVERT) {
                $ticket->update(['statut' => SupportTicket::STATUT_TRAITE, 'derniere_reponse_at' => now()]);
            } elseif (! $estAdmin) {
                $ticket->update(['derniere_reponse_at' => now()]);
            }

            return $message;
        });

        $this->journaliser(
            $ticket,
            $auteurId,
            $auteurRole,
            SupportAuditLog::ACTION_TICKET_REPLIED,
            ['auteur_type' => $estAdmin ? 'admin' : 'demandeur'],
            $request,
        );

        // Le demandeur est notifié de la réponse admin ; l'admin n'est pas
        // notifié de la relance du demandeur (il voit la file en direct).
        if ($estAdmin) {
            $this->notifierDemandeur($ticket, $request, $message->contenu);
        }

        return $message;
    }

    /**
     * Change le statut d'un ticket. Transitions autorisées :
     * ouvert → traité → clos, et ouvert → clos (résolution directe).
     */
    public function changerStatut(SupportTicket $ticket, string $adminId, string $statut, ?Request $request = null): SupportTicket
    {
        $autorise = [
            SupportTicket::STATUT_OUVERT => [SupportTicket::STATUT_TRAITE, SupportTicket::STATUT_CLOS],
            SupportTicket::STATUT_TRAITE => [SupportTicket::STATUT_CLOS, SupportTicket::STATUT_OUVERT],
            SupportTicket::STATUT_CLOS => [],
        ];

        abort_unless(in_array($statut, $autorise[$ticket->statut] ?? [], true), 409,
            'Transition de statut non autorisée.');

        $ticket->update([
            'statut' => $statut,
            'clos_le' => $statut === SupportTicket::STATUT_CLOS ? now() : null,
        ]);

        $this->journaliser(
            $ticket,
            $adminId,
            'admin',
            $statut === SupportTicket::STATUT_CLOS
                ? SupportAuditLog::ACTION_TICKET_CLOSED
                : SupportAuditLog::ACTION_TICKET_STATUS_CHANGED,
            ['statut' => $statut],
            $request,
        );

        return $ticket->fresh();
    }

    /**
     * Notifie le demandeur : notification in-app (immédiate) + email via la
     * file Redis (asynchrone). Un échec de résolution de l'e-mail ne fait
     * jamais échouer l'action.
     */
    public function notifierDemandeur(SupportTicket $ticket, ?Request $request = null, ?string $contenu = null): void
    {
        Notification::create([
            'user_id' => $ticket->demandeur_id,
            'type' => 'support_ticket',
            'titre' => $contenu !== null ? 'Nouvelle réponse du service client' : 'Votre demande a bien été reçue',
            'corps' => $contenu !== null
                ? $contenu
                : 'Nous avons bien reçu votre demande « '.$ticket->sujet.' ». L\'équipe support vous répondra ici.',
            'canal' => 'in_app',
            'source_reference' => $ticket->id,
        ]);

        $demandeur = $this->targets->utilisateur($ticket->demandeur_id);
        $email = $demandeur['email'] ?? null;
        if ($email === null) {
            return;
        }

        // Envoi asynchrone (règle 17) : le worker `chat:work-notifications`
        // traite le job et appelle Brevo avec ses timeouts stricts.
        $this->queue->push($contenu !== null ? 'support.ticket.reponse' : 'support.ticket.accuse', [
            'ticket_id' => $ticket->id,
            'email' => $email,
            'nom' => $demandeur['nom'] ?? '',
            'sujet' => $ticket->sujet,
            'message' => $contenu ?? 'Votre demande « '.$ticket->sujet.' » a bien été enregistrée. L\'équipe support vous répondra ici.',
        ]);
    }

    /** Écrit une ligne dans le journal append-only. */
    public function journaliser(
        SupportTicket $ticket,
        ?string $actorId,
        ?string $actorRole,
        string $action,
        array $meta = [],
        ?Request $request = null,
    ): SupportAuditLog {
        return SupportAuditLog::create([
            'ticket_id' => $ticket->id,
            'actor_id' => $actorId,
            'actor_role' => $actorRole,
            'action' => $action,
            'meta' => $meta === [] ? null : $meta,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
        ]);
    }

    /**
     * Un ticket portant sur une transaction sous séquestre n'est PAS traité
     * comme un mouvement de fonds : c'est une DEMANDE D'ARBITRAGE.
     *
     * Décision d'architecture (lot service client) : le support n'appelle
     * JAMAIS l'escrow — ni en lecture, ni en écriture. Un ticket
     * `probleme_paiement` avec `reference_metier` documente la demande et
     * laisse les fonds BLOQUÉS (état le plus sûr) ; l'arbitrage reste une
     * décision admin prise par le workflow escrow existant. Le support n'est
     * jamais une autorité sur l'état financier d'une transaction.
     */
    public function marqueurArbitrage(?string $referenceMetier): ?string
    {
        return ($referenceMetier !== null && $referenceMetier !== '')
            ? 'Transaction de référence : arbitrage admin requis — les fonds restent bloqués tant que le litige n\'est pas instruit.'
            : null;
    }
}
