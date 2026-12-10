<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Service client — tickets de support.
 *
 * Rôles ouvrant un ticket : particulier, vendeur_pro, livreur (jamais admin).
 * Traitement : role admin uniquement.
 */
class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    private const CATEGORIES = [
        'probleme_commande', 'probleme_livraison', 'probleme_paiement',
        'probleme_compte', 'probleme_boutique', 'contestation_produit', 'autre',
    ];

    private function demandeur(string $role = 'particulier'): static
    {
        return $this->withGatewayIdentity(self::USER, $role)->withHeaders(['Accept' => 'application/json']);
    }

    private function admin(): static
    {
        return $this->withGatewayIdentity(self::OTHER, 'admin')->withHeaders(['Accept' => 'application/json']);
    }

    public function test_un_particulier_ouvre_un_ticket_et_le_retrouve_dans_ses_tickets(): void
    {
        $reponse = $this->demandeur('particulier')->postJson('/api/v1/support/tickets', [
            'categorie' => 'probleme_compte',
            'sujet' => 'Je n arrive plus a me connecter',
            'message' => 'Mon telephone a change et je ne recois plus le code OTP.',
        ]);

        $reponse->assertCreated()
            ->assertJsonPath('data.categorie', 'probleme_compte')
            ->assertJsonPath('data.sujet', 'Je n arrive plus a me connecter')
            ->assertJsonPath('data.statut', 'ouvert')
            ->assertJsonPath('data.priorite', 'normale')
            ->assertJsonPath('data.demandeur_role', 'particulier')
            ->assertJsonPath('data.demandeur_id', self::USER)
            ->assertJsonCount(1, 'data.messages');

        $this->assertDatabaseHas('support_tickets', [
            'demandeur_id' => self::USER,
            'categorie' => 'probleme_compte',
            'statut' => 'ouvert',
        ]);
    }

    public function test_un_vendeur_pro_et_un_livreur_peuvent_ouvrir_un_ticket(): void
    {
        foreach (['vendeur_pro', 'livreur'] as $role) {
            $reponse = $this->withGatewayIdentity(self::USER, $role)
                ->withHeaders(['Accept' => 'application/json'])
                ->postJson('/api/v1/support/tickets', [
                    'categorie' => 'probleme_livraison',
                    'sujet' => 'Livraison en attente',
                    'message' => 'Le colis n est pas arrive depuis trois jours.',
                ]);

            $reponse->assertCreated()->assertJsonPath('data.demandeur_role', $role);
        }
    }

    public function test_le_role_admin_ne_peut_pas_ouvrir_un_ticket_comme_demandeur(): void
    {
        $this->admin()->postJson('/api/v1/support/tickets', [
            'categorie' => 'autre',
            'sujet' => 'Question interne',
            'message' => 'Je suis membre de l equipe.',
        ])->assertStatus(403);
    }

    public function test_un_anonyme_ne_peut_pas_ouvrir_un_ticket(): void
    {
        $this->postJson('/api/v1/support/tickets', [
            'categorie' => 'autre',
            'sujet' => 'Sans compte',
            'message' => 'Je ne suis pas connecte.',
        ])->assertStatus(401);
    }

    public function test_une_categorie_inconnue_est_rejetee(): void
    {
        $this->demandeur()->postJson('/api/v1/support/tickets', [
            'categorie' => 'categorie_fantome',
            'sujet' => 'Sujet',
            'message' => 'Message',
        ])->assertStatus(422)->assertJsonValidationErrors(['categorie']);
    }

    public function test_un_sujet_vide_est_rejete(): void
    {
        $this->demandeur()->postJson('/api/v1/support/tickets', [
            'categorie' => 'autre',
            'sujet' => '   ',
            'message' => 'Message',
        ])->assertStatus(422)->assertJsonValidationErrors(['sujet']);
    }

    public function test_un_utilisateur_ne_voit_pas_les_tickets_d_un_autre(): void
    {
        $ticket = SupportTicket::create([
            'demandeur_id' => self::OTHER,
            'demandeur_role' => 'particulier',
            'categorie' => 'probleme_compte',
            'sujet' => 'Ticket prive',
            'statut' => 'ouvert',
            'priorite' => 'normale',
        ]);

        $this->demandeur()->getJson('/api/v1/support/tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->demandeur()->getJson('/api/v1/support/tickets/'.$ticket->id)
            ->assertStatus(403);
    }

    public function test_le_demandeur_peut_repondre_dans_son_ticket(): void
    {
        $ticket = SupportTicket::create([
            'demandeur_id' => self::USER,
            'demandeur_role' => 'particulier',
            'categorie' => 'probleme_compte',
            'sujet' => 'Connexion',
            'statut' => 'ouvert',
            'priorite' => 'normale',
        ]);

        $this->demandeur()->postJson('/api/v1/support/tickets/'.$ticket->id.'/messages', [
            'message' => '补充 information : mon email est bien correct.',
        ])->assertCreated()
            ->assertJsonPath('data.auteur_type', 'demandeur')
            ->assertJsonPath('data.auteur_role', 'particulier');

        $this->assertDatabaseCount('support_messages', 1);
    }

    public function test_on_ne_peut_pas_repondre_dans_un_ticket_clos(): void
    {
        $ticket = SupportTicket::create([
            'demandeur_id' => self::USER,
            'demandeur_role' => 'particulier',
            'categorie' => 'probleme_compte',
            'sujet' => 'Connexion',
            'statut' => 'clos',
            'priorite' => 'normale',
            'clos_le' => now(),
        ]);

        $this->demandeur()->postJson('/api/v1/support/tickets/'.$ticket->id.'/messages', [
            'message' => 'Je rajoute un detail.',
        ])->assertStatus(409);
    }

    public function test_l_admin_repond_et_le_ticket_passe_en_traite(): void
    {
        $ticket = SupportTicket::create([
            'demandeur_id' => self::USER,
            'demandeur_role' => 'particulier',
            'categorie' => 'probleme_compte',
            'sujet' => 'Connexion',
            'statut' => 'ouvert',
            'priorite' => 'normale',
        ]);

        $this->admin()->postJson('/api/v1/admin/support/tickets/'.$ticket->id.'/messages', [
            'message' => 'Bonjour, nous allons verifier votre compte.',
        ])->assertCreated()
            ->assertJsonPath('data.auteur_type', 'admin')
            ->assertJsonPath('data.auteur_role', 'admin');

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'statut' => 'traite',
        ]);
    }

    public function test_un_non_admin_ne_peut_pas_acceder_au_backoffice_support(): void
    {
        $this->demandeur()->getJson('/api/v1/admin/support/tickets')->assertStatus(403);
    }

    public function test_l_admin_voit_la_file_des_tickets_avec_les_roles_demandeurs(): void
    {
        SupportTicket::create([
            'demandeur_id' => self::USER,
            'demandeur_role' => 'livreur',
            'categorie' => 'probleme_livraison',
            'sujet' => 'Colis bloque',
            'statut' => 'ouvert',
            'priorite' => 'normale',
        ]);

        $this->admin()->getJson('/api/v1/admin/support/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.demandeur_role', 'livreur');
    }

    public function test_la_priorite_haute_est_possible_et_refusee_au_dessus_de_haute(): void
    {
        $this->demandeur()->postJson('/api/v1/support/tickets', [
            'categorie' => 'probleme_compte',
            'sujet' => 'Urgence',
            'message' => 'Mon compte est bloque.',
            'priorite' => 'haute',
        ])->assertCreated()->assertJsonPath('data.priorite', 'haute');

        $this->demandeur()->postJson('/api/v1/support/tickets', [
            'categorie' => 'probleme_compte',
            'sujet' => 'Encore',
            'message' => 'Message.',
            'priorite' => 'critique',
        ])->assertStatus(422)->assertJsonValidationErrors(['priorite']);
    }

    public function test_la_creation_du_ticket_emet_une_notification_in_app_et_un_email(): void
    {
        config(['services.brevo.api_key' => 'test-key']);
        Http::fake([
            'api.brevo.com/*' => Http::response([], 201),
            // Resolution interne du demandeur (HMAC) : l'email sert a l'accuse.
            'auth-subscription-service*/internal/auth/users/*' => Http::response([
                'id' => self::USER,
                'nom' => 'Awa Traore',
                'email' => 'awa@example.ci',
                'telephone' => '+2250700000000',
                'role' => 'particulier',
            ]),
        ]);

        $this->demandeur()->postJson('/api/v1/support/tickets', [
            'categorie' => 'probleme_compte',
            'sujet' => 'Connexion',
            'message' => 'Je n arrive plus a me connecter.',
        ])->assertCreated();

        $this->assertDatabaseHas('notifications', [
            'user_id' => self::USER,
            'type' => 'support_ticket',
            'canal' => 'in_app',
        ]);

        // L'envoi d'email passe par la file Redis (regle 17) : un job est enfile.
        $this->assertNotEmpty($this->queue->jobs);
        $this->assertSame('support.ticket.accuse', $this->queue->jobs[0]['type']);
        $this->assertSame('awa@example.ci', $this->queue->jobs[0]['payload']['email']);
    }

    public function test_chaque_action_admin_est_journalisee_dans_l_audit_support(): void
    {
        $ticket = SupportTicket::create([
            'demandeur_id' => self::USER,
            'demandeur_role' => 'particulier',
            'categorie' => 'probleme_compte',
            'sujet' => 'Connexion',
            'statut' => 'ouvert',
            'priorite' => 'normale',
        ]);

        $this->admin()->postJson('/api/v1/admin/support/tickets/'.$ticket->id.'/messages', [
            'message' => 'Nous verifions.',
        ])->assertCreated();

        $this->assertDatabaseHas('support_audit_log', [
            'ticket_id' => $ticket->id,
            'actor_id' => self::OTHER,
            'actor_role' => 'admin',
            'action' => 'ticket.replied',
        ]);
    }

    public function test_le_statut_du_ticket_est_controle_par_la_base(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        SupportTicket::create([
            'demandeur_id' => self::USER,
            'demandeur_role' => 'particulier',
            'categorie' => 'probleme_compte',
            'sujet' => 'Statut invalide',
            'statut' => 'statut_inexistant',
            'priorite' => 'normale',
        ]);
    }
}
