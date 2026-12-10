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

/** Lot livreur auto — désignation lecture seule avant création de TX escrow. */
class DesigneAutoLivreurTest extends TestCase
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
            'nom' => 'Designe Test', 'email' => 'designe-'.uniqid().'@example.ci',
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

    private function posterSigne(string $path, array $payload)
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DJASSA_SIGNATURE' => $this->sig('POST', $path, $body),
        ], $body);
    }

    /** Livreur éligible (résidence Yopougon) avec tarif actif Plateau = 2500. */
    private function livreurEligibleAvecTarif(): User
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
        LivreurTarif::create(['livreur_id' => $livreur->id, 'commune' => 'Plateau', 'montant_fcfa' => 2500]);

        return $livreur;
    }

    public function test_designe_auto_signe_retourne_livreur_eligible_et_tarif_sans_ecrire(): void
    {
        $livreur = $this->livreurEligibleAvecTarif();

        $this->posterSigne('/internal/livreur/designe-auto', [
            'commune_enlevement' => 'Yopougon',
            'commune_destination' => 'Plateau',
        ])->assertStatus(200)
            ->assertJsonPath('data.livreur_id', $livreur->id)
            ->assertJsonPath('data.tarif_snapshot_fcfa', 2500);

        // Désignation lecture seule : aucune mission créée.
        $this->assertSame(0, Livraison::count());
    }

    public function test_designe_auto_aucun_candidat_422(): void
    {
        $this->posterSigne('/internal/livreur/designe-auto', [
            'commune_destination' => 'Plateau',
        ])->assertStatus(422);
    }

    public function test_designe_auto_commune_destination_absente_422(): void
    {
        $this->livreurEligibleAvecTarif();

        $this->posterSigne('/internal/livreur/designe-auto', [
            'commune_enlevement' => 'Yopougon',
        ])->assertStatus(422);
    }

    public function test_designe_auto_non_signe_rejete_401(): void
    {
        $this->livreurEligibleAvecTarif();

        $this->withHeaders(['X-Djassa-Signature' => 'mauvaise-signature'])
            ->postJson('/internal/livreur/designe-auto', ['commune_destination' => 'Plateau'])
            ->assertStatus(401);
    }

    public function test_mission_avec_livreur_id_explicite_attribue_ce_livreur(): void
    {
        // L'auto choisirait le livreur résidence Yopougon (tier 0) ; l'explicite
        // impose le second (tier 1, zones) : le test discrimine la branche.
        $this->livreurEligibleAvecTarif();
        $explicite = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        CandidatureLivreur::create([
            'user_id' => $explicite->id, 'statut' => 'approved', 'ville' => 'Abidjan', 'zone' => 'Cocody',
            'commune_residence' => 'Cocody', 'zones_couvertes' => ['Yopougon', 'Plateau'],
        ]);
        Abonnement::create([
            'utilisateur_id' => $explicite->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => 'active', 'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);
        LivreurTarif::create(['livreur_id' => $explicite->id, 'commune' => 'Plateau', 'montant_fcfa' => 3000]);

        $ref = $this->tx();
        $this->posterSigne('/internal/livreur/missions', [
            'transaction_ref' => $ref,
            'livreur_id' => $explicite->id,
            'commune_enlevement' => 'Yopougon',
            'commune_destination' => 'Plateau',
        ])->assertStatus(201)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE)
            ->assertJsonPath('data.livreur_id', $explicite->id);

        $this->assertDatabaseHas('livraisons', [
            'transaction_ref' => $ref,
            'livreur_id' => $explicite->id,
            'statut' => Livraison::STATUT_PROPOSEE,
            'commune_destination' => 'Plateau',
        ]);
        $this->assertSame('3000.00', (string) Livraison::firstOrFail()->tarif_snapshot_fcfa);
    }
}
