<?php

namespace Tests\Feature;

use App\Models\EncaissementCod;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 2 — COD direct vendeur (mode_paiement=livraison) :
 * checkout avec encaissement sibling, transitions acteur/état verrouillées,
 * expiration paresseuse, règlement wallet idempotent, créance bloquante.
 */
class CodPaiementLivraisonTest extends TestCase
{
    use RefreshDatabase;

    private const ACHETEUR = '11111111-1111-4111-8111-111111111111';
    private const VENDEUR = '22222222-2222-4222-8222-222222222222';
    private const LIVREUR = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();

        $this->internal->article['prix_actuel'] = 20000;
        $this->internal->article['utilisateur_id'] = self::VENDEUR;

        // Hermétisme : mock GeniusPay déterministe même avec les clés du conteneur.
        config([
            'services.geniuspay.api_key' => '',
            'services.geniuspay.api_secret' => '',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    private function checkoutCod(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-User-Id', self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', array_merge([
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
                'mode_paiement' => 'livraison',
                'livreur_id' => self::LIVREUR,
                'livraison_fcfa' => 2000,
            ], $extra));
    }

    /** @return array{0: Transaction, 1: EncaissementCod} */
    private function checkoutCodOk(array $extra = []): array
    {
        $response = $this->checkoutCod($extra)->assertOk();

        /** @var Transaction $tx */
        $tx = Transaction::findOrFail($response->json('transaction_id'));

        return [$tx, $tx->encaissementCod()->firstOrFail()];
    }

    private function postCod(string $txId, string $action, string $actor, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-User-Id', $actor)
            ->postJson("/api/v1/escrow/transactions/{$txId}/cod/{$action}", $body);
    }

    private function presenter(string $txId, string $actor = self::LIVREUR): \Illuminate\Testing\TestResponse
    {
        return $this->postCod($txId, 'presenter', $actor);
    }

    private function confirmerReception(string $txId, string $actor = self::ACHETEUR, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->postCod($txId, 'confirmer-reception', $actor, array_merge([
            'reference_mobile_money' => 'REFMM123456',
            'operateur' => 'wave',
        ], $body));
    }

    private function confirmerPaiement(string $txId, string $actor = self::VENDEUR, mixed $montant = 22000): \Illuminate\Testing\TestResponse
    {
        return $this->postCod($txId, 'confirmer-paiement', $actor, ['montant_recue' => $montant]);
    }

    public function test_checkout_cod_cree_transaction_initiated_et_encaissement_assignee_snapshot(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();

        $this->assertSame('livraison', $tx->mode_paiement);
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->escrow_status);
        $this->assertSame(self::LIVREUR, $tx->livreur_id);
        // montant_attendu = prix (20000) + part livraison acheteur (2000), snapshot serveur.
        $this->assertSame('22000.00', $enc->montant_attendu);
        $this->assertSame('0.00', $enc->commission_due); // vendeur particulier
        $this->assertSame('2000.00', $enc->part_livreur_due); // règle actuelle : La + Lv (Lv=0)
        $this->assertSame('assignee', $enc->statut);
        $this->assertSame('direct_vendeur', $enc->mode_encaissement);
        $this->assertMatchesRegularExpression('/^DJASSA-COD-[A-Za-z0-9-]+$/', $enc->reference_presentee);
        $this->assertSame($tx->id, $enc->transaction_id);
    }

    public function test_checkout_cod_vendeur_pro_snapshot_commission(): void
    {
        $this->internal->article['boutique_id'] = (string) Str::uuid();

        [$tx, $enc] = $this->checkoutCodOk();

        // Commission existante : 5 % de 20000 = 1000 (minimum 100 respecté).
        $this->assertSame('1000.00', $enc->commission_due);
        $this->assertSame('2000.00', $enc->part_livreur_due);
        $this->assertSame('22000.00', $enc->montant_attendu);
        $this->assertSame('19000.00', $tx->part_vendeur);
    }

    public function test_checkout_cod_sans_livreur_refuse_en_422(): void
    {
        $this->checkoutCod(['livreur_id' => null])->assertStatus(422);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, EncaissementCod::count());
    }

    public function test_checkout_cod_type_troc_mixte_refuse_en_422(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'troc_mixte',
                'offre_troc_id' => (string) Str::uuid(),
                'mode_paiement' => 'livraison',
                'livreur_id' => self::LIVREUR,
            ])
            ->assertStatus(422);

        $this->assertSame(0, Transaction::count());
    }

    public function test_parcours_cod_complet_avec_reglement_wallet(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();

        $this->presenter($tx->id)->assertOk()->assertJsonPath('data.statut', 'presentee');
        $enc->refresh();
        $this->assertSame(1, $enc->tentatives_presentations);
        $this->assertNotNull($enc->presentee_expire_at);
        $minutes = (int) now()->diffInMinutes($enc->presentee_expire_at);
        $this->assertGreaterThanOrEqual(1430, $minutes);
        $this->assertLessThanOrEqual(1450, $minutes);

        $this->confirmerReception($tx->id)->assertOk()->assertJsonPath('data.statut', 'confirmee_acheteur');
        $enc->refresh();
        $this->assertSame('REFMM123456', $enc->reference_mobile_money);
        $this->assertSame('wave', $enc->operateur);
        $this->assertSame(self::ACHETEUR, $enc->confirmee_acheteur_par);

        // Le vendeur doit couvrir commission (0) + part livreur (2000) au règlement.
        $this->internal->definirSolde(self::VENDEUR, 2000.0);

        $this->confirmerPaiement($tx->id)->assertOk()->assertJsonPath('data.statut', 'payee');

        $enc->refresh();
        $this->assertSame('22000.00', $enc->montant_recue);
        $this->assertSame(self::VENDEUR, $enc->confirmee_vendeur_par);
        $this->assertNotNull($enc->payee_at);
        $this->assertSame('wallet_debit', $enc->regle_mode);
        $this->assertNotNull($enc->reglee_at);
        $this->assertSame('cod-settle:'.$enc->id.':vendeur', $enc->regle_reference);

        // Le séquestre plateforme ne bouge jamais en COD.
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->fresh()->escrow_status);

        // Mouvements wallet vérifiés en effets (fakes fidèles : clés uniques).
        $this->assertSame(0.0, $this->internal->soldes[self::VENDEUR]);
        $this->assertSame(2000.0, $this->internal->soldes[self::LIVREUR]);
        $this->assertSame('debit', $this->internal->operations['cod-settle:'.$enc->id.':vendeur']['type']);
        $this->assertSame('credit', $this->internal->operations['cod-settle:'.$enc->id.':livreur']['type']);
    }

    public function test_mauvais_acteur_403_sur_chaque_transition(): void
    {
        [$tx] = $this->checkoutCodOk();

        // presenter : seul le livreur assigné — même avec livreur_id dans le corps.
        $this->postCod($tx->id, 'presenter', self::ACHETEUR, ['livreur_id' => self::LIVREUR])->assertStatus(403);
        $this->presenter($tx->id)->assertOk();

        // confirmer-reception : seul l'acheteur.
        $this->confirmerReception($tx->id, self::VENDEUR)->assertStatus(403);
        $this->confirmerReception($tx->id, self::LIVREUR)->assertStatus(403);
        $this->confirmerReception($tx->id)->assertOk();

        // confirmer-paiement : seul le vendeur.
        $this->confirmerPaiement($tx->id, self::ACHETEUR)->assertStatus(403);
        $this->confirmerPaiement($tx->id, self::LIVREUR)->assertStatus(403);

        // refuser-porte : seul l'acheteur (sur une seconde transaction présentée).
        [$tx2] = $this->checkoutCodOk();
        $this->presenter($tx2->id)->assertOk();
        $this->postCod($tx2->id, 'refuser-porte', self::VENDEUR, ['motif' => 'acheteur_absent'])->assertStatus(403);
        $this->postCod($tx2->id, 'refuser-porte', self::LIVREUR, ['motif' => 'acheteur_absent'])->assertStatus(403);
    }

    public function test_transition_hors_ordre_409(): void
    {
        [$tx] = $this->checkoutCodOk();

        $this->confirmerReception($tx->id)->assertStatus(409);
        $this->confirmerPaiement($tx->id)->assertStatus(409);

        $this->presenter($tx->id)->assertOk();
        $this->confirmerPaiement($tx->id)->assertStatus(409);
    }

    public function test_montant_recue_different_de_l_attendu_422(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();
        $this->presenter($tx->id)->assertOk();
        $this->confirmerReception($tx->id)->assertOk();

        $this->confirmerPaiement($tx->id, self::VENDEUR, 21999)->assertStatus(422);
        $this->confirmerPaiement($tx->id, self::VENDEUR, 22000.01)->assertStatus(422);

        $this->assertSame('confirmee_acheteur', $enc->fresh()->statut);
        $this->confirmerPaiement($tx->id, self::VENDEUR, 22000)->assertOk();
    }

    public function test_reference_mobile_money_dupliquee_422(): void
    {
        [$tx1] = $this->checkoutCodOk();
        $this->presenter($tx1->id)->assertOk();
        $this->confirmerReception($tx1->id)->assertOk();

        [$tx2] = $this->checkoutCodOk();
        $this->presenter($tx2->id)->assertOk();
        // Même référence MM : conflit d'unicité partielle en base → 422 propre.
        $this->confirmerReception($tx2->id)->assertStatus(422);
    }

    public function test_expiration_retour_assignee_puis_echouee_apres_3_tentatives(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();

        for ($i = 1; $i <= 3; $i++) {
            $this->presenter($tx->id)->assertOk();
            $this->assertSame($i, $enc->fresh()->tentatives_presentations);

            Carbon::setTestNow(Carbon::now()->addHours(25));

            $this->withHeader('X-User-Id', self::LIVREUR)
                ->getJson("/api/v1/escrow/transactions/{$tx->id}/cod")
                ->assertOk()
                ->assertJsonPath('data.statut', $i < 3 ? 'assignee' : 'echouee');
        }

        $this->assertNull($enc->fresh()->presentee_at);
        $this->presenter($tx->id)->assertStatus(409);
    }

    public function test_refus_porte_terminal(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();
        $this->presenter($tx->id)->assertOk();

        $this->postCod($tx->id, 'refuser-porte', self::ACHETEUR, ['motif' => 'article_non_conforme'])
            ->assertOk()->assertJsonPath('data.statut', 'refusee_porte');

        $enc->refresh();
        $this->assertSame('article_non_conforme', $enc->motif_refus);
        $this->assertNotNull($enc->refusee_at);

        // Terminal : aucune transition ensuite, jamais un 500.
        $this->presenter($tx->id)->assertStatus(409);
        $this->confirmerReception($tx->id)->assertStatus(409);
        $this->confirmerPaiement($tx->id)->assertStatus(409);
        $this->postCod($tx->id, 'refuser-porte', self::ACHETEUR, ['motif' => 'autre'])->assertStatus(409);
    }

    public function test_reglement_cod_idempotent_au_rejeu(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();
        $this->internal->definirSolde(self::VENDEUR, 5000.0);

        $this->presenter($tx->id)->assertOk();
        $this->confirmerReception($tx->id)->assertOk();
        $this->confirmerPaiement($tx->id)->assertOk();

        // Rejeu vendeur (réponse perdue) : aucun second débit ni crédit.
        $this->confirmerPaiement($tx->id)->assertOk()->assertJsonPath('data.statut', 'payee');

        $this->assertSame(3000.0, $this->internal->soldes[self::VENDEUR]);
        $this->assertSame(2000.0, $this->internal->soldes[self::LIVREUR]);
        $cles = array_filter(array_keys($this->internal->operations), fn ($k) => str_starts_with($k, 'cod-settle:'));
        $this->assertCount(2, $cles);
        $this->assertNotNull($enc->fresh()->reglee_at);
    }

    public function test_vendeur_avec_creance_cod_bloque_au_nouveau_checkout_cod(): void
    {
        [$tx, $enc] = $this->checkoutCodOk();
        // Wallet vendeur vide : le débit commission+part livreur échouera.
        $this->internal->definirSolde(self::VENDEUR, 0.0);

        $this->presenter($tx->id)->assertOk();
        $this->confirmerReception($tx->id)->assertOk();
        // payee reste acquis malgré l'échec du règlement ; créance tracée.
        $this->confirmerPaiement($tx->id)->assertOk()->assertJsonPath('data.statut', 'payee');

        $enc->refresh();
        $this->assertNull($enc->reglee_at);
        $this->assertNull($enc->regle_mode);

        // Gate COD : 422 propre creance_cod_impayee pour ce vendeur.
        $this->checkoutCod()
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'creance_cod_impayee');

        // Le checkout plateforme (séquestre classique) n'est pas bloqué par le gate COD.
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', [
                'type' => 'achat',
                'article_id' => (string) Str::uuid(),
            ])
            ->assertOk();
    }

    public function test_checkout_cod_commune_avec_tarif_snapshot(): void
    {
        $this->internal->livreurTarif = [
            'livreur_id' => self::LIVREUR,
            'commune' => 'Yopougon',
            'montant_fcfa' => '2500.00',
        ];

        // livraison_fcfa historique (2000 par défaut du helper) doit être
        // remplacée par le tarif publié du livreur pour la commune.
        [$tx, $enc] = $this->checkoutCodOk(['commune_destination' => 'Yopougon']);

        $this->assertSame('22500.00', $enc->montant_attendu); // 20000 + 2500
        $this->assertSame('2500.00', $enc->part_livreur_due);
        $this->assertSame('2500.00', $tx->part_livraison_acheteur);
        $this->assertSame('22500.00', $tx->montant);
        $this->assertContains(['getLivreurTarif', self::LIVREUR, 'Yopougon'], $this->internal->calls);
    }

    public function test_checkout_cod_commune_sans_tarif_422_sans_encaissement(): void
    {
        $this->internal->livreurTarif = null; // 404 tarif_introuvable côté auth

        $this->checkoutCod(['commune_destination' => 'Yopougon'])
            ->assertStatus(422)
            ->assertJsonPath('erreur', 'tarif_livreur_introuvable');

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, EncaissementCod::count());
    }

    public function test_checkout_cod_commune_avec_erreur_interne_502_sans_encaissement(): void
    {
        $this->internal->livreurTarifException = new \RuntimeException('Auth indisponible.', 503);

        $this->checkoutCod(['commune_destination' => 'Yopougon'])
            ->assertStatus(502)
            ->assertJsonPath('erreur', 'tarif_livreur_indisponible');

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, EncaissementCod::count());
    }
}
