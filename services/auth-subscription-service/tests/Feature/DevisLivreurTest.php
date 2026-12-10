<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\CandidatureLivreur;
use App\Models\LivreurTarif;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Bankai §2 — devis tarif livreur lecture seule pour le récap frontend (jamais de livreur_id). */
class DevisLivreurTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Devis Test', 'email' => 'devis-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    /** Livreur éligible Cocody (fixture test) avec tarif actif Cocody = 2500. */
    private function livreurCocody(): User
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        CandidatureLivreur::create([
            'user_id' => $livreur->id, 'statut' => 'approved', 'ville' => 'Abidjan', 'zone' => 'Cocody',
            'commune_residence' => 'Cocody', 'zones_couvertes' => ['Cocody'],
        ]);
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => Abonnement::FORMULE_LIVREUR, 'montant_fcfa' => 5000,
            'statut' => Abonnement::STATUT_ACTIVE, 'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);
        LivreurTarif::create(['livreur_id' => $livreur->id, 'commune' => 'Cocody', 'montant_fcfa' => 2500]);

        return $livreur;
    }

    public function test_devis_candidat_disponible_tarif_sans_livreur_id(): void
    {
        $this->livreurCocody();
        $acheteur = $this->user();

        $r = $this->withToken($acheteur->createToken('test')->plainTextToken)
            ->getJson('/api/v1/livreur/designe-auto?commune_destination=Cocody')
            ->assertStatus(200)
            ->assertJsonPath('data.disponible', true)
            ->assertJsonPath('data.tarif_snapshot_fcfa', 2500);

        // Jamais d'identité livreur dans la réponse devis.
        $this->assertArrayNotHasKey('livreur_id', $r->json('data'));
        $this->assertStringNotContainsString('livreur_id', $r->getContent());
    }

    public function test_devis_aucun_candidat_disponible_false_tarif_null(): void
    {
        $this->livreurCocody();
        $acheteur = $this->user();

        $this->withToken($acheteur->createToken('test')->plainTextToken)
            ->getJson('/api/v1/livreur/designe-auto?commune_destination=Sassandra')
            ->assertStatus(200)
            ->assertJsonPath('data.disponible', false)
            ->assertJsonPath('data.tarif_snapshot_fcfa', null);
    }

    public function test_devis_commune_absente_422(): void
    {
        $acheteur = $this->user();

        $this->withToken($acheteur->createToken('test')->plainTextToken)
            ->getJson('/api/v1/livreur/designe-auto')
            ->assertStatus(422);
    }

    public function test_devis_non_authentifie_rejete(): void
    {
        $this->getJson('/api/v1/livreur/designe-auto?commune_destination=Cocody')
            ->assertStatus(401);
    }
}
