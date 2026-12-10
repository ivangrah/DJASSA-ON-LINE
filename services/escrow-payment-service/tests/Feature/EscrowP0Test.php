<?php

namespace Tests\Feature;

use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use App\Services\EscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Lot P0 escrow : pepper fail-closed au mint, journalisation PIN,
 * contrôle montant/devise sur tous les webhooks, refund hors tx longue.
 */
class EscrowP0Test extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';
    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789'; // >= 32 car.

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.security.pin_pepper' => self::PEPPER,
            'services.geniuspay.webhook_secret' => self::SECRET,
            'services.geniuspay.webhook_tolerance_seconds' => 300,
        ]);
    }

    // ---------------------------------------------------------------------
    // 1. PIN_PEPPER fail-closed au mint
    // ---------------------------------------------------------------------

    public function test_mint_sans_pepper_ou_trop_court_refuse_et_ne_cree_aucun_pin(): void
    {
        foreach (['', 'pepper-court'] as $pepperRefuse) {
            config()->set('services.security.pin_pepper', $pepperRefuse);
            $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED]);

            try {
                app(EscrowService::class)->marquerHeld($tx);
                $this->fail('Le mint sans pepper valide devait lever une exception.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('PIN_PEPPER', $e->getMessage());
            }

            $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);
            $this->assertNull($tx->fresh()->pin_hash);
        }
    }

    public function test_mint_avec_pepper_valide_cree_un_pin_verifiable(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED]);

        $pin = app(EscrowService::class)->marquerHeld($tx);

        $this->assertIsString($pin);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $pin);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
        $this->assertNotNull($tx->fresh()->pin_hash);
        $this->assertTrue(Hash::check($pin.self::PEPPER, $tx->fresh()->pin_hash));
    }

    public function test_marquer_held_recharge_l_etat_sous_verrou(): void
    {
        // Instance périmée "initiated" alors que la base est déjà "failed".
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_FAILED]);
        $perimee = $tx->fresh();
        $perimee->escrow_status = Transaction::ESCROW_INITIATED;

        try {
            app(EscrowService::class)->marquerHeld($perimee);
            $this->fail('Un état périmé ne doit pas produire de PIN.');
        } catch (RuntimeException) {
            // attendu : transition refusée sur l'état réel en base
        }

        $this->assertSame(Transaction::ESCROW_FAILED, $tx->fresh()->escrow_status);
        $this->assertNull($tx->fresh()->pin_hash);
    }

    public function test_marquer_echec_recharge_l_etat_sous_verrou(): void
    {
        // Instance périmée "initiated" alors que la base est déjà "held".
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD]);
        $perimee = $tx->fresh();
        $perimee->escrow_status = Transaction::ESCROW_INITIATED;

        app(EscrowService::class)->marquerEchec($perimee);

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    // ---------------------------------------------------------------------
    // 3. Webhooks : montant ET devise exigés partout
    // ---------------------------------------------------------------------

    public function test_webhook_paiement_montant_ou_devise_non_conformes_rejetes(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED]);

        // Devise absente.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'p0-pay-sans-devise',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400,
        ])->assertOk()->assertJsonPath('ignored', true);
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);

        // Montant absent.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'p0-pay-sans-montant',
            'reference' => $tx->geniuspay_ref, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('ignored', true);
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);

        // Montant divergent.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'p0-pay-montant-ko',
            'reference' => $tx->geniuspay_ref, 'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('motif', 'montant_incoherent');
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);
        $this->assertNull($tx->fresh()->pin_hash);

        // Devise divergente.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'p0-pay-devise-ko',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400, 'currency' => 'EUR',
        ])->assertOk()->assertJsonPath('ignored', true);
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);

        // Conforme : traitement normal.
        $this->callWebhook([
            'event' => 'payment.completed', 'event_id' => 'p0-pay-ok',
            'reference' => $tx->geniuspay_ref, 'amount' => 2030400, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('received', true);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
        $this->assertNotNull($tx->fresh()->pin_hash);
    }

    public function test_webhook_remboursement_montant_ou_devise_non_conformes_rejetes(): void
    {
        $tx = $this->transaction();
        $remboursement = Remboursement::create([
            'transaction_id' => $tx->id, 'montant' => 5000,
            'source' => Remboursement::SOURCE_SEQUESTRE,
            'statut' => Remboursement::STATUT_INCONNU,
            'idempotency_key' => 'p0-refund-webhook',
        ]);

        // Montant divergent (5 000 FCFA attendus = 500 000 centimes).
        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'p0-rf-montant-ko',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-P0',
            'amount' => 499900, 'currency' => 'XOF',
        ])->assertStatus(422);
        $this->assertSame(Remboursement::STATUT_INCONNU, $remboursement->fresh()->statut);
        $this->assertSame('0.00', $tx->fresh()->rembourse);

        // Montant absent.
        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'p0-rf-sans-montant',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-P0',
            'currency' => 'XOF',
        ])->assertStatus(422);
        $this->assertSame(Remboursement::STATUT_INCONNU, $remboursement->fresh()->statut);

        // Devise divergente.
        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'p0-rf-devise-ko',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-P0',
            'amount' => 500000, 'currency' => 'EUR',
        ])->assertStatus(422);
        $this->assertSame(Remboursement::STATUT_INCONNU, $remboursement->fresh()->statut);

        // Conforme : confirmation normale.
        $this->callWebhook([
            'event' => 'payment.refunded', 'event_id' => 'p0-rf-ok',
            'reference' => $tx->geniuspay_ref, 'refund_reference' => 'GP-RF-P0',
            'amount' => 500000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('remboursement', Remboursement::STATUT_REUSSI);
        $this->assertSame('5000.00', $tx->fresh()->rembourse);
    }

    public function test_webhook_reversement_montant_ou_devise_non_conformes_rejetes(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_RELEASED, 'released_at' => now()]);
        $reversement = Reversement::create([
            'transaction_id' => $tx->id, 'beneficiaire_id' => $tx->vendeur_id,
            'role_beneficiaire' => Reversement::ROLE_VENDEUR, 'montant' => 20000,
            'operateur' => 'wave', 'destination' => '****0405',
            'statut' => Reversement::STATUT_INCONNU,
            'idempotency_key' => 'p0-payout-webhook',
        ]);
        $reference = 'DJASSA-PAYOUT-VENDEUR-'.$tx->id;

        // Montant divergent.
        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'p0-po-montant-ko',
            'reference' => $reference, 'payout_reference' => 'GP-PO-P0',
            'amount' => 1999900, 'currency' => 'XOF',
        ])->assertStatus(422);
        $this->assertSame(Reversement::STATUT_INCONNU, $reversement->fresh()->statut);

        // Devise absente.
        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'p0-po-sans-devise',
            'reference' => $reference, 'payout_reference' => 'GP-PO-P0',
            'amount' => 2000000,
        ])->assertStatus(422);
        $this->assertSame(Reversement::STATUT_INCONNU, $reversement->fresh()->statut);

        // Conforme : transition normale.
        $this->callWebhook([
            'event' => 'payout.completed', 'event_id' => 'p0-po-ok',
            'reference' => $reference, 'payout_reference' => 'GP-PO-P0',
            'amount' => 2000000, 'currency' => 'XOF',
        ])->assertOk()->assertJsonPath('statut', Reversement::STATUT_REUSSI);
    }

    // ---------------------------------------------------------------------
    // 4. Refund : appel GeniusPay hors transaction ouverte
    // ---------------------------------------------------------------------

    public function test_refund_appel_geniuspay_hors_transaction_ouverte(): void
    {
        config()->set('services.geniuspay.api_key', 'clef-de-test');
        config()->set('services.geniuspay.api_secret', 'secret-de-test');
        Http::preventStrayRequests();

        $niveauPendantAppel = null;
        Http::fake(['*/payments/*/refund' => function (HttpRequest $request) use (&$niveauPendantAppel) {
            $niveauPendantAppel = DB::transactionLevel();

            return Http::response(['reference' => 'GP-RF-DIRECT-P0']);
        }]);

        $tx = $this->transaction();
        $niveauAvant = DB::transactionLevel();

        $resultat = app(EscrowService::class)->rembourser(
            $tx, '5000.00', 'Remboursement partiel P0', 'p0-refund-direct',
        );

        $this->assertSame($niveauAvant, $niveauPendantAppel, 'GeniusPay ne doit pas être appelé dans la transaction ouverte du refund.');
        $this->assertSame(Remboursement::STATUT_REUSSI, $resultat['statut']);
        $this->assertSame('5000.00', $tx->fresh()->rembourse);
        $this->assertSame(1, Remboursement::count());
    }

    public function test_refund_echec_externe_laisse_une_trace_coherente(): void
    {
        config()->set('services.geniuspay.api_key', 'clef-de-test');
        config()->set('services.geniuspay.api_secret', 'secret-de-test');
        Http::preventStrayRequests();
        Http::fake(['*/payments/*/refund' => Http::response(['message' => 'Panne fournisseur'], 500)]);

        $tx = $this->transaction();

        $resultat = app(EscrowService::class)->rembourser(
            $tx, '5000.00', 'Remboursement partiel P0', 'p0-refund-echec',
        );

        // Réponse incertaine (5xx) : ni succès compté, ni remboursement perdu.
        $this->assertSame(Remboursement::STATUT_INCONNU, $resultat['statut']);
        $remboursement = Remboursement::firstOrFail();
        $this->assertSame('p0-refund-echec', $remboursement->idempotency_key);
        $this->assertSame('0.00', $tx->fresh()->rembourse);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    // ---------------------------------------------------------------------
    // 2. Brevo : jamais le PIN dans les logs
    // ---------------------------------------------------------------------

    public function test_brevo_ne_journalise_jamais_le_pin(): void
    {
        config([
            'services.brevo.api_key' => '',
            'mail.default' => 'log',
        ]);

        $contexts = [];
        Log::spy();
        Log::shouldReceive('info')->with(Mockery::any(), Mockery::on(function ($context) use (&$contexts) {
            $contexts[] = $context;

            return true;
        }))->andReturnNull();
        Log::shouldIgnoreMissing();

        $acheteur = (object) ['email' => 'acheteur.p0@example.com', 'nom' => 'Acheteur P0'];
        $envoye = (new BrevoNotificationService())->pinEscrowEmail($acheteur, '7391', 20000, 'Article P0');

        $this->assertTrue($envoye);
        $this->assertNotEmpty($contexts, 'Un journal doit être émis (événement + destinataire masqué).');
        $journal = json_encode($contexts);
        $this->assertStringNotContainsString('7391', $journal);
        $this->assertStringNotContainsString('acheteur.p0@example.com', $journal);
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
        return Transaction::create($overrides + [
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
    }
}
