<?php

namespace Tests\Feature;

use App\Models\EncaissementCod;
use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeBrevoNotificationService;
use Tests\TestCase;

/**
 * Cash à la remise en main propre : checkout sans livreur, rendez-vous,
 * acceptation vendeur, confirmations croisées, état final dédié et
 * absence totale de mouvement d'argent plateforme.
 */
class CashRemiseTest extends TestCase
{
    use RefreshDatabase;

    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';
    private const VENDEUR = '22222222-2222-4222-8222-222222222222';
    private const TIERS = '33333333-3333-4333-8333-333333333333';

    private FakeBrevoNotificationService $brevo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->internal->article['prix_actuel'] = 20000;
        // Brevo simulé et inspectable pour les notifications cash (aucun réseau).
        $this->brevo = new FakeBrevoNotificationService();
        $this->app->instance(BrevoNotificationService::class, $this->brevo);
    }

    private function transactionCash(array $attrs = []): Transaction
    {
        return Transaction::create(array_merge([
            'acheteur_id' => self::ACHETEUR,
            'vendeur_id' => self::VENDEUR,
            'article_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'mode_paiement' => Transaction::MODE_COD,
            'montant' => 20000,
            'escrow_status' => Transaction::ESCROW_INITIATED,
        ], $attrs));
    }

    /** Rendez-vous déjà accepté (état de départ des tests de confirmation). */
    private function rendezVousAccepte(Transaction $tx): Transaction
    {
        $tx->update([
            'point_rendez_vous' => 'Marché de Cocody, entrée principale',
            'rendez_vous_at' => now()->addDay(),
            'rendez_vous_accepte_at' => now(),
        ]);

        return $tx->refresh();
    }

    /** Rendez-vous proposé mais non encore accepté (état de départ des tests de refus). */
    private function rendezVousPropose(Transaction $tx): Transaction
    {
        $tx->update([
            'point_rendez_vous' => 'Marché de Cocody, entrée principale',
            'rendez_vous_at' => now()->addDay()->seconds(0),
        ]);

        return $tx->refresh();
    }

    private function url(Transaction $tx, string $action): string
    {
        return '/api/v1/escrow/transactions/'.$tx->id.'/'.$action;
    }

    public function test_checkout_cash_main_propre_sans_livreur(): void
    {
        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'cod',
                'point_rendez_vous' => 'Marché de Cocody, entrée principale',
                'rendez_vous_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertOk()
            ->assertJsonPath('mode_paiement', 'cod');

        $tx = Transaction::firstOrFail();
        $this->assertSame(Transaction::MODE_COD, $tx->mode_paiement);
        $this->assertNull($tx->livreur_id);
        $this->assertNull($tx->geniuspay_ref);
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->escrow_status);
        $this->assertSame('20000.00', $tx->montant);
        $this->assertSame('0.00', $tx->frais_escrow);
        $this->assertSame('Marché de Cocody, entrée principale', $tx->point_rendez_vous);
        $this->assertNotNull($tx->rendez_vous_at);
        $this->assertSame(0, EncaissementCod::count());
    }

    public function test_checkout_cash_refuse_livreur_et_frais_de_livraison(): void
    {
        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat', 'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'cod', 'livreur_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'mode_paiement_invalide');
        $this->assertSame(0, Transaction::count());

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat', 'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'cod', 'livraison_fcfa' => 2000, 'mode_remise' => 'main_propre',
            ])
            ->assertStatus(422);
        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_livraison_sans_livreur_reste_refusee(): void
    {
        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'livraison',
                'mode_remise' => 'livraison',
            ])
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'mode_paiement_invalide');

        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_livraison_sans_mode_remise_reste_inchange(): void
    {
        // Compatibilité : un client existant qui n'envoie pas mode_remise
        // garde l'exigence de livreur historique.
        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'livraison',
            ])
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'mode_paiement_invalide');
    }

    public function test_acheteur_fixe_le_rendez_vous(): void
    {
        $tx = $this->transactionCash();
        $date = now()->addDays(2);

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'rendez-vous'), [
                'point_rendez_vous' => '  Devant la pharmacie de Yopougon  ',
                'rendez_vous_at' => $date->toIso8601String(),
            ])
            ->assertOk()
            ->assertJsonPath('data.point_rendez_vous', 'Devant la pharmacie de Yopougon');

        $tx->refresh();
        $this->assertSame('Devant la pharmacie de Yopougon', $tx->point_rendez_vous);
        $this->assertEqualsWithDelta($date->timestamp, $tx->rendez_vous_at->timestamp, 2);
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_fixe')->count());
    }

    public function test_rendez_vous_date_passee_refusee(): void
    {
        $tx = $this->transactionCash();

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'rendez-vous'), [
                'point_rendez_vous' => 'Devant le marché',
                'rendez_vous_at' => now()->subMinute()->toIso8601String(),
            ])
            ->assertStatus(422);

        $this->assertNull($tx->refresh()->point_rendez_vous);
    }

    public function test_rendez_vous_point_de_201_caracteres_refuse(): void
    {
        $tx = $this->transactionCash();

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'rendez-vous'), [
                'point_rendez_vous' => str_repeat('a', 201),
                'rendez_vous_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertStatus(422);

        $this->assertNull($tx->refresh()->point_rendez_vous);
    }

    public function test_rendez_vous_refuse_a_un_tiers_et_au_vendeur(): void
    {
        $tx = $this->transactionCash();
        $payload = ['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()->toIso8601String()];

        $this->withGatewayIdentity(self::TIERS)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertStatus(403);
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertStatus(403);
        $this->assertNull($tx->refresh()->point_rendez_vous);
    }

    public function test_vendeur_accepte_le_rendez_vous(): void
    {
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()]);

        // L'acheteur ne peut pas accepter son propre rendez-vous.
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertStatus(403);

        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->assertNotNull($tx->refresh()->rendez_vous_accepte_at);

        // Rejeu idempotent : même horodatage, pas de second audit.
        $accepte = $tx->refresh()->rendez_vous_accepte_at;
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->assertSame($accepte->toIso8601String(), $tx->refresh()->rendez_vous_accepte_at->toIso8601String());
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_accepte')->count());
    }

    public function test_acceptation_sans_rendez_vous_refusee(): void
    {
        $tx = $this->transactionCash();

        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/accepter'))
            ->assertStatus(409);
    }

    public function test_confirmation_avant_acceptation_refusee(): void
    {
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()]);

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertStatus(409);

        $this->assertNull($tx->refresh()->cash_confirme_acheteur_at);
    }

    public function test_confirmation_d_un_tiers_refusee(): void
    {
        $tx = $this->rendezVousAccepte($this->transactionCash());

        $this->withGatewayIdentity(self::TIERS)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertStatus(403);
    }

    public function test_une_confirmation_etat_intermediaire_puis_les_deux_termine(): void
    {
        $tx = $this->rendezVousAccepte($this->transactionCash());

        // Une seule confirmation : état intermédiaire, rien de final.
        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertOk()
            ->assertJsonPath('termine', false)
            ->assertJsonPath('deja_confirme', false);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->escrow_status);
        $this->assertNotNull($tx->cash_confirme_acheteur_at);
        $this->assertNull($tx->cash_confirme_vendeur_at);
        $this->assertNotContains('setArticleStatut', array_column($this->internal->calls, 0));

        // Deuxième confirmation : état final dédié + article sold.
        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertOk()
            ->assertJsonPath('termine', true)
            ->assertJsonPath('article_sold', true);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_CASH_COMPLETED, $tx->escrow_status);
        $this->assertNotNull($tx->cash_confirme_vendeur_at);
        $this->assertContains(['setArticleStatut', $tx->article_id, 'sold'], $this->internal->calls);

        // AUCUN mouvement d'argent plateforme.
        $this->assertNotContains('creditWallet', array_column($this->internal->calls, 0));
        $this->assertNotContains('debitWallet', array_column($this->internal->calls, 0));
        $this->assertSame(0, Reversement::count());
        $this->assertSame(0, Remboursement::count());
        $this->assertSame([], $this->events->events);
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.termine')->count());
    }

    public function test_rejeu_confirmation_idempotent(): void
    {
        $tx = $this->rendezVousAccepte($this->transactionCash());
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $tx->refresh();
        $acheteur = $tx->cash_confirme_acheteur_at->toIso8601String();
        $audits = DB::table('escrow_audit_logs')->count();
        $appelsArticle = count(array_filter($this->internal->calls, fn (array $c) => $c[0] === 'setArticleStatut'));

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertOk()
            ->assertJsonPath('deja_confirme', true)
            ->assertJsonPath('termine', true);

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_CASH_COMPLETED, $tx->escrow_status);
        $this->assertSame($acheteur, $tx->cash_confirme_acheteur_at->toIso8601String());
        $this->assertSame($audits, DB::table('escrow_audit_logs')->count());
        $this->assertSame($appelsArticle, count(array_filter($this->internal->calls, fn (array $c) => $c[0] === 'setArticleStatut')));
    }

    /* ------------------------------------------------------------------
     |  Notifications e-mail des transitions cash (Brevo simulé)
     * ------------------------------------------------------------------ */

    private function profils(): void
    {
        $this->internal->users[self::ACHETEUR] = ['id' => self::ACHETEUR, 'email' => 'acheteur@example.ci', 'nom' => 'Acheteur Test'];
        $this->internal->users[self::VENDEUR] = ['id' => self::VENDEUR, 'email' => 'vendeur@example.ci', 'nom' => 'Vendeur Test'];
    }

    public function test_rendez_vous_propose_notifie_le_vendeur(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $date = now()->addDays(2)->seconds(0);

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'rendez-vous'), [
                'point_rendez_vous' => 'Devant la pharmacie de Yopougon',
                'rendez_vous_at' => $date->toIso8601String(),
            ])->assertOk();

        $this->assertCount(1, $this->brevo->emails);
        $mail = $this->brevo->emails[0];
        $this->assertSame('vendeur@example.ci', $mail['to']);
        $this->assertStringContainsString('rendez-vous', mb_strtolower($mail['sujet']));
        $this->assertStringContainsString('Devant la pharmacie de Yopougon', $mail['html']);
        $this->assertStringContainsString($date->format('d/m/Y'), $mail['html']);
    }

    public function test_rejeu_du_rendez_vous_ne_renvoie_pas_de_notification(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $payload = [
            'point_rendez_vous' => 'Devant la pharmacie de Yopougon',
            'rendez_vous_at' => now()->addDays(2)->toIso8601String(),
        ];

        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();

        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_fixe')->count());
    }

    public function test_acceptation_notifie_l_acheteur_une_seule_fois(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()]);

        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();

        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame('acheteur@example.ci', $this->brevo->emails[0]['to']);
        $this->assertStringContainsString('accepté', mb_strtolower($this->brevo->emails[0]['sujet']));
    }

    public function test_cloture_notifiee_aux_deux_et_echec_brevo_ne_bloque_pas(): void
    {
        $this->profils();
        $tx = $this->rendezVousAccepte($this->transactionCash());
        $this->brevo->resultat = false; // panne Brevo simulée

        // Une seule confirmation : aucun e-mail, état intermédiaire.
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $this->assertCount(0, $this->brevo->emails);

        // Seconde confirmation : clôture, malgré l'échec d'envoi.
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'cash/confirmer'))
            ->assertOk()->assertJsonPath('termine', true);

        $this->assertSame(Transaction::ESCROW_CASH_COMPLETED, $tx->refresh()->escrow_status);
        $this->assertCount(2, $this->brevo->emails);
        $destinataires = array_column($this->brevo->emails, 'to');
        sort($destinataires);
        $this->assertSame(['acheteur@example.ci', 'vendeur@example.ci'], $destinataires);
        $this->assertStringContainsString('terminée', mb_strtolower($this->brevo->emails[0]['sujet']));

        // Rejeu : ni nouvel e-mail ni nouvel effet.
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $this->assertCount(2, $this->brevo->emails);
    }

    /* ------------------------------------------------------------------
     |  Signalisation du rendez-vous proposé au checkout (audit +
     |  e-mail vendeur + événement Redis), une seule fois par transition
     * ------------------------------------------------------------------ */

    public function test_checkout_cash_signale_le_rendez_vous_au_vendeur(): void
    {
        $this->profils();
        $date = now()->addDay()->seconds(0);
        $cle = (string) Str::uuid();
        $payload = [
            'type' => 'achat',
            'article_id' => (string) Str::uuid(),
            'mode_paiement' => 'cod',
            'point_rendez_vous' => 'Marché de Cocody, entrée principale',
            'rendez_vous_at' => $date->toIso8601String(),
        ];

        $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', $cle)
            ->postJson('/api/v1/escrow/checkout', $payload)
            ->assertOk()
            ->assertJsonPath('mode_paiement', 'cod');

        $tx = Transaction::firstOrFail();
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->where('action', 'cash.rendez_vous_fixe')->count());
        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame('vendeur@example.ci', $this->brevo->emails[0]['to']);

        $proposes = array_values(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_proposed'));
        $this->assertCount(1, $proposes);
        $this->assertSame($tx->id, $proposes[0]['payload']['transaction_id']);
        $this->assertSame(self::VENDEUR, $proposes[0]['payload']['user_id']);
        $this->assertSame(self::ACHETEUR, $proposes[0]['payload']['acheteur_id']);
        $this->assertSame(self::VENDEUR, $proposes[0]['payload']['vendeur_id']);
        $this->assertSame('Marché de Cocody, entrée principale', $proposes[0]['payload']['point_rendez_vous']);
        $this->assertSame($tx->rendez_vous_at->toIso8601String(), $proposes[0]['payload']['rendez_vous_at']);
        $this->assertSame('cash-rdv:'.$tx->id.':'.$tx->rendez_vous_at->timestamp, $proposes[0]['payload']['reference']);

        // Rejeu idempotent du checkout : aucun second audit/e-mail/événement.
        $this->withGatewayIdentity(self::ACHETEUR)
            ->withHeader('Idempotency-Key', $cle)
            ->postJson('/api/v1/escrow/checkout', $payload)
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        $this->assertSame(1, Transaction::count());
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->where('action', 'cash.rendez_vous_fixe')->count());
        $this->assertCount(1, $this->brevo->emails);
        $this->assertCount(1, array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_proposed'));
    }

    public function test_checkout_cash_sans_rendez_vous_ne_signale_rien(): void
    {
        $this->profils();

        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'cod',
            ])
            ->assertOk()
            ->assertJsonPath('mode_paiement', 'cod');

        $tx = Transaction::firstOrFail();
        $this->assertSame(0, DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->count());
        $this->assertSame([], $this->events->events);
        $this->assertCount(0, $this->brevo->emails);
    }

    public function test_fixer_rendez_vous_publie_l_evenement_proposed_une_seule_fois(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $date = now()->addDays(2)->seconds(0);
        $payload = [
            'point_rendez_vous' => 'Devant la pharmacie de Yopougon',
            'rendez_vous_at' => $date->toIso8601String(),
        ];

        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();
        // Rejeu identique : ni second audit, ni second e-mail, ni second événement.
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();

        $tx->refresh();
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->where('action', 'cash.rendez_vous_fixe')->count());
        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame('vendeur@example.ci', $this->brevo->emails[0]['to']);

        $proposes = array_values(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_proposed'));
        $this->assertCount(1, $proposes);
        $this->assertSame($tx->id, $proposes[0]['payload']['transaction_id']);
        $this->assertSame(self::VENDEUR, $proposes[0]['payload']['user_id']);
        $this->assertSame(self::ACHETEUR, $proposes[0]['payload']['acheteur_id']);
        $this->assertSame(self::VENDEUR, $proposes[0]['payload']['vendeur_id']);
        $this->assertSame('Devant la pharmacie de Yopougon', $proposes[0]['payload']['point_rendez_vous']);
        $this->assertSame($tx->rendez_vous_at->toIso8601String(), $proposes[0]['payload']['rendez_vous_at']);
        $this->assertSame('cash-rdv:'.$tx->id.':'.$tx->rendez_vous_at->timestamp, $proposes[0]['payload']['reference']);
    }

    public function test_accepter_rendez_vous_publie_l_evenement_accepted_une_seule_fois(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()->seconds(0)]);
        $tx->refresh();

        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        // Rejeu : aucun second événement, aucun second e-mail, aucun second audit.
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();

        $this->assertSame(1, DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->where('action', 'cash.rendez_vous_accepte')->count());
        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame('acheteur@example.ci', $this->brevo->emails[0]['to']);

        $acceptes = array_values(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_accepted'));
        $this->assertCount(1, $acceptes);
        $this->assertSame($tx->id, $acceptes[0]['payload']['transaction_id']);
        $this->assertSame(self::ACHETEUR, $acceptes[0]['payload']['user_id']);
        $this->assertSame(self::ACHETEUR, $acceptes[0]['payload']['acheteur_id']);
        $this->assertSame(self::VENDEUR, $acceptes[0]['payload']['vendeur_id']);
        $this->assertSame('Devant le marché', $acceptes[0]['payload']['point_rendez_vous']);
        $this->assertSame($tx->rendez_vous_at->toIso8601String(), $acceptes[0]['payload']['rendez_vous_at']);
        $this->assertSame('cash-rdv-ok:'.$tx->id, $acceptes[0]['payload']['reference']);
    }

    /* ------------------------------------------------------------------
     |  Consultation : un vendeur non-admin filtre escrow_status dans son
     |  périmètre et reçoit les champs cash/rendez-vous (contrat frontend
     |  Messages.jsx pendingCashTransactions + CashHandoffCard)
     * ------------------------------------------------------------------ */

    public function test_liste_vendeur_filtre_escrow_status_et_expose_le_cash(): void
    {
        $cash = $this->transactionCash();
        $cash->update([
            'point_rendez_vous' => 'Marché de Cocody, entrée principale',
            'rendez_vous_at' => now()->addDay(),
        ]);

        // Même vendeur, hors filtre : plateforme terminée, jamais retournée
        // avec ?escrow_status=initiated.
        $released = $this->transactionCash([
            'mode_paiement' => Transaction::MODE_PLATEFORME,
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
        ]);

        // Périmètre : le filtre ne doit jamais élargir au-delà des parties.
        $autre = $this->transactionCash(['vendeur_id' => self::TIERS]);
        $autre->update([
            'point_rendez_vous' => 'Marché de Yopougon',
            'rendez_vous_at' => now()->addDay(),
        ]);

        $response = $this->withGatewayIdentity(self::VENDEUR, 'vendeur_pro')
            ->getJson('/api/v1/escrow/transactions?escrow_status=initiated')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $cash->id)
            ->assertJsonPath('data.0.mode_paiement', 'cod')
            ->assertJsonPath('data.0.escrow_status', 'initiated')
            ->assertJsonPath('data.0.point_rendez_vous', 'Marché de Cocody, entrée principale');

        $this->assertArrayHasKey('rendez_vous_at', $response->json('data.0'));
        $this->assertNotNull($response->json('data.0.rendez_vous_at'));
        $this->assertArrayHasKey('rendez_vous_accepte_at', $response->json('data.0'));

        $ids = array_column($response->json('data'), 'id');
        $this->assertNotContains($released->id, $ids);
        $this->assertNotContains($autre->id, $ids);
    }

    /* ------------------------------------------------------------------
     |  Refus du rendez-vous par le vendeur (contrat gelé frontend)
     * ------------------------------------------------------------------ */

    public function test_vendeur_refuse_le_rendez_vous(): void
    {
        $this->profils();
        $tx = $this->rendezVousPropose($this->transactionCash());

        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/refuser'), ['motif' => 'Je ne suis pas disponible ce jour-là.'])
            ->assertOk()
            ->assertJsonPath('data.rendez_vous_refus_motif', 'Je ne suis pas disponible ce jour-là.');

        $tx->refresh();
        $this->assertNotNull($tx->rendez_vous_refuse_at);
        $this->assertSame('Je ne suis pas disponible ce jour-là.', $tx->rendez_vous_refus_motif);
        $this->assertNull($tx->rendez_vous_accepte_at);

        // Audit unique, avec le motif en métadonnées.
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->where('action', 'cash.rendez_vous_refuse')->count());
        $metadata = json_decode((string) DB::table('escrow_audit_logs')->where('transaction_id', $tx->id)->where('action', 'cash.rendez_vous_refuse')->value('metadata'), true);
        $this->assertSame('Je ne suis pas disponible ce jour-là.', $metadata['motif'] ?? null);

        // E-mail acheteur (Brevo simulé) avec le motif.
        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame('acheteur@example.ci', $this->brevo->emails[0]['to']);
        $this->assertStringContainsString('refusé', mb_strtolower($this->brevo->emails[0]['sujet']));
        $this->assertStringContainsString('Je ne suis pas disponible ce jour-là.', $this->brevo->emails[0]['html']);

        // Événement Redis vers la notification in-app de l'acheteur.
        $refuses = array_values(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_refused'));
        $this->assertCount(1, $refuses);
        $payload = $refuses[0]['payload'];
        $this->assertSame($tx->id, $payload['transaction_id']);
        $this->assertSame(self::ACHETEUR, $payload['user_id']);
        $this->assertSame(self::ACHETEUR, $payload['acheteur_id']);
        $this->assertSame(self::VENDEUR, $payload['vendeur_id']);
        $this->assertSame('Marché de Cocody, entrée principale', $payload['point_rendez_vous']);
        $this->assertSame($tx->rendez_vous_at->toIso8601String(), $payload['rendez_vous_at']);
        $this->assertSame('Je ne suis pas disponible ce jour-là.', $payload['motif']);
        $this->assertSame('cash-rdv-ko:'.$tx->id.':'.$tx->rendez_vous_refuse_at->getTimestamp(), $payload['reference']);

        // Exposition sur le détail GET /transactions/{id} (Resource + colonnes consultation).
        $this->withGatewayIdentity(self::ACHETEUR)
            ->getJson('/api/v1/escrow/transactions/'.$tx->id)
            ->assertOk()
            ->assertJsonPath('data.rendez_vous_refus_motif', 'Je ne suis pas disponible ce jour-là.')
            ->assertJsonPath('data.rendez_vous_refuse_at', $tx->rendez_vous_refuse_at->toIso8601String());
    }

    public function test_refus_par_acheteur_ou_tiers_refuse_403(): void
    {
        $tx = $this->rendezVousPropose($this->transactionCash());

        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous/refuser'))->assertStatus(403);
        $this->withGatewayIdentity(self::TIERS)->postJson($this->url($tx, 'rendez-vous/refuser'))->assertStatus(403);

        $this->assertNull($tx->refresh()->rendez_vous_refuse_at);
        $this->assertSame(0, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_refuse')->count());
        $this->assertCount(0, $this->brevo->emails);
    }

    public function test_refus_sans_rendez_vous_refuse_409(): void
    {
        $tx = $this->transactionCash();

        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/refuser'))->assertStatus(409);

        $this->assertNull($tx->refresh()->rendez_vous_refuse_at);
    }

    public function test_refus_apres_acceptation_refuse_409(): void
    {
        $tx = $this->rendezVousAccepte($this->transactionCash());

        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/refuser'))->assertStatus(409);

        $this->assertNull($tx->refresh()->rendez_vous_refuse_at);
        $this->assertNotNull($tx->rendez_vous_accepte_at);
    }

    public function test_double_refus_idempotent(): void
    {
        $this->profils();
        $tx = $this->rendezVousPropose($this->transactionCash());

        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/refuser'), ['motif' => 'Premier motif.'])
            ->assertOk();
        $refuseLe = $tx->refresh()->rendez_vous_refuse_at->toIso8601String();

        // Rejeu : aucun nouvel audit, événement ni e-mail, motif inchangé.
        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/refuser'), ['motif' => 'Second motif.'])
            ->assertOk()
            ->assertJsonPath('data.rendez_vous_refus_motif', 'Premier motif.');

        $this->assertSame($refuseLe, $tx->refresh()->rendez_vous_refuse_at->toIso8601String());
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_refuse')->count());
        $this->assertCount(1, array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_refused'));
        $this->assertCount(1, $this->brevo->emails);
    }

    public function test_accepter_ou_confirmer_apres_refus_refuse_409(): void
    {
        $tx = $this->rendezVousPropose($this->transactionCash());

        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/refuser'))->assertOk();
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertStatus(409);
        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertStatus(409);

        $tx->refresh();
        $this->assertNull($tx->rendez_vous_accepte_at);
        $this->assertNull($tx->cash_confirme_acheteur_at);
        $this->assertSame(0, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_accepte')->count());
    }

    public function test_reproposition_apres_refus_efface_le_refus_puis_acceptation_possible(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $date = now()->addDays(2)->seconds(0);
        $payload = [
            'point_rendez_vous' => 'Devant la pharmacie de Yopougon',
            'rendez_vous_at' => $date->toIso8601String(),
        ];

        $this->withGatewayIdentity(self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();
        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/refuser'), ['motif' => 'Trop loin pour moi.'])
            ->assertOk();
        $this->assertNotNull($tx->refresh()->rendez_vous_refuse_at);

        // Reproposition identique (même lieu, même date) : vraie transition,
        // le refus est effacé et le vendeur est renotifié (référence distincte).
        $this->withGatewayIdentity(self::ACHETEUR)
            ->postJson($this->url($tx, 'rendez-vous'), $payload)
            ->assertOk()
            ->assertJsonPath('data.rendez_vous_refuse_at', null)
            ->assertJsonPath('data.rendez_vous_refus_motif', null);

        $tx->refresh();
        $this->assertNull($tx->rendez_vous_refuse_at);
        $this->assertNull($tx->rendez_vous_refus_motif);

        $proposes = array_values(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_proposed'));
        $this->assertCount(2, $proposes);
        $this->assertNotSame($proposes[0]['payload']['reference'], $proposes[1]['payload']['reference']);
        $this->assertSame($proposes[0]['payload']['reference'].':2', $proposes[1]['payload']['reference']);
        $this->assertSame(2, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_fixe')->count());

        // Le nouveau rendez-vous peut être accepté normalement.
        $this->withGatewayIdentity(self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->assertNotNull($tx->refresh()->rendez_vous_accepte_at);
    }

    public function test_motif_refus_plus_de_500_caracteres_refuse_422(): void
    {
        $tx = $this->rendezVousPropose($this->transactionCash());

        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/refuser'), ['motif' => str_repeat('a', 501)])
            ->assertStatus(422);

        $this->assertNull($tx->refresh()->rendez_vous_refuse_at);
    }

    public function test_motif_vide_ou_espaces_persiste_null(): void
    {
        $this->profils();
        $tx = $this->rendezVousPropose($this->transactionCash());

        $this->withGatewayIdentity(self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/refuser'), ['motif' => '   '])
            ->assertOk()
            ->assertJsonPath('data.rendez_vous_refus_motif', null);

        $tx->refresh();
        $this->assertNotNull($tx->rendez_vous_refuse_at);
        $this->assertNull($tx->rendez_vous_refus_motif);

        // Ni motif dans l'e-mail, ni motif dans l'événement publié.
        $this->assertCount(1, $this->brevo->emails);
        $this->assertStringNotContainsString('Motif', $this->brevo->emails[0]['html']);
        $refuses = array_values(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.cash_rendezvous_refused'));
        $this->assertCount(1, $refuses);
        $this->assertNull($refuses[0]['payload']['motif']);
    }
}
