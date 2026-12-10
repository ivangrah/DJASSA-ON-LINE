<?php

namespace Tests\Feature;

use App\Services\GeniusPayService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lot 6 : consultation d'une opération par référence.
 * Aucune URL n'est inventée : sans gabarit configuré, aucune requête n'est émise.
 */
class GeniusPayConsultationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.geniuspay.api_key', 'clef-de-test');
        config()->set('services.geniuspay.api_secret', 'secret-de-test');
        config()->set('services.geniuspay.base_url', 'https://api.geniuspay.test/v1');

        Http::preventStrayRequests();
    }

    public function test_sans_chemin_configure_aucune_requete_nest_emise(): void
    {
        // Bankai Tour 2 §3 : paiement/remboursement ont des défauts doc ;
        // seul un gabarit explicitement vidé reproduit le cas non configuré.
        config()->set('services.geniuspay.consultation.paiement', '');
        Http::fake();

        $resultat = app(GeniusPayService::class)->consulterOperation('paiement', 'GP-1');

        $this->assertSame('indisponible', $resultat['statut']);
        $this->assertStringContainsString('non configuré', (string) $resultat['message']);
        Http::assertNothingSent();
    }

    public function test_mode_mock_ne_consulte_jamais_le_distant(): void
    {
        config()->set('services.geniuspay.api_key', null);
        config()->set('services.geniuspay.consultation.paiement', '/payments/{reference}');
        Http::fake();

        $resultat = app(GeniusPayService::class)->consulterOperation('paiement', 'GP-1');

        $this->assertSame('indisponible', $resultat['statut']);
        Http::assertNothingSent();
    }

    public function test_reponse_nominale_normalisee_et_montant_converti(): void
    {
        config()->set('services.geniuspay.consultation.paiement', '/payments/{reference}');
        // Réponse doc legacy : data{amount XOF entier, status completed, reference MTX-…}.
        Http::fake(['*/payments/GP-1' => Http::response(['success' => true, 'data' => ['status' => 'completed', 'amount' => 20000, 'reference' => 'MTX-GP1']])]);

        $resultat = app(GeniusPayService::class)->consulterOperation('paiement', 'GP-1');

        $this->assertSame('retenu', $resultat['statut']);
        $this->assertSame('completed', $resultat['statut_distant']);
        $this->assertSame(20000.0, $resultat['montant']); // XOF tel quel, plus de /100
        $this->assertSame('MTX-GP1', $resultat['reference']);

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.geniuspay.test/v1/payments/GP-1'
            && $request->hasHeader('X-API-Key', 'clef-de-test')
            && $request->hasHeader('X-API-Secret', 'secret-de-test'));
    }

    public function test_remboursement_relecture_amount_refunded_prioritaire(): void
    {
        // §3 : remboursement = relecture du paiement d'origine (MTX), statut
        // refunded → reussi, montant = amount_refunded s'il est présent.
        config()->set('services.geniuspay.consultation.remboursement', '/payments/{reference}');
        Http::fake(['*/payments/MTX-ORIGINE' => Http::response(['success' => true, 'data' => [
            'reference' => 'MTX-ORIGINE', 'status' => 'refunded', 'amount' => 20000, 'amount_refunded' => 15000,
        ]])]);

        $resultat = app(GeniusPayService::class)->consulterOperation('remboursement', 'MTX-ORIGINE');

        $this->assertSame('reussi', $resultat['statut']);
        $this->assertSame('refunded', $resultat['statut_distant']);
        $this->assertSame(15000.0, $resultat['montant']);
    }

    public function test_reference_encodee_dans_lurl(): void
    {
        config()->set('services.geniuspay.consultation.paiement', '/payments/{reference}');
        Http::fake(['*' => Http::response(['status' => 'pending'])]);

        app(GeniusPayService::class)->consulterOperation('paiement', 'GP 1');

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/payments/GP%201'));
    }

    public function test_404_est_introuvable(): void
    {
        config()->set('services.geniuspay.consultation.remboursement', '/refunds/{reference}');
        Http::fake(['*/refunds/GP-R' => Http::response(['message' => 'Not found'], 404)]);

        $resultat = app(GeniusPayService::class)->consulterOperation('remboursement', 'GP-R');

        $this->assertSame('introuvable', $resultat['statut']);
    }

    public function test_erreur_serveur_est_indisponible(): void
    {
        config()->set('services.geniuspay.consultation.reversement', '/payouts/{reference}');
        Http::fake(['*/payouts/GP-P' => Http::response(['message' => 'boom'], 500)]);

        $resultat = app(GeniusPayService::class)->consulterOperation('reversement', 'GP-P');

        $this->assertSame('indisponible', $resultat['statut']);
        $this->assertStringContainsString('500', (string) $resultat['message']);
    }

    public function test_statuts_dun_mouvement_normalises(): void
    {
        config()->set('services.geniuspay.consultation.remboursement', '/refunds/{reference}');

        $distants = ['GP-OK' => 'succeeded', 'GP-ATTENTE' => 'pending', 'GP-KO' => 'failed', 'GP-ETRANGE' => 'weird', 'GP-DOC-REFUNDED' => 'refunded', 'GP-DOC-COMPLETED' => 'completed'];
        Http::fake(function (HttpRequest $request) use ($distants) {
            $chemin = (string) parse_url($request->url(), PHP_URL_PATH);
            $reference = substr($chemin, strrpos($chemin, '/') + 1);

            return Http::response(['status' => $distants[$reference] ?? '']);
        });

        foreach (['GP-OK' => 'reussi', 'GP-ATTENTE' => 'en_attente', 'GP-KO' => 'echoue', 'GP-ETRANGE' => 'inconnu', 'GP-DOC-REFUNDED' => 'reussi', 'GP-DOC-COMPLETED' => 'reussi'] as $reference => $attendu) {
            $this->assertSame(
                $attendu,
                app(GeniusPayService::class)->consulterOperation('remboursement', $reference)['statut'],
                'Statut distant mal normalisé pour '.$reference.'.'
            );
        }
    }
}
