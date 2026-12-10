<?php

namespace App\Http\Controllers;

use App\Http\Resources\SupportAuditLogResource;
use App\Http\Resources\SupportMessageResource;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportAuditLog;
use App\Models\SupportTicket;
use App\Services\SupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Service client — back-office admin.
 *
 * Le rôle admin est vérifié par le contrôleur (X-User-Role injecté par le
 * gateway, jamais par le client). Toutes les actions sont journalisées dans
 * support_audit_log (append-only).
 */
class AdminSupportController extends Controller
{
    public function __construct(private readonly SupportService $support) {}

    /** File des tickets, filtrable par statut et catégorie. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->assertAdmin($request);

        $requete = $request->validate([
            'statut' => ['nullable', 'string', 'in:'.SupportTicket::STATUT_OUVERT.','.SupportTicket::STATUT_TRAITE.','.SupportTicket::STATUT_CLOS],
            'categorie' => ['nullable', 'string', 'in:'.implode(',', SupportTicket::CATEGORIES)],
            'role' => ['nullable', 'string', 'in:'.implode(',', SupportTicket::ROLES_DEMANDEURS)],
        ]);

        $tickets = SupportTicket::query()
            ->select(['id', 'demandeur_id', 'demandeur_role', 'categorie', 'sujet', 'statut', 'priorite', 'reference_metier', 'assigned_admin_id', 'derniere_reponse_at', 'clos_le', 'created_at', 'updated_at'])
            ->when($requete['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($requete['categorie'] ?? null, fn ($q, $v) => $q->where('categorie', $v))
            ->when($requete['role'] ?? null, fn ($q, $v) => $q->where('demandeur_role', $v))
            ->latest()
            ->paginate(20);

        return SupportTicketResource::collection($tickets);
    }

    /** Détail d'un ticket (avec son fil). */
    public function show(Request $request, string $id): SupportTicketResource
    {
        $this->assertAdmin($request);

        $ticket = SupportTicket::with('messages')->findOrFail($id);

        return new SupportTicketResource($ticket);
    }

    /** Réponse de l'admin au demandeur. */
    public function storeMessage(Request $request, string $id): JsonResponse
    {
        $this->assertAdmin($request);

        $ticket = SupportTicket::findOrFail($id);
        abort_if($ticket->estClos(), 409, 'Ce ticket est clos : rouvrez-le avant de répondre.');

        $donnees = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
        ]);

        $message = $this->support->repondre(
            $ticket,
            $this->adminId($request),
            'admin',
            true,
            $donnees,
            $request,
        );

        return (new SupportMessageResource($message))
            ->response()
            ->setStatusCode(201);
    }

    /** Change le statut du ticket (ouvert → traité → clos). */
    public function updateStatut(Request $request, string $id): SupportTicketResource
    {
        $this->assertAdmin($request);

        $ticket = SupportTicket::findOrFail($id);
        $donnees = $request->validate([
            'statut' => ['required', 'string', 'in:'.SupportTicket::STATUT_OUVERT.','.SupportTicket::STATUT_TRAITE.','.SupportTicket::STATUT_CLOS],
        ]);

        $ticket = $this->support->changerStatut($ticket, $this->adminId($request), $donnees['statut'], $request);

        return new SupportTicketResource($ticket);
    }

    /** Journal d'audit d'un ticket. */
    public function audit(Request $request, string $id): AnonymousResourceCollection
    {
        $this->assertAdmin($request);

        $ticket = SupportTicket::findOrFail($id);
        $lignes = SupportAuditLog::query()
            ->select(['id', 'ticket_id', 'actor_id', 'actor_role', 'action', 'meta', 'ip', 'user_agent', 'created_at'])
            ->where('ticket_id', $ticket->id)
            ->latest()
            ->paginate(50);

        return SupportAuditLogResource::collection($lignes);
    }

    private function assertAdmin(Request $request): void
    {
        abort_unless(trim((string) $request->header('X-User-Role', '')) === 'admin', 403,
            'Cette action est réservée aux administrateurs.');
    }

    private function adminId(Request $request): string
    {
        $id = trim((string) $request->header('X-User-Id', ''));
        abort_if($id === '', 401, 'Identité manquante.');

        return $id;
    }
}
