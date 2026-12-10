<?php

namespace Tests\Feature;

use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lot 5 : fiabilité des webhooks GeniusPay.
 *
 * - remboursement confirmé (`payment.refunded`) ;
 * - reversement Mobile Money (`payout.completed` / `payout.failed`) ;
 * - idempotence par identifiant d'événement ;
 * - événements dans le désordre : jamais de retour en arrière ;
 * - anti-rejeu par horodatage ;
 * - numéro Mobile Money ivoirien validé à l'entrée.
 */
class WebhookFiabiliteTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.geniuspay.webhook_secret' => self::SECRET,
            'services.geniuspay.webhook_tolerance_seconds' => 300,
            'services.security.pin_pepper' => 'pepper-de-test-pour-les-tests-0123456789',
        ]);
    }

    // ---------------------------------------------------------------------
    // payment.refunded
    // ---------------------------------------------------------------------

    public function test_payment_refunded_confirme_le_remboursement_inconnu(): void
    {
        $tx = $this->transaction();
        $remboursement = $this->remboursement($tx, [
            'statut' => Remboursement::STATUT_INCONNU,
            'montant' => 5000,
        ]);

        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'evt-refund-1',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-1',
            'amount' => 500000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('remboursement', Remboursement::STATUT_REUSSI);

        $remboursement->refresh();
        $this->assertSame(Remboursement::STATUT_REUSSI, $remboursement->statut);
        $this->assertSame('GP-RF-1', $remboursement->geniuspay_refund_ref);

        // Le montant entre une seule fois dans l'invariant du séquestre.
        $tx->refresh();
        $this->assertSame('5000.00', $tx->rembourse);
        $this->assertSame(Transaction::REMBOURSEMENT_PARTIEL, $tx->statut_remboursement);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status);
    }

    public function test_payment_refunded_total_solde_le_sequestre(): void
    {
        $tx = $this->transaction();
        $remboursement = $this->remboursement($tx, [
            'statut' => Remboursement::STATUT_DEMANDE,
            'montant' => 20000,
        ]);

        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'evt-refund-total',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-TOTAL',
            'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk();

        $remboursement->refresh();
        $tx->refresh();
        $this->assertSame(Remboursement::STATUT_REUSSI, $remboursement->statut);
        $this->assertSame(Transaction::ESCROW_REFUNDED, $tx->escrow_status);
        $this->assertSame(Transaction::REMBOURSEMENT_TOTAL, $tx->statut_remboursement);
        $this->assertSame('20000.00', $tx->rembourse);
        $this->assertNotNull($tx->refunded_at);
    }

    public function test_payment_refunded_deja_reussi_n_est_jamais_recompte(): void
    {
        $tx = $this->transaction(['rembourse' => 5000, 'statut_remboursement' => Transaction::REMBOURSEMENT_PARTIEL]);
        $remboursement = $this->remboursement($tx, [
            'statut' => Remboursement::STATUT_REUSSI,
            'montant' => 5000,
            'geniuspay_refund_ref' => null,
        ]);

        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'evt-refund-rejoue',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-2',
            'amount' => 500000, 'currency' => 'XOF',
        ])->assertOk();

        $tx->refresh();
        $remboursement->refresh();
        $this->assertSame('5000.00', $tx->rembourse); // jamais 10 000
        $this->assertSame('GP-RF-2', $remboursement->geniuspay_refund_ref);
    }

    public function test_payment_refunded_sur_un_remboursement_echoue_est_ignore(): void
    {
        $tx = $this->transaction();
        $remboursement = $this->remboursement($tx, [
            'statut' => Remboursement::STATUT_ECHOUE,
            'montant' => 5000,
        ]);

        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'evt-refund-echoue',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-3',
            'amount' => 500000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('ignored', true);

        $remboursement->refresh();
        $this->assertSame(Remboursement::STATUT_ECHOUE, $remboursement->statut);
        $this->assertSame('0.00', $tx->fresh()->rembourse);
    }

    // ---------------------------------------------------------------------
    // payout.completed / payout.failed
    // ---------------------------------------------------------------------

    public function test_payout_completed_met_a_jour_le_reversement_et_rejoue_sans_effet(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);
        $reversement = $this->reversement($tx, ['statut' => Reversement::STATUT_INCONNU]);

        $payload = [
            'event' => 'payout.completed', 'event_id' => 'evt-payout-1',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id,
            'payout_reference' => 'GP-PO-1', 'amount' => 2000000, 'currency' => 'XOF',
        ];

        $this->callWebhook($payload)->assertOk()->assertJsonPath('statut', Reversement::STATUT_REUSSI);

        $reversement->refresh();
        $this->assertSame(Reversement::STATUT_REUSSI, $reversement->statut);
        $this->assertSame('GP-PO-1', $reversement->payout_ref);

        // Même event_id rejoué : aucun second traitement.
        $this->callWebhook($payload)->assertOk()->assertJsonPath('idempotent', true);
        $this->assertSame(1, WebhookLog::count());
        $this->assertSame(1, Reversement::count());
    }

    public function test_payout_failed_marque_echoue_sans_toucher_la_transaction(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);
        $reversement = $this->reversement($tx, ['statut' => Reversement::STATUT_INCONNU]);

        $this->callWebhook([
            'event' => 'payout.failed', 'event_id' => 'evt-payout-ko',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id,
            'message' => 'Compte bénéficiaire invalide', 'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('statut', Reversement::STATUT_ECHOUE);

        $reversement->refresh();
        $this->assertSame(Reversement::STATUT_ECHOUE, $reversement->statut);
        $this->assertStringContainsString('invalide', (string) $reversement->message);
        $this->assertSame(Transaction::ESCROW_RELEASED, $tx->fresh()->escrow_status);

        // Un échec n'est jamais requalifié en succès par un événement tardif.
        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'evt-payout-tardif',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id, 'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('ignored', true);

        $this->assertSame(Reversement::STATUT_ECHOUE, $reversement->fresh()->statut);
    }

    public function test_payout_failed_apres_un_succes_est_ignore(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);
        $reversement = $this->reversement($tx, [
            'statut' => Reversement::STATUT_REUSSI,
            'payout_ref' => 'GP-PO-OK',
        ]);

        $this->callWebhook([
            'event' => 'payout.failed', 'event_id' => 'evt-payout-contradictoire',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id, 'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('ignored', true);

        $this->assertSame(Reversement::STATUT_REUSSI, $reversement->fresh()->statut);
    }

    // ---------------------------------------------------------------------
    // Événements dans le désordre
    // ---------------------------------------------------------------------

    public function test_payment_failed_apres_completed_ne_repasse_jamais_en_arriere(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'held_at' => now()]);

        $this->callWebhook([
            'event' => 'payment.failed', 'event_id' => 'evt-failed-tardif',
            'reference' => $tx->geniuspay_ref,
        ])->assertOk();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    public function test_payment_completed_apres_failed_est_ignore(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_FAILED]);

        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'evt-completed-tardif',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('ignored', true);

        $this->assertSame(Transaction::ESCROW_FAILED, $tx->fresh()->escrow_status);
        $this->assertNull($tx->fresh()->pin_hash);
    }

    // ---------------------------------------------------------------------
    // Anti-rejeu : horodatage
    // ---------------------------------------------------------------------

    public function test_timestamp_trop_ancien_est_rejete_mais_reste_retro_compatible(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED]);

        // En-tête X-Webhook-Timestamp trop ancien, signé avec ce timestamp :
        // la signature est valide mais la tolérance anti-rejeu rejette (401).
        $bodyVieux = json_encode([
            'event' => 'payment.completed', 'event_id' => 'evt-ts-vieux',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400, 'currency' => 'XOF',
        ]);
        $tsVieux = (string) (time() - 3600);
        $this->call('POST', '/api/v1/escrow/webhooks/geniuspay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $tsVieux.'.'.$bodyVieux, self::SECRET),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $tsVieux,
        ], $bodyVieux)->assertStatus(401);

        $this->assertSame(0, WebhookLog::count());
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);

        // Sans en-tête d'horodatage, signature corps seul historique : accepté
        // uniquement en mode mock (environnement de test, clé API absente).
        $bodySansTs = json_encode([
            'event' => 'payment.completed', 'event_id' => 'evt-sans-ts',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400, 'currency' => 'XOF',
        ]);
        $this->call('POST', '/api/v1/escrow/webhooks/geniuspay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $bodySansTs, self::SECRET),
        ], $bodySansTs)->assertOk();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);

        // Horodatage récent (helper doc) : accepté.
        $tx2 = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED]);
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'evt-ts-frais',
            'reference' => $tx2->geniuspay_ref, 'amount' => 2030400, 'currency' => 'XOF',
        ])->assertOk();

        $this->assertSame(Transaction::ESCROW_HELD, $tx2->fresh()->escrow_status);
    }

    // ---------------------------------------------------------------------
    // Numéro Mobile Money
    // ---------------------------------------------------------------------

    public function test_numero_mobile_money_invalide_refuse_a_la_creation_du_payout(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);

        $this->withGatewayIdentity((string) Str::uuid(), 'admin')->withHeaders(['Idempotency-Key' => 'payout-num-ko'])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/payout', [
            'beneficiaires' => [['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '12345']],
        ])->assertStatus(422)->assertJsonValidationErrors('beneficiaires.0.numero');

        $this->assertSame(0, Reversement::count());
    }

    public function test_numero_mobile_money_ivoirien_accepte(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);

        // Mode MOCK : le reversement est simulé, aucun appel réseau.
        $this->withGatewayIdentity((string) Str::uuid(), 'admin')->withHeaders(['Idempotency-Key' => 'payout-num-ok'])->postJson('/api/v1/escrow/admin/transactions/'.$tx->id.'/payout', [
            'beneficiaires' => [['role' => 'vendeur', 'operateur' => 'wave', 'numero' => '+225 07 00 00 00 00']],
        ])->assertOk();

        $this->assertSame(1, Reversement::count());
    }

    public function test_webhook_payout_avec_numero_invalide_est_refuse(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);
        $reversement = $this->reversement($tx, ['statut' => Reversement::STATUT_INCONNU]);

        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'evt-num-ko',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id,
            'recipient' => ['phone' => '12345'],
        ])->assertStatus(422);

        $this->assertSame(Reversement::STATUT_INCONNU, $reversement->fresh()->statut);
    }

    public function test_webhook_payout_avec_numero_masque_n_est_pas_rejete(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);
        $reversement = $this->reversement($tx, ['statut' => Reversement::STATUT_INCONNU]);

        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'evt-num-masque',
            'reference' => 'DJASSA-PAYOUT-VENDEUR-'.$tx->id,
            'recipient' => ['phone' => '****0405'], 'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk();

        $this->assertSame(Reversement::STATUT_REUSSI, $reversement->fresh()->statut);
    }

    // ---------------------------------------------------------------------
    // Montant de payment.completed
    // ---------------------------------------------------------------------

    public function test_montant_incoherent_n_est_jamais_marque_held(): void
    {
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_INITIATED,
            'montant' => 20000,
            'montant_total' => 20304,
        ]);

        // 20 000 FCFA annoncés au lieu de 20 304 : refusé, aucun statut changé.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'evt-montant-ko',
            'reference' => $tx->geniuspay_ref, 'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('motif', 'montant_incoherent');

        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);

        // 20 304 FCFA = 2 030 400 centimes : accepté.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'evt-montant-ok',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400, 'currency' => 'XOF',
        ])->assertOk();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function callWebhook(array $payload): TestResponse
    {
        $body = json_encode($payload);
        $horodatage = (string) time();
        $signature = hash_hmac('sha256', $horodatage.'.'.$body, self::SECRET);

        return $this->call('POST', '/api/v1/escrow/webhooks/geniuspay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $signature, 'HTTP_X_WEBHOOK_TIMESTAMP' => $horodatage], $body);
    }

    private function transaction(array $overrides = []): Transaction
    {
        $tx = Transaction::create($overrides + [
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'article_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'prix_produit' => 20000,
            'montant' => 20000,
            'frais_escrow' => 304,
            'montant_total' => 20304,
            'commission' => 0,
            'part_vendeur' => 20000,
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_HELD,
            'geniuspay_ref' => 'DJASSA-ACHAT-'.Str::uuid(),
        ]);

        // Wallet déjà crédité à la libération : le payout en est un retrait.
        $this->internal->definirSolde($tx->vendeur_id, (float) $tx->part_vendeur);

        return $tx;
    }

    private function remboursement(Transaction $tx, array $overrides = []): Remboursement
    {
        return Remboursement::create($overrides + [
            'transaction_id' => $tx->id,
            'montant' => 5000,
            'source' => Remboursement::SOURCE_SEQUESTRE,
            'statut' => Remboursement::STATUT_INCONNU,
            'idempotency_key' => 'refund-'.Str::uuid(),
        ]);
    }

    private function reversement(Transaction $tx, array $overrides = []): Reversement
    {
        return Reversement::create($overrides + [
            'transaction_id' => $tx->id,
            'beneficiaire_id' => $tx->vendeur_id,
            'role_beneficiaire' => Reversement::ROLE_VENDEUR,
            'montant' => 20000,
            'operateur' => 'wave',
            'destination' => '****0405',
            'statut' => Reversement::STATUT_INCONNU,
            'idempotency_key' => 'payout-'.Str::uuid(),
        ]);
    }
}
