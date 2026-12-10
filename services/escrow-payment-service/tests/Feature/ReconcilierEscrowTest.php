<?php

namespace Tests\Feature;

use App\Models\Reconciliation;
use App\Models\Remboursement;
use App\Models\Reversement;
use App\Models\Transaction;
use App\Services\BrevoNotificationService;
use App\Services\GeniusPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeBrevoNotificationService;
use Tests\Support\FakeGeniusPayService;
use Tests\TestCase;

/**
 * Lot 6 : commande escrow:reconcilier.
 * Lecture seule par défaut, corrections limitées aux cas sûrs, idempotence et
 * absence de correction sur les divergences où l'argent a bougé.
 */
class ReconcilierEscrowTest extends TestCase
{
    use RefreshDatabase;

    private FakeGeniusPayService $geniusPay;

    private FakeBrevoNotificationService $brevo;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', 'pepper-de-test-pour-les-tests-0123456789');
        $this->geniusPay = new FakeGeniusPayService();
        $this->brevo = new FakeBrevoNotificationService();
        $this->app->instance(GeniusPayService::class, $this->geniusPay);
        $this->app->instance(BrevoNotificationService::class, $this->brevo);
    }

    public function test_rapport_classe_concordant_en_attente_et_non_verifiable(): void
    {
        $concordant = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => 'GP-C']);
        $attente = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED, 'geniuspay_ref' => 'GP-A']);
        $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => null]);

        $this->geniusPay->reponses['paiement|GP-C'] = $this->distant('retenu', 'held');
        $this->geniusPay->reponses['paiement|GP-A'] = $this->distant('en_attente', 'pending');

        $this->artisan('escrow:reconcilier')->assertSuccessful();

        $this->assertSame(1, Reconciliation::where('classification', 'concordant')->count());
        $this->assertSame(1, Reconciliation::where('classification', 'en_attente')->count());
        $this->assertSame(1, Reconciliation::where('classification', 'non_verifiable')->count());
        $this->assertSame(3, Reconciliation::count());
        $this->assertSame(Transaction::ESCROW_HELD, $concordant->fresh()->escrow_status);
        $this->assertSame(Transaction::ESCROW_INITIATED, $attente->fresh()->escrow_status);
    }

    public function test_dry_run_signale_une_divergence_sans_rien_modifier(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED, 'geniuspay_ref' => 'GP-MANQUE']);
        $this->geniusPay->reponses['paiement|GP-MANQUE'] = $this->distant('retenu', 'held');

        $this->artisan('escrow:reconcilier')->assertSuccessful();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->escrow_status);
        $this->assertNull($tx->pin_hash);

        $ligne = Reconciliation::where('entite_id', $tx->id)->firstOrFail();
        $this->assertSame('divergent', $ligne->classification);
        $this->assertSame('marquer_held', $ligne->action);
        $this->assertSame('avertissement', $ligne->gravite);
        $this->assertSame('dry_run', $ligne->mode);
        $this->assertFalse($ligne->appliquee);
        $this->assertSame(0, $this->brevo->pinEmails);
    }

    public function test_correction_marque_held_quand_geniuspay_confirme(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED, 'geniuspay_ref' => 'GP-HELD']);
        $this->geniusPay->reponses['paiement|GP-HELD'] = $this->distant('retenu', 'held');

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $tx->refresh();
        $this->assertSame(Transaction::ESCROW_HELD, $tx->escrow_status);
        $this->assertNotNull($tx->held_at);
        $this->assertNotNull($tx->pin_hash);
        $this->assertSame(1, $this->brevo->pinEmails);
        $this->assertContains('escrow.held', array_column($this->events->events, 'event'));

        $ligne = Reconciliation::where('entite_id', $tx->id)->firstOrFail();
        $this->assertSame('correction', $ligne->mode);
        $this->assertTrue($ligne->appliquee);
    }

    public function test_correction_marque_echec_quand_geniuspay_refuse(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED, 'geniuspay_ref' => 'GP-KO']);
        $this->geniusPay->reponses['paiement|GP-KO'] = $this->distant('echoue', 'failed');

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_FAILED, $tx->fresh()->escrow_status);
        $this->assertSame(0, $this->brevo->pinEmails);
        $this->assertContains('payment.failed', array_column($this->events->events, 'event'));
    }

    public function test_divergence_critique_nest_jamais_corrigee(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => 'GP-LIBERE']);
        $this->geniusPay->reponses['paiement|GP-LIBERE'] = $this->distant('libere', 'released');

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);

        $ligne = Reconciliation::where('entite_id', $tx->id)->firstOrFail();
        $this->assertSame('divergent', $ligne->classification);
        $this->assertSame('critique', $ligne->gravite);
        $this->assertSame('verification_manuelle', $ligne->action);
        $this->assertFalse($ligne->appliquee);
    }

    public function test_montant_distant_incoherent_est_critique_et_non_corrige(): void
    {
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_INITIATED,
            'geniuspay_ref' => 'GP-MONTANT',
            'montant_total' => 20000,
        ]);
        $this->geniusPay->reponses['paiement|GP-MONTANT'] = array_merge(
            $this->distant('retenu', 'held'),
            ['montant' => 15000.0]
        );

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);
        $this->assertSame(0, $this->brevo->pinEmails);

        $ligne = Reconciliation::where('entite_id', $tx->id)->firstOrFail();
        $this->assertSame('divergent', $ligne->classification);
        $this->assertSame('critique', $ligne->gravite);
        $this->assertSame('verification_manuelle', $ligne->action);
        $this->assertFalse($ligne->appliquee);
    }

    public function test_remboursement_au_montant_incoherent_nest_pas_confirme(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => 'GP-TX-R4']);
        $remboursement = $this->remboursement($tx, [
            'statut' => Remboursement::STATUT_INCONNU,
            'geniuspay_refund_ref' => 'GP-R-MONTANT',
        ]);
        // Bankai §3 : la consultation remboursement relit le paiement d'origine (MTX).
        $this->geniusPay->reponses['remboursement|GP-TX-R4'] = array_merge(
            $this->distant('reussi', 'succeeded'),
            ['montant' => 4000.0]
        );

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Remboursement::STATUT_INCONNU, $remboursement->fresh()->statut);
        $this->assertSame('0.00', $tx->fresh()->rembourse);
        $this->assertSame('critique', Reconciliation::where('entite_id', $remboursement->id)->firstOrFail()->gravite);
    }

    public function test_correction_est_idempotente(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_INITIATED, 'geniuspay_ref' => 'GP-IDEM']);
        $this->geniusPay->reponses['paiement|GP-IDEM'] = $this->distant('retenu', 'held');

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();
        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
        $this->assertSame(1, $this->brevo->pinEmails);
        $this->assertSame(1, count(array_filter($this->events->events, fn (array $e) => $e['event'] === 'escrow.held')));
        $this->assertSame(1, Reconciliation::where('entite_id', $tx->id)->where('classification', 'concordant')->count());
    }

    public function test_remboursement_inconnu_confirme_par_reconciliation(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => 'GP-TX-R']);
        $remboursement = $this->remboursement($tx, [
            'statut' => Remboursement::STATUT_INCONNU,
            'geniuspay_refund_ref' => 'GP-R-OK',
        ]);
        $this->geniusPay->reponses['remboursement|GP-TX-R'] = $this->distant('reussi', 'succeeded');

        // Lecture seule : rien ne bouge.
        $this->artisan('escrow:reconcilier')->assertSuccessful();
        $this->assertSame(Remboursement::STATUT_INCONNU, $remboursement->fresh()->statut);
        $this->assertSame('0.00', $tx->fresh()->rembourse);

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Remboursement::STATUT_REUSSI, $remboursement->fresh()->statut);
        $this->assertSame('5000.00', $tx->fresh()->rembourse);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    public function test_remboursement_echoue_est_marque_sans_toucher_au_sequestre(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => 'GP-TX-R2']);
        $remboursement = $this->remboursement($tx, ['geniuspay_refund_ref' => 'GP-R-KO']);
        $this->geniusPay->reponses['remboursement|GP-TX-R2'] = $this->distant('echoue', 'failed');

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Remboursement::STATUT_ECHOUE, $remboursement->fresh()->statut);
        $this->assertSame('0.00', $tx->fresh()->rembourse);
        $this->assertSame(Transaction::ESCROW_HELD, $tx->fresh()->escrow_status);
    }

    public function test_remboursement_sans_reference_est_non_verifiable(): void
    {
        $tx = $this->transaction(['escrow_status' => Transaction::ESCROW_HELD, 'geniuspay_ref' => 'GP-TX-R3']);
        $remboursement = $this->remboursement($tx);

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Remboursement::STATUT_DEMANDE, $remboursement->fresh()->statut);
        $ligne = Reconciliation::where('entite_id', $remboursement->id)->firstOrFail();
        $this->assertSame('non_verifiable', $ligne->classification);
    }

    public function test_reversement_en_attente_est_aligne(): void
    {
        $tx = $this->transaction([
            'escrow_status' => Transaction::ESCROW_RELEASED,
            'released_at' => now(),
            'geniuspay_ref' => 'GP-TX-P',
        ]);
        $reversement = $this->reversement($tx, [
            'statut' => Reversement::STATUT_INCONNU,
            'payout_ref' => 'GP-P-OK',
        ]);
        $this->geniusPay->reponses['reversement|GP-P-OK'] = $this->distant('reussi', 'succeeded');

        $this->artisan('escrow:reconcilier', ['--corriger' => true])->assertSuccessful();

        $this->assertSame(Reversement::STATUT_REUSSI, $reversement->fresh()->statut);
    }

    /* ------------------------------------------------------------------
     |  Helpers
     * ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private function distant(string $statut, string $brut): array
    {
        return [
            'statut' => $statut,
            'statut_distant' => $brut,
            'reference' => 'REF',
            'montant' => null,
            'message' => null,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function transaction(array $overrides = []): Transaction
    {
        return Transaction::create($overrides + [
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'prix_produit' => 20000,
            'montant' => 20000,
            'frais_escrow' => 0,
            'montant_total' => 20000,
            'commission' => 0,
            'part_vendeur' => 20000,
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_HELD,
            'geniuspay_ref' => 'GP-'.Str::uuid(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function remboursement(Transaction $tx, array $overrides = []): Remboursement
    {
        return Remboursement::create($overrides + [
            'transaction_id' => $tx->id,
            'montant' => 5000,
            'source' => Remboursement::SOURCE_SEQUESTRE,
            'statut' => Remboursement::STATUT_DEMANDE,
            'idempotency_key' => 'refund-'.Str::uuid(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function reversement(Transaction $tx, array $overrides = []): Reversement
    {
        return Reversement::create($overrides + [
            'transaction_id' => $tx->id,
            'beneficiaire_id' => (string) Str::uuid(),
            'role_beneficiaire' => Reversement::ROLE_VENDEUR,
            'montant' => 1000,
            'operateur' => 'wave',
            'destination' => '****0405',
            'statut' => Reversement::STATUT_DEMANDE,
            'idempotency_key' => 'payout-'.Str::uuid(),
        ]);
    }
}
