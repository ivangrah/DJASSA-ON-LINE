<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\Livraison;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Endpoint livreur « marquer livrée » (POST /api/v1/livreur/missions/{id}/livree) :
 * en_cours → livree, remise confirmée poussée à escrow ; aucun PIN/montant exposé.
 */
class MissionLivreurLivreeTest extends TestCase
{
    use RefreshDatabase;

    private const TX = '66666666-6666-4666-8666-666666666666';

    protected function setUp(): void
    {
        parent::setUp();

        $this->internal->transactions = [self::TX => ['escrow_status' => 'held', 'id' => self::TX]];
        $this->internal->transactionException = null;
        $this->internal->remiseRequiseException = null;
        $this->internal->remiseConfirmeeException = null;
    }

    public function test_marquer_livree_pousse_la_remise_a_escrow(): void
    {
        $livreur = $this->livreur();
        $mission = $this->missionAvec($livreur, Livraison::STATUT_EN_COURS);

        $reponse = $this->avecJetons($livreur)
            ->postJson('/api/v1/livreur/missions/'.$mission->id.'/livree');

        $reponse->assertOk()
            ->assertJsonPath('data.statut', Livraison::STATUT_LIVREE)
            ->assertJsonPath('data.id', $mission->id);

        $data = $reponse->json('data');
        $this->assertIsArray($data);
        $this->assertArrayNotHasKey('pin', $data);
        $this->assertArrayNotHasKey('montant', $data);
        $this->assertArrayNotHasKey('montant_fcfa', $data);
        $this->assertArrayNotHasKey('prix', $data);

        $this->assertDatabaseHas('livraisons', [
            'id' => $mission->id,
            'statut' => Livraison::STATUT_LIVREE,
        ]);
        $this->assertSame([['confirmerRemise', $mission->transaction_ref]], $this->appels('confirmerRemise'));
    }

    public function test_marquer_livree_par_un_autre_livreur_est_introuvable(): void
    {
        $proprietaire = $this->livreur();
        $mission = $this->missionAvec($proprietaire, Livraison::STATUT_EN_COURS);
        $intrus = $this->livreur();

        $this->avecJetons($intrus)
            ->postJson('/api/v1/livreur/missions/'.$mission->id.'/livree')
            ->assertNotFound();

        $this->assertDatabaseHas('livraisons', [
            'id' => $mission->id,
            'statut' => Livraison::STATUT_EN_COURS,
        ]);
        $this->assertSame([], $this->appels('confirmerRemise'));
    }

    public function test_marquer_livree_refusee_depuis_un_statut_invalide(): void
    {
        $livreur = $this->livreur();

        // en_attente est hors liste : pas de livreur assigné (contrainte
        // livraisons_en_attente_livreur_check) → 404 d'appartenance, pas un 409.
        foreach ([
            Livraison::STATUT_PROPOSEE,
            Livraison::STATUT_ACCEPTEE,
            Livraison::STATUT_ECHEC,
            Livraison::STATUT_REFUSEE,
            Livraison::STATUT_ANNULEE,
        ] as $statut) {
            $mission = $this->missionAvec($livreur, $statut);

            $this->avecJetons($livreur)
                ->postJson('/api/v1/livreur/missions/'.$mission->id.'/livree')
                ->assertStatus(409);

            $this->assertDatabaseHas('livraisons', [
                'id' => $mission->id,
                'statut' => $statut,
            ]);
        }

        $this->assertSame([], $this->appels('confirmerRemise'));
    }

    public function test_marquer_livree_deja_livree_est_idempotent(): void
    {
        $livreur = $this->livreur();
        $mission = $this->missionAvec($livreur, Livraison::STATUT_LIVREE);

        $this->avecJetons($livreur)
            ->postJson('/api/v1/livreur/missions/'.$mission->id.'/livree')
            ->assertOk()
            ->assertJsonPath('data.statut', Livraison::STATUT_LIVREE);

        $this->assertSame([['confirmerRemise', $mission->transaction_ref]], $this->appels('confirmerRemise'));
    }

    public function test_marquer_livree_sans_jeton_est_401(): void
    {
        $livreur = $this->livreur();
        $mission = $this->missionAvec($livreur, Livraison::STATUT_EN_COURS);

        $this->postJson('/api/v1/livreur/missions/'.$mission->id.'/livree')
            ->assertUnauthorized();
    }

    public function test_marquer_livree_par_un_non_livreur_est_403(): void
    {
        $livreur = $this->livreur();
        $mission = $this->missionAvec($livreur, Livraison::STATUT_EN_COURS);
        $particulier = User::create([
            'nom' => 'Particulier',
            'email' => 'particulier-livree-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'),
            'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ]);

        $this->avecJetons($particulier)
            ->postJson('/api/v1/livreur/missions/'.$mission->id.'/livree')
            ->assertForbidden();
    }

    private function avecJetons(User $user): self
    {
        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    private function livreur(): User
    {
        $livreur = User::create([
            'nom' => 'Livreur Livrée',
            'email' => 'livreur-livree-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'),
            'role' => User::ROLE_LIVREUR,
            'statut' => 'actif',
            'statut_livreur' => 'approved',
        ]);

        Abonnement::create([
            'utilisateur_id' => $livreur->id,
            'formule' => Abonnement::FORMULE_LIVREUR,
            'montant_fcfa' => Abonnement::PRIX_LIVREUR,
            'statut' => Abonnement::STATUT_ACTIVE,
            'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(),
            'fin_at' => now()->addMonth(),
        ]);

        return $livreur;
    }

    private function missionAvec(User $livreur, string $statut): Livraison
    {
        // Réf. fraîche par mission : l'index unique partiel
        // livraisons_transaction_ref_active_unique refuse deux missions
        // actives sur la même transaction_ref (boucle des statuts invalides).
        $reference = (string) Str::uuid();
        $this->internal->transactions[$reference] = ['escrow_status' => 'held', 'id' => $reference];

        return Livraison::create([
            'transaction_ref' => $reference,
            'livreur_id' => $livreur->id,
            'statut' => $statut,
        ]);
    }

    private function appels(string $methode): array
    {
        return array_values(array_filter(
            $this->internal->calls,
            fn (array $appel) => $appel[0] === $methode
        ));
    }
}
