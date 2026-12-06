<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\Livraison;
use App\Models\User;
use App\Services\MissionLivreurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * Lot 7 partie 2 : branchement de la remise escrow aux missions livreur.
 * L'attribution marque la remise obligatoire, la livraison la confirme, et une
 * indisponibilité escrow ne casse jamais l'opération locale.
 */
class MissionRemiseEscrowTest extends TestCase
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

    private function livreur(): User
    {
        $livreur = User::create([
            'nom' => 'Livreur Remise', 'email' => 'livreur-remise-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_LIVREUR,
            'statut' => 'actif', 'statut_livreur' => 'approved',
        ]);
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => Abonnement::FORMULE_LIVREUR,
            'montant_fcfa' => Abonnement::PRIX_LIVREUR, 'statut' => Abonnement::STATUT_ACTIVE,
            'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);

        return $livreur;
    }

    private function mission(string $statut = Livraison::STATUT_EN_COURS): Livraison
    {
        return Livraison::create([
            'transaction_ref' => self::TX,
            'livreur_id' => $this->livreur()->id,
            'statut' => $statut,
        ]);
    }

    /** @return array<int, array<int, mixed>> appels du fake pour une méthode donnée */
    private function appels(string $methode): array
    {
        return array_values(array_filter($this->internal->calls, fn (array $appel) => $appel[0] === $methode));
    }

    public function test_attribution_marque_la_remise_requise(): void
    {
        $livreur = $this->livreur();

        $mission = app(MissionLivreurService::class)->attribuer(self::TX, $livreur->id);

        $this->assertSame(Livraison::STATUT_PROPOSEE, $mission->statut);
        $this->assertSame([['marquerRemiseRequise', self::TX]], $this->appels('marquerRemiseRequise'));
        $this->assertSame([self::TX], $this->internal->remisesRequises);
    }

    public function test_attribution_reste_possible_si_escrow_indisponible(): void
    {
        $this->internal->remiseRequiseException = new RuntimeException('Appel interne POST /internal/escrow/transactions/'.self::TX.'/remise-requise échoué (503).');

        $mission = app(MissionLivreurService::class)->attribuer(self::TX, $this->livreur()->id);

        $this->assertSame(Livraison::STATUT_PROPOSEE, $mission->statut);
        // Une reprise, puis abandon tracé : l'attribution n'est jamais annulée.
        $this->assertCount(2, $this->appels('marquerRemiseRequise'));
        $this->assertSame([], $this->internal->remisesRequises);
        $this->assertDatabaseHas('livraisons', ['transaction_ref' => self::TX, 'statut' => Livraison::STATUT_PROPOSEE]);
    }

    public function test_transition_livree_confirme_la_remise(): void
    {
        $mission = $this->mission();

        $livree = app(MissionLivreurService::class)->transition($mission->id, Livraison::STATUT_LIVREE);

        $this->assertSame(Livraison::STATUT_LIVREE, $livree->statut);
        $this->assertSame([['confirmerRemise', self::TX]], $this->appels('confirmerRemise'));
        $this->assertSame([self::TX], $this->internal->remisesConfirmees);
    }

    public function test_transition_livree_reste_livree_si_escrow_indisponible(): void
    {
        $this->internal->remiseConfirmeeException = new RuntimeException('Appel interne POST /internal/escrow/transactions/'.self::TX.'/remise-confirmee échoué (503).');
        $mission = $this->mission();

        $livree = app(MissionLivreurService::class)->transition($mission->id, Livraison::STATUT_LIVREE);

        $this->assertSame(Livraison::STATUT_LIVREE, $livree->statut);
        $this->assertCount(2, $this->appels('confirmerRemise'));
        $this->assertSame(Livraison::STATUT_LIVREE, $mission->fresh()->statut);
    }

    public function test_transition_non_livree_n_appelle_pas_escrow(): void
    {
        $mission = $this->mission();

        app(MissionLivreurService::class)->transition($mission->id, Livraison::STATUT_ECHEC);

        $this->assertSame([], $this->appels('confirmerRemise'));
    }
}
