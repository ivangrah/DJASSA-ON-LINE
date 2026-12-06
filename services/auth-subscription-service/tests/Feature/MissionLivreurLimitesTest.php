<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\Livraison;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Lot 9 : limites de charge et de tentatives des missions livreur.
 * - 3 missions actives (proposee/acceptee/en_cours) maximum par livreur ;
 * - 3 tentatives de livraison maximum, la 4ᵉ est refusée et la mission annulée.
 */
class MissionLivreurLimitesTest extends TestCase
{
    use RefreshDatabase;

    private const TX1 = '11111111-1111-4111-8111-111111111111';
    private const TX2 = '22222222-2222-4222-8222-222222222222';
    private const TX3 = '33333333-3333-4333-8333-333333333333';
    private const TX4 = '44444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        config(['brevo.otp_pepper' => 'test-otp-pepper-limites']);

        $this->internal->transactionException = null;
        $this->internal->transactions = [
            self::TX1 => ['escrow_status' => 'held', 'id' => self::TX1],
            self::TX2 => ['escrow_status' => 'held', 'id' => self::TX2],
            self::TX3 => ['escrow_status' => 'held', 'id' => self::TX3],
            self::TX4 => ['escrow_status' => 'held', 'id' => self::TX4],
        ];
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Livreur Limites', 'email' => 'livreur-limites-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function livreur(): User
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => Abonnement::FORMULE_LIVREUR,
            'montant_fcfa' => Abonnement::PRIX_LIVREUR, 'statut' => Abonnement::STATUT_ACTIVE,
            'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);

        return $livreur;
    }

    private function admin(): User
    {
        return $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-limites-'.uniqid().'@example.ci']);
    }

    private function mission(User $livreur, string $statut, string $tx): Livraison
    {
        return Livraison::create([
            'transaction_ref' => $tx,
            'livreur_id' => $livreur->id,
            'statut' => $statut,
        ]);
    }

    private function attribuer(User $admin, User $livreur, string $tx)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($admin->createToken('test')->plainTextToken)
            ->postJson('/api/v1/admin/livreur/missions', [
                'transaction_ref' => $tx,
                'livreur_id' => $livreur->id,
            ]);
    }

    public function test_quatrieme_mission_active_refusee(): void
    {
        $admin = $this->admin();
        $livreur = $this->livreur();
        $this->mission($livreur, Livraison::STATUT_PROPOSEE, self::TX1);
        $this->mission($livreur, Livraison::STATUT_ACCEPTEE, self::TX2);
        $this->mission($livreur, Livraison::STATUT_EN_COURS, self::TX3);

        $this->attribuer($admin, $livreur, self::TX4)->assertStatus(409);

        $this->assertDatabaseMissing('livraisons', ['transaction_ref' => self::TX4]);
    }

    public function test_missions_terminales_ne_comptent_pas_dans_la_limite(): void
    {
        $admin = $this->admin();
        $livreur = $this->livreur();
        $this->mission($livreur, Livraison::STATUT_REFUSEE, self::TX1);
        $this->mission($livreur, Livraison::STATUT_ANNULEE, self::TX2);
        $this->mission($livreur, Livraison::STATUT_LIVREE, self::TX3);

        $this->attribuer($admin, $livreur, self::TX4)
            ->assertStatus(201)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE);
    }

    public function test_reattribution_idempotente_ne_consomme_pas_de_place_supplementaire(): void
    {
        $admin = $this->admin();
        $livreur = $this->livreur();
        $existante = $this->mission($livreur, Livraison::STATUT_PROPOSEE, self::TX1);
        $this->mission($livreur, Livraison::STATUT_ACCEPTEE, self::TX2);
        $this->mission($livreur, Livraison::STATUT_EN_COURS, self::TX3);

        $this->attribuer($admin, $livreur, self::TX1)
            ->assertStatus(201)
            ->assertJsonPath('data.id', $existante->id);
    }

    /** Action livreur (accept/start/echec/reprise) avec son jeton. */
    private function action(User $livreur, Livraison $mission, string $action, int $attendu)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($livreur->createToken('test')->plainTextToken)
            ->postJson('/api/v1/livreur/missions/'.$mission->id.'/'.$action)
            ->assertStatus($attendu);
    }

    public function test_troisieme_tentative_autorisee_puis_quatrieme_refusee_et_mission_annulee(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur, Livraison::STATUT_ACCEPTEE, self::TX1);

        $this->assertSame(1, $mission->fresh()->tentatives); // démarrage = 1ʳᵉ tentative

        $this->action($livreur, $mission, 'start', 200);
        $this->action($livreur, $mission, 'echec', 200);

        $this->action($livreur, $mission, 'reprise', 200); // 2ᵉ tentative
        $this->assertSame(2, $mission->fresh()->tentatives);

        $this->action($livreur, $mission, 'echec', 200);
        $this->action($livreur, $mission, 'reprise', 200); // 3ᵉ tentative autorisée
        $this->assertSame(3, $mission->fresh()->tentatives);

        $this->action($livreur, $mission, 'echec', 200);
        $this->action($livreur, $mission, 'reprise', 409); // 4ᵉ tentative refusée

        $mission->refresh();
        $this->assertSame(Livraison::STATUT_ANNULEE, $mission->statut);
        $this->assertStringContainsString('tentatives', (string) $mission->motif_annulation);
        $this->assertSame(3, $mission->tentatives);
    }

    public function test_reprise_sans_echec_reste_refusee(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur, Livraison::STATUT_EN_COURS, self::TX1);

        $this->action($livreur, $mission, 'reprise', 409);

        $this->assertSame(Livraison::STATUT_EN_COURS, $mission->fresh()->statut);
    }
}
