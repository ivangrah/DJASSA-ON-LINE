<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\CandidatureLivreur;
use App\Models\Livraison;
use App\Models\LivreurTarif;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 3 (1) — création système interne des missions + résolution par transaction. */
class MissionSystemeInterneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->internal->transactionException = null;
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Interne Test', 'email' => 'interne-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function tx(array $extra = []): string
    {
        $ref = (string) Str::uuid();
        $this->internal->transactions[$ref] = array_merge(['escrow_status' => 'held', 'id' => $ref], $extra);

        return $ref;
    }

    private function sig(string $method, string $path, string $body = ''): string
    {
        return hash_hmac('sha256', $method."\n".$path."\n".$body, (string) config('services.internal.signing_key'));
    }

    /** POST interne signé sur le corps brut réel envoyé. */
    private function posterSigne(string $path, array $payload)
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DJASSA_SIGNATURE' => $this->sig('POST', $path, $body),
        ], $body);
    }

    private function livreurEligible(): User
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        CandidatureLivreur::create([
            'user_id' => $livreur->id, 'statut' => 'approved', 'ville' => 'Abidjan', 'zone' => 'Yopougon',
            'commune_residence' => 'Yopougon', 'zones_couvertes' => ['Yopougon'],
        ]);
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => 'active', 'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);

        return $livreur;
    }

    public function test_creation_interne_auto_assignee_201(): void
    {
        $livreur = $this->livreurEligible();
        $ref = $this->tx();
        $path = '/internal/livreur/missions';

        $r = $this->posterSigne($path, [
                'transaction_ref' => $ref, 'commune_enlevement' => 'Yopougon',
            ])->assertStatus(201)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE)
            ->assertJsonPath('data.livreur_id', $livreur->id)
            ->assertJsonPath('data.mode_attribution', 'automatique');
        $this->assertNotEmpty($r->json('data.id'));
    }

    public function test_creation_interne_sans_eligible_en_attente_persistee_201(): void
    {
        $ref = $this->tx();
        $path = '/internal/livreur/missions';

        $this->posterSigne($path, ['transaction_ref' => $ref, 'commune_enlevement' => 'Yopougon'])
            ->assertStatus(201)->assertJsonPath('data.statut', Livraison::STATUT_EN_ATTENTE)
            ->assertJsonPath('data.livreur_id', null);
        $this->assertDatabaseHas('livraisons', [
            'transaction_ref' => $ref, 'statut' => Livraison::STATUT_EN_ATTENTE,
            'commune_enlevement' => 'Yopougon',
        ]);
    }

    public function test_creation_interne_replay_200_meme_ligne(): void
    {
        $livreur = $this->livreurEligible();
        $ref = $this->tx();
        $path = '/internal/livreur/missions';
        $body = ['transaction_ref' => $ref, 'commune_enlevement' => 'Yopougon'];

        $first = $this->posterSigne($path, $body)->assertStatus(201);
        $second = $this->posterSigne($path, $body)->assertStatus(200)
            ->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, Livraison::where('transaction_ref', $ref)->count());
    }

    public function test_creation_interne_uuid_invalide_422_et_signature_invalide_401(): void
    {
        $path = '/internal/livreur/missions';
        $this->posterSigne($path, ['transaction_ref' => 'pas-un-uuid'])->assertStatus(422);

        $ref = $this->tx();
        $this->withHeaders(['X-Djassa-Signature' => 'mauvaise-signature'])
            ->postJson($path, ['transaction_ref' => $ref])->assertStatus(401);
    }

    public function test_par_transaction_authentifie_partie_200_tiers_404(): void
    {
        $livreur = $this->livreurEligible();
        $acheteur = $this->user(['nom' => 'Acheteur PT']);
        $tiers = $this->user(['nom' => 'Tiers PT']);
        $ref = $this->tx(['acheteur_id' => $acheteur->id, 'vendeur_id' => $this->user()->id]);
        $mission = Livraison::create([
            'transaction_ref' => $ref, 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_PROPOSEE,
        ]);
        $url = '/api/v1/livreur/missions/par-transaction/'.$ref;

        $this->withToken($acheteur->createToken('test')->plainTextToken)->getJson($url)
            ->assertStatus(200)->assertJsonPath('data.id', $mission->id)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE);
        $this->app['auth']->forgetGuards();
        $this->withToken($tiers->createToken('test')->plainTextToken)->getJson($url)->assertStatus(404);
    }

    public function test_par_transaction_interne_signe_sans_controle_partie(): void
    {
        $livreur = $this->livreurEligible();
        LivreurTarif::create(['livreur_id' => $livreur->id, 'commune' => 'Plateau', 'montant_fcfa' => 2100]);
        $ref = $this->tx();
        $mission = Livraison::create([
            'transaction_ref' => $ref, 'livreur_id' => $livreur->id,
            'statut' => Livraison::STATUT_PROPOSEE, 'commune_destination' => 'Plateau',
            'tarif_snapshot_fcfa' => 2100,
        ]);
        $path = '/internal/livreur/missions/par-transaction/'.$ref;

        $this->withHeaders(['X-Djassa-Signature' => $this->sig('GET', $path, '[]')])->getJson($path)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $mission->id)
            ->assertJsonPath('data.livreur_id', $livreur->id)
            ->assertJsonPath('data.tarif_snapshot_fcfa', '2100.00')
            ->assertJsonPath('data.commune_destination', 'Plateau');

        $this->withHeaders(['X-Djassa-Signature' => 'mauvaise'])->getJson($path)->assertStatus(401);
    }
}
