<?php

namespace App\Http\Controllers;

use App\Http\Resources\SupportMessageResource;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\SupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Service client — espace du demandeur (particulier, vendeur_pro, livreur).
 *
 * Le demandeur ne manipule QUE ses propres tickets : le contrôle d'accès se
 * fait sur `demandeur_id`, jamais sur le rôle.
 */
class SupportController extends Controller
{
    public function __construct(private readonly SupportService $support) {}

    /** File des tickets du demandeur connecté (paginée). */
    public function index(Request $request): AnonymousResourceCollection
    {
        $userId = $this->userId($request);

        $tickets = SupportTicket::query()
            ->select(['id', 'demandeur_id', 'demandeur_role', 'categorie', 'sujet', 'statut', 'priorite', 'reference_metier', 'assigned_admin_id', 'derniere_reponse_at', 'clos_le', 'created_at', 'updated_at'])
            ->where('demandeur_id', $userId)
            ->latest()
            ->paginate(20);

        return SupportTicketResource::collection($tickets);
    }

    /** Ouvre un ticket. */
    public function store(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'categorie' => ['required', 'string', 'in:'.implode(',', SupportTicket::CATEGORIES)],
            'sujet' => ['required', 'string', 'min:3', 'max:180'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'priorite' => ['nullable', 'string', 'in:'.SupportTicket::PRIORITE_BASSE.','.SupportTicket::PRIORITE_NORMALE.','.SupportTicket::PRIORITE_HAUTE],
            'reference_metier' => ['nullable', 'string', 'max:191'],
        ]);

        $userId = $this->userId($request);
        $role = $this->role($request);

        // L'admin ne demande pas le support : il le traite.
        abort_unless(in_array($role, SupportTicket::ROLES_DEMANDEURS, true), 403,
            'Seuls les particuliers, vendeurs Pro et livreurs ouvrent un ticket.');

        $ticket = $this->support->ouvrir($userId, $role, $donnees + ['request' => $request]);

        return (new SupportTicketResource($ticket))
            ->response()
            ->setStatusCode(201);
    }

    /** Détail d'un ticket du demandeur. */
    public function show(Request $request, string $id): SupportTicketResource
    {
        $ticket = $this->ticketDuDemandeur($request, $id);

        return new SupportTicketResource($ticket->load('messages'));
    }

    /** Ajoute un message dans le fil du ticket. */
    public function storeMessage(Request $request, string $id): JsonResponse
    {
        $ticket = $this->ticketDuDemandeur($request, $id);

        abort_if($ticket->estClos(), 409, 'Ce ticket est clos : ouvrez-en un nouveau.');

        $donnees = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
        ]);

        $message = $this->support->repondre(
            $ticket,
            $this->userId($request),
            $this->role($request),
            false,
            $donnees,
            $request,
        );

        return (new SupportMessageResource($message))
            ->response()
            ->setStatusCode(201);
    }

    /** Ticket du demandeur connecté : 404 si inexistant, 403 si ajeno. */
    private function ticketDuDemandeur(Request $request, string $id): SupportTicket
    {
        $ticket = SupportTicket::with('messages')->find($id);
        abort_if($ticket === null, 404, 'Ticket introuvable.');
        abort_unless($ticket->demandeur_id === $this->userId($request), 403, 'Ce ticket ne vous appartient pas.');

        return $ticket;
    }

    private function userId(Request $request): string
    {
        $id = trim((string) $request->header('X-User-Id', ''));
        abort_if($id === '', 401, 'Identité manquante.');

        return $id;
    }

    private function role(Request $request): string
    {
        return trim((string) $request->header('X-User-Role', ''));
    }
}
