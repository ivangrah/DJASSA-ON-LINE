<?php

namespace Tests\Feature;

use App\Models\EncaissementCod;
use App\Models\Transaction;
use App\Services\InternalApiClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Lot 3 — (1) déclencheur best-effort de création de mission au checkout
 * quand une commune_destination est fournie ; (2) conversion
 * plateforme→COD après attribution (mission proposee), TX courte sous
 * lockForUpdate, trigger DBA 000008 (plateforme→livraison initiated only).
 */
class ConversionCodMissionTest extends TestCase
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

    private function creerTxPlateforme(array $overrides = []): Transaction
    {
        return Transaction::create($overrides + [
            'acheteur_id' => self::ACHETEUR,
            'vendeur_id' => self::VENDEUR,
            'article_id' => (string) Str::uuid(),
            'type' => Transaction::TYPE_ACHAT,
            'mode_paiement' => Transaction::MODE_PLATEFORME,
            'escrow_status' => Transaction::ESCROW_INITIATED,
            'prix_produit' => 20000,
            'montant' => 22000,
            'montant_total' => 22504,
            'commission' => 1000,
            'part_vendeur' => 19000,
            'part_livraison_acheteur' => 2000,
            'part_livraison_vendeur' => 0,
            'part_livreur' => null,
            'livreur_id' => null,
        ]);
    }

    private function missionProposee(array $overrides = []): array
    {
        return $overrides + [
            'id' => (string) Str::uuid(),
            'statut' => 'proposee',
            'livreur_id' => self::LIVREUR,
            'tarif_snapshot_fcfa' => '2500.00',
            'commune_destination' => 'Yopougon',
        ];
    }

    private function convertir(string $txId, string $acteur = self::ACHETEUR, string $commune = 'Yopougon'): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-User-Id', $acteur)
            ->postJson("/api/v1/escrow/transactions/{$txId}/cod/convertir", ['commune_destination' => $commune]);
    }

    /** Crée une créance COD impayée du vendeur de test (payee, reglee_at NULL). */
    private function creerCreanceCodPourVendeur(): void
    {
        $txCod = $this->creerTxPlateforme([
            'mode_paiement' => Transaction::MODE_LIVRAISON,
            'livreur_id' => self::LIVREUR,
        ]);
        EncaissementCod::create([
            'transaction_id' => $txCod->id,
            'statut' => EncaissementCod::STATUT_PAYEE,
            'mode_encaissement' => EncaissementCod::MODE_DIRECT_VENDEUR,
            'reference_presentee' => 'DJASSA-COD-'.strtoupper($txCod->id),
            'reference_mobile_money' => 'REFCREANCE1',
            'operateur' => 'wave',
            'montant_attendu' => 22000,
            'montant_recue' => 22000,
            'tentatives_presentations' => 1,
            'confirmee_acheteur_at' => now(),
            'confirmee_acheteur_par' => self::ACHETEUR,
            'confirmee_vendeur_at' => now(),
            'confirmee_vendeur_par' => self::VENDEUR,
            'payee_at' => now(),
            'commission_due' => 0,
            'part_livreur_due' => 2000,
            'regle_mode' => null,
            'reglee_at' => null,
        ]);
    }

    private function checkout(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-User-Id', self::ACHETEUR)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/escrow/checkout', $payload);
    }

    /** @return list<array> Appels de création de mission enregistrés par le fake. */
    private function appelsCreationMission(): array
    {
        return array_values(array_filter(
            $this->internal->calls,
            fn ($c) => $c[0] === 'creerMissionLivraison'
        ));
    }

    // ---------- Déclencheur mission au checkout ----------

    public function test_checkout_cod_avec_commune_declenche_creation_mission(): void
    {
        $this->internal->article['ville'] = 'Plateau'; // déjà chargé par getArticle
        $this->internal->livreurTarif = ['montant_fcfa' => '2500.00'];

        $response = $this->checkout([
            'type' => 'achat',
            'article_id' => (string) Str::uuid(),
            'mode_paiement' => 'livraison',
            'livreur_id' => self::LIVREUR,
            'commune_destination' => 'Yopougon',
        ])->assertOk();

        $txId = $response->json('transaction_id');
        $this->assertContains(
            ['creerMissionLivraison', $txId, 'Plateau', 'Yopougon'],
            $this->internal->calls
        );
        // Exactement une fois (pas seulement ≥ 1).
        $this->assertCount(1, $this->appelsCreationMission());
        $this->assertSame(
            [['creerMissionLivraison', $txId, 'Plateau', 'Yopougon']],
            $this->appelsCreationMission()
        );
    }

    public function test_checkout_plateforme_avec_commune_declenche_creation_mission(): void
    {
        $this->internal->livreurTarif = ['montant_fcfa' => '2500.00'];

        $response = $this->checkout([
            'type' => 'achat',
            'article_id' => (string) Str::uuid(),
            'livreur_id' => self::LIVREUR,
            'commune_destination' => 'Yopougon',
        ])->assertOk();

        $txId = $response->json('transaction_id');
        // ville absente du payload article simulé -> commune_enlevement null.
        $this->assertContains(
            ['creerMissionLivraison', $txId, null, 'Yopougon'],
            $this->internal->calls
        );
        // Exactement une fois (pas seulement ≥ 1).
        $this->assertCount(1, $this->appelsCreationMission());
        $this->assertSame(
            [['creerMissionLivraison', $txId, null, 'Yopougon']],
            $this->appelsCreationMission()
        );
    }

    public function test_echec_creation_mission_non_bloquant_pour_le_checkout(): void
    {
        $this->internal->livreurTarif = ['montant_fcfa' => '2500.00'];
        $this->internal->missionCreationException = new RuntimeException('Auth indisponible.', 503);

        $this->checkout([
            'type' => 'achat',
            'article_id' => (string) Str::uuid(),
            'mode_paiement' => 'livraison',
            'livreur_id' => self::LIVREUR,
            'commune_destination' => 'Yopougon',
        ])->assertOk();

        $this->assertCount(1, $this->appelsCreationMission());
        $this->assertSame(1, Transaction::count());
        $this->assertSame(1, EncaissementCod::count());
    }

    public function test_checkout_livraison_sans_commune_aucun_appel_creation_mission(): void
    {
        // Sans commune_destination : aucun appel interne de création de
        // mission (ni de tarif, lui aussi gaté par la commune) ; le
        // comportement historique du checkout livraison est inchangé.
        $response = $this->checkout([
            'type' => 'achat',
            'article_id' => (string) Str::uuid(),
            'mode_paiement' => 'livraison',
            'livreur_id' => self::LIVREUR,
        ])->assertOk();

        $this->assertNotEmpty($response->json('transaction_id'));
        $this->assertCount(0, $this->appelsCreationMission());
        $appelsTarif = array_filter($this->internal->calls, fn ($c) => $c[0] === 'getLivreurTarif');
        $this->assertCount(0, $appelsTarif);
        $this->assertSame(1, Transaction::count());
        $this->assertSame(1, EncaissementCod::count());
    }

    // ---------- Conversion plateforme -> COD ----------

    public function test_conversion_happy_path_avec_tarif_snapshot_mission(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee();

        $this->convertir($tx->id)
            ->assertOk()
            ->assertJsonPath('data.statut', 'assignee')
            ->assertJsonPath('data.montant_attendu', '22500.00')
            ->assertJsonPath('data.part_livreur_due', '2500.00')
            ->assertJsonPath('data.commission_due', '1000.00');

        $tx->refresh();
        $this->assertSame(Transaction::MODE_LIVRAISON, $tx->mode_paiement);
        $this->assertSame(Transaction::ESCROW_INITIATED, $tx->escrow_status);
        $this->assertSame(self::LIVREUR, (string) $tx->livreur_id);
        $this->assertSame('2500.00', $tx->part_livraison_acheteur);
        $this->assertSame('2500.00', $tx->part_livreur);

        $enc = EncaissementCod::firstOrFail();
        $this->assertSame($tx->id, $enc->transaction_id);
        $this->assertSame('DJASSA-COD-'.strtoupper($tx->id), $enc->reference_presentee);
        // Le tarif snapshot mission prime : aucun appel tarif complémentaire.
        $appelsTarif = array_filter($this->internal->calls, fn ($c) => $c[0] === 'getLivreurTarif');
        $this->assertCount(0, $appelsTarif);
    }

    public function test_conversion_avec_repli_sur_endpoint_tarif(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee(['tarif_snapshot_fcfa' => null]);
        $this->internal->livreurTarif = ['montant_fcfa' => '1800.00'];

        $this->convertir($tx->id)->assertOk()
            ->assertJsonPath('data.montant_attendu', '21800.00')
            ->assertJsonPath('data.part_livreur_due', '1800.00');
    }

    public function test_conversion_mission_acceptee_succes(): void
    {
        // Arbitrage chef : un livreur déjà engagé (acceptee) est le meilleur
        // cas — la conversion doit l'accepter comme proposee.
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee(['statut' => 'acceptee']);

        $this->convertir($tx->id)->assertOk()
            ->assertJsonPath('data.statut', 'assignee')
            ->assertJsonPath('data.montant_attendu', '22500.00');

        $this->assertSame(Transaction::MODE_LIVRAISON, $tx->fresh()->mode_paiement);
        $this->assertSame(1, EncaissementCod::count());
    }

    public function test_conversion_vendeur_creancier_409_avant_tout_appel_externe(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->creerCreanceCodPourVendeur();
        $this->internal->missionParTransaction = $this->missionProposee();

        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'creance_cod_impayee');

        // Gate avant tout appel externe : ni mission, ni tarif résolus.
        $externes = array_filter($this->internal->calls, fn ($c) => in_array($c[0], ['getMissionParTransaction', 'getLivreurTarif'], true));
        $this->assertCount(0, $externes);
        $this->assertSame(1, EncaissementCod::count()); // seule la créance préexistante
        $this->assertSame(Transaction::MODE_PLATEFORME, $tx->fresh()->mode_paiement);
    }

    public function test_conversion_creance_prioritaire_sur_mission_en_attente(): void
    {
        // Ordre final documenté : acheteur → état → créance → mission → tarif.
        $tx = $this->creerTxPlateforme();
        $this->creerCreanceCodPourVendeur();
        $this->internal->missionParTransaction = $this->missionProposee([
            'statut' => 'en_attente',
            'livreur_id' => null,
            'tarif_snapshot_fcfa' => null,
        ]);

        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'creance_cod_impayee');
    }

    public function test_conversion_mission_en_attente_409_livreur_non_assigne(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee([
            'statut' => 'en_attente',
            'livreur_id' => null,
            'tarif_snapshot_fcfa' => null,
        ]);

        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'livreur_non_assigne');

        $this->assertSame(0, EncaissementCod::count());
        $this->assertSame(Transaction::MODE_PLATEFORME, $tx->fresh()->mode_paiement);
    }

    public function test_conversion_mission_absente_409_livreur_non_assigne(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = null; // 404 par-transaction

        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'livreur_non_assigne');

        $this->assertSame(0, EncaissementCod::count());
    }

    public function test_conversion_tarif_absent_409_sans_encaissement(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee(['tarif_snapshot_fcfa' => null]);
        $this->internal->livreurTarif = null; // 404 endpoint tarif

        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'tarif_livreur_introuvable');

        $this->assertSame(0, EncaissementCod::count());
        $this->assertSame(Transaction::MODE_PLATEFORME, $tx->fresh()->mode_paiement);
    }

    public function test_conversion_non_acheteur_403_avant_tout_appel_externe(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee();

        $this->convertir($tx->id, self::VENDEUR)->assertStatus(403);

        $this->assertSame(0, EncaissementCod::count());
        $appels = array_filter($this->internal->calls, fn ($c) => $c[0] === 'getMissionParTransaction');
        $this->assertCount(0, $appels);
    }

    public function test_conversion_transaction_held_409_conversion_impossible(): void
    {
        $tx = $this->creerTxPlateforme(['escrow_status' => Transaction::ESCROW_HELD]);
        $this->internal->missionParTransaction = $this->missionProposee();

        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'conversion_impossible');

        $this->assertSame(0, EncaissementCod::count());
    }

    public function test_double_conversion_seconde_vue_en_conversion_impossible(): void
    {
        $tx = $this->creerTxPlateforme();
        $this->internal->missionParTransaction = $this->missionProposee();

        $this->convertir($tx->id)->assertOk();
        $this->convertir($tx->id)->assertStatus(409)
            ->assertJsonPath('code', 'conversion_impossible');

        $this->assertSame(1, EncaissementCod::count());
    }

    public function test_retour_livraison_vers_plateforme_toujours_rejete_par_la_db(): void
    {
        $tx = $this->creerTxPlateforme([
            'mode_paiement' => Transaction::MODE_LIVRAISON,
            'livreur_id' => self::LIVREUR,
        ]);

        try {
            DB::transaction(fn () => $tx->update(['mode_paiement' => Transaction::MODE_PLATEFORME]));
            $this->fail('Le retour livraison->plateforme doit être rejeté par la contrainte/trigger DB.');
        } catch (QueryException $e) {
            $this->assertSame('23514', (string) ($e->errorInfo[0] ?? ''));
        }

        $this->assertSame(Transaction::MODE_LIVRAISON, $tx->fresh()->mode_paiement);
    }

    // ---------- Client réel : signatures des appels mission ----------

    public function test_client_reel_missions_signatures_et_unwrap(): void
    {
        $key = 'test-signing-key';
        $txRef = (string) Str::uuid();
        Http::fake([
            'internal/livreur/missions/par-transaction/*' => Http::response(['data' => [
                'id' => 'mission-1', 'statut' => 'proposee', 'livreur_id' => self::LIVREUR,
                'tarif_snapshot_fcfa' => '2500.00', 'commune_destination' => 'Yopougon',
            ]], 200),
            'internal/livreur/missions' => Http::response(['data' => [
                'id' => 'mission-1', 'statut' => 'en_attente', 'livreur_id' => null, 'mode_attribution' => 'systeme',
            ]], 201),
        ]);

        $client = new InternalApiClient('http://internal', $key);

        $creee = $client->creerMissionLivraison($txRef, 'Plateau', 'Yopougon');
        $this->assertSame('mission-1', $creee['id'] ?? null);

        $mission = $client->getMissionParTransaction($txRef);
        $this->assertSame('proposee', $mission['statut'] ?? null);

        Http::assertSent(function (HttpClientRequest $request) use ($key, $txRef): bool {
            if ($request->method() === 'POST' && $request->url() === 'http://internal/livreur/missions') {
                $body = json_decode($request->body(), true);

                return $body === [
                    'transaction_ref' => $txRef,
                    'commune_enlevement' => 'Plateau',
                    'commune_destination' => 'Yopougon',
                ] && $request->header('X-Djassa-Signature')[0] ===
                    hash_hmac('sha256', "POST\n/internal/livreur/missions\n".$request->body(), $key);
            }

            return $request->method() === 'GET'
                && $request->url() === 'http://internal/livreur/missions/par-transaction/'.$txRef
                && $request->header('X-Djassa-Signature')[0] ===
                    hash_hmac('sha256', "GET\n/internal/livreur/missions/par-transaction/{$txRef}\n[]", $key);
        });
    }
}
