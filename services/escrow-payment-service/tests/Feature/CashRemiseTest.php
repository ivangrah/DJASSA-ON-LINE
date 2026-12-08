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

    private function url(Transaction $tx, string $action): string
    {
        return '/api/v1/escrow/transactions/'.$tx->id.'/'.$action;
    }

    public function test_checkout_cash_main_propre_sans_livreur(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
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
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat', 'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'cod', 'livreur_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'mode_paiement_invalide');
        $this->assertSame(0, Transaction::count());

        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat', 'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'cod', 'livraison_fcfa' => 2000, 'mode_remise' => 'main_propre',
            ])
            ->assertStatus(422);
        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_livraison_sans_livreur_reste_refusee(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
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
        $this->withHeader('X-User-Id', self::ACHETEUR)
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

        $this->withHeader('X-User-Id', self::ACHETEUR)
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

        $this->withHeader('X-User-Id', self::ACHETEUR)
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

        $this->withHeader('X-User-Id', self::ACHETEUR)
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

        $this->withHeader('X-User-Id', self::TIERS)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertStatus(403);
        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertStatus(403);
        $this->assertNull($tx->refresh()->point_rendez_vous);
    }

    public function test_vendeur_accepte_le_rendez_vous(): void
    {
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()]);

        // L'acheteur ne peut pas accepter son propre rendez-vous.
        $this->withHeader('X-User-Id', self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertStatus(403);

        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->assertNotNull($tx->refresh()->rendez_vous_accepte_at);

        // Rejeu idempotent : même horodatage, pas de second audit.
        $accepte = $tx->refresh()->rendez_vous_accepte_at;
        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->assertSame($accepte->toIso8601String(), $tx->refresh()->rendez_vous_accepte_at->toIso8601String());
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_accepte')->count());
    }

    public function test_acceptation_sans_rendez_vous_refusee(): void
    {
        $tx = $this->transactionCash();

        $this->withHeader('X-User-Id', self::VENDEUR)
            ->postJson($this->url($tx, 'rendez-vous/accepter'))
            ->assertStatus(409);
    }

    public function test_confirmation_avant_acceptation_refusee(): void
    {
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()]);

        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertStatus(409);

        $this->assertNull($tx->refresh()->cash_confirme_acheteur_at);
    }

    public function test_confirmation_d_un_tiers_refusee(): void
    {
        $tx = $this->rendezVousAccepte($this->transactionCash());

        $this->withHeader('X-User-Id', self::TIERS)
            ->postJson($this->url($tx, 'cash/confirmer'))
            ->assertStatus(403);
    }

    public function test_une_confirmation_etat_intermediaire_puis_les_deux_termine(): void
    {
        $tx = $this->rendezVousAccepte($this->transactionCash());

        // Une seule confirmation : état intermédiaire, rien de final.
        $this->withHeader('X-User-Id', self::ACHETEUR)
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
        $this->withHeader('X-User-Id', self::VENDEUR)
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
        $this->withHeader('X-User-Id', self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $tx->refresh();
        $acheteur = $tx->cash_confirme_acheteur_at->toIso8601String();
        $audits = DB::table('escrow_audit_logs')->count();
        $appelsArticle = count(array_filter($this->internal->calls, fn (array $c) => $c[0] === 'setArticleStatut'));

        $this->withHeader('X-User-Id', self::ACHETEUR)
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

        $this->withHeader('X-User-Id', self::ACHETEUR)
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

        $this->withHeader('X-User-Id', self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();
        $this->withHeader('X-User-Id', self::ACHETEUR)->postJson($this->url($tx, 'rendez-vous'), $payload)->assertOk();

        $this->assertCount(1, $this->brevo->emails);
        $this->assertSame(1, DB::table('escrow_audit_logs')->where('action', 'cash.rendez_vous_fixe')->count());
    }

    public function test_acceptation_notifie_l_acheteur_une_seule_fois(): void
    {
        $this->profils();
        $tx = $this->transactionCash();
        $tx->update(['point_rendez_vous' => 'Devant le marché', 'rendez_vous_at' => now()->addDay()]);

        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();
        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'rendez-vous/accepter'))->assertOk();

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
        $this->withHeader('X-User-Id', self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $this->assertCount(0, $this->brevo->emails);

        // Seconde confirmation : clôture, malgré l'échec d'envoi.
        $this->withHeader('X-User-Id', self::VENDEUR)->postJson($this->url($tx, 'cash/confirmer'))
            ->assertOk()->assertJsonPath('termine', true);

        $this->assertSame(Transaction::ESCROW_CASH_COMPLETED, $tx->refresh()->escrow_status);
        $this->assertCount(2, $this->brevo->emails);
        $destinataires = array_column($this->brevo->emails, 'to');
        sort($destinataires);
        $this->assertSame(['acheteur@example.ci', 'vendeur@example.ci'], $destinataires);
        $this->assertStringContainsString('terminée', mb_strtolower($this->brevo->emails[0]['sujet']));

        // Rejeu : ni nouvel e-mail ni nouvel effet.
        $this->withHeader('X-User-Id', self::ACHETEUR)->postJson($this->url($tx, 'cash/confirmer'))->assertOk();
        $this->assertCount(2, $this->brevo->emails);
    }
}
