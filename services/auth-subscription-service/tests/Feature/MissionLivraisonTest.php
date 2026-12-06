<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\Livraison;
use App\Models\User;
use App\Services\CandidatureLivreurService;
use App\Services\MissionLivreurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * Étape 7 — missions de livraison : éligibilité Escrow, idempotence, attribution,
 * accès propriétaire, confidentialité, suspension et conservation des missions terminales.
 */
class MissionLivraisonTest extends TestCase
{
    use RefreshDatabase;

    private const TX = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['brevo.otp_pepper' => 'test-otp-pepper-etape-7']);
        $this->internal->transactions = [];
        $this->internal->transactionException = null;
    }

    private function user(array $override = []): User
    {
        $user = User::create(array_merge([
            'nom' => 'Livreur Mission', 'email' => 'livreur-mission-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
        // Lot 2 : un livreur approuvé sans abonnement n'est plus éligible.
        if (($override['role'] ?? null) === User::ROLE_LIVREUR && ($override['statut_livreur'] ?? null) === 'approved') {
            $this->avecPlanLivreurActif($user);
        }

        return $user;
    }

    private function avecPlanLivreurActif(User $user): void
    {
        Abonnement::create([
            'utilisateur_id' => $user->id, 'formule' => Abonnement::FORMULE_LIVREUR,
            'montant_fcfa' => Abonnement::PRIX_LIVREUR, 'statut' => Abonnement::STATUT_ACTIVE,
            'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);
    }

    private function admin(): User
    {
        return $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-mission-'.uniqid().'@example.ci']);
    }

    private function fakeTransaction(?array $response = null, ?\Throwable $exception = null): void
    {
        $this->internal->transactions = $response === null ? [] : [self::TX => $response];
        $this->internal->transactionException = $exception;
    }

    public function test_transaction_eligible_cree_mission(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $this->admin()->createToken('test')->plainTextToken;
        $this->fakeTransaction(['escrow_status' => 'held', 'id' => self::TX]);

        $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => self::TX, 'livreur_id' => $livreur->id,
        ])->assertStatus(201)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE);

        $this->assertDatabaseHas('livraisons', [
            'transaction_ref' => self::TX, 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_PROPOSEE,
        ]);
    }

    public function test_transaction_inexistante_retourne_404(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $this->admin()->createToken('test')->plainTextToken;
        $this->fakeTransaction(null, new RuntimeException('Appel interne GET /internal/escrow/transactions/3333 échoué (404).'));

        $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => '3333', 'livreur_id' => $livreur->id,
        ])->assertStatus(404);
    }

    public function test_transaction_non_eligible_retourne_409(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $this->admin()->createToken('test')->plainTextToken;
        $this->fakeTransaction(['escrow_status' => 'released']);

        $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => '4444', 'livreur_id' => $livreur->id,
        ])->assertStatus(409);
    }

    public function test_escrow_indisponible_retourne_503(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $this->admin()->createToken('test')->plainTextToken;
        $this->fakeTransaction(null, new RuntimeException('Appel interne GET /internal/escrow/transactions/5555 échoué (503).'));

        $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => '5555', 'livreur_id' => $livreur->id,
        ])->assertStatus(503);
    }

    public function test_creation_mission_idempotente(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $this->admin()->createToken('test')->plainTextToken;
        $this->fakeTransaction(['escrow_status' => 'held']);

        $first = $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => self::TX, 'livreur_id' => $livreur->id,
        ])->assertStatus(201);
        $second = $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => self::TX, 'livreur_id' => $livreur->id,
        ])->assertStatus(201);

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_double_attribution_refusee(): void
    {
        $service = app(MissionLivreurService::class);
        $a = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $b = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $this->fakeTransaction(['escrow_status' => 'held']);

        $service->creer(self::TX, $a->id);
        $this->expectException(ConflictHttpException::class);
        $service->attribuer(self::TX, $b->id);
    }

    public function test_mission_du_livreur_proprietaire_et_refus_pour_autre_livreur(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $livreur->createToken('test')->plainTextToken;
        $this->fakeTransaction(['escrow_status' => 'held']);
        $mission = app(MissionLivreurService::class)->creer(self::TX, $livreur->id);

        $this->withToken($token)->getJson('/api/v1/livreur/missions/'.$mission->id)->assertStatus(200);
        $this->app['auth']->forgetGuards();
        $other = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'email' => 'livreur-mission-autre-'.uniqid().'@example.ci']);
        $this->withToken($other->createToken('test')->plainTextToken)->getJson('/api/v1/livreur/missions/'.$mission->id)->assertStatus(404);
    }

    public function test_refus_acces_particulier_vendeur_suspendu(): void
    {
        $this->withToken($this->user(['email' => 'part-mission-'.uniqid().'@example.ci'])->createToken('test')->plainTextToken)
            ->getJson('/api/v1/livreur/missions')->assertStatus(403);

        $this->withToken($this->user(['role' => User::ROLE_VENDEUR_PRO, 'email' => 'vend-mission-'.uniqid().'@example.ci'])->createToken('test')->plainTextToken)
            ->getJson('/api/v1/livreur/missions')->assertStatus(403);

        $this->withToken($this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'suspended', 'email' => 'susp-mission-'.uniqid().'@example.ci'])->createToken('test')->plainTextToken)
            ->getJson('/api/v1/livreur/missions')->assertStatus(403);
    }

    public function test_mission_expose_pas_pin_montant_coords(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $token = $livreur->createToken('test')->plainTextToken;
        $this->fakeTransaction(['escrow_status' => 'held']);
        $mission = app(MissionLivreurService::class)->creer(self::TX, $livreur->id);

        $response = $this->withToken($token)->getJson('/api/v1/livreur/missions/'.$mission->id);
        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertArrayNotHasKey('montant', $data);
        $this->assertArrayNotHasKey('pin_hash', $data);
        $this->assertArrayNotHasKey('acheteur_id', $data);
        $this->assertArrayNotHasKey('coordonnees', $data);
    }

    public function test_suspension_annule_missions_non_terminales(): void
    {
        $user = $this->user(['email' => 'susp-liv-mission-'.uniqid().'@example.ci']);
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-liv-mission-'.uniqid().'@example.ci']);
        $service = app(CandidatureLivreurService::class);
        $candidature = $service->create($user->id, ['zone' => 'Cocody']);
        $service->transition($candidature, \App\Enums\StatutCandidatureLivreur::APPROVED, null, $admin->id, \Illuminate\Http\Request::create('/', 'POST'));
        $this->avecPlanLivreurActif($user);

        $this->fakeTransaction(['escrow_status' => 'held']);
        app(MissionLivreurService::class)->creer(self::TX, $user->id);

        $mission = \App\Models\Livraison::where('livreur_id', $user->id)->first();
        $this->assertNotNull($mission);

        $service->transition($candidature->fresh(), \App\Enums\StatutCandidatureLivreur::SUSPENDED, 'Retard repetitionne', $admin->id, \Illuminate\Http\Request::create('/', 'POST'));

        $mission->refresh();
        $this->assertSame(Livraison::STATUT_ANNULEE, $mission->statut);
        $this->assertStringContainsString('Retard repetitionne', (string) $mission->motif_annulation);
    }

    public function test_mission_terminale_non_annulee(): void
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        $this->fakeTransaction(['escrow_status' => 'held']);
        app(MissionLivreurService::class)->creer(self::TX, $livreur->id);
        \App\Models\Livraison::where('livreur_id', $livreur->id)->update(['statut' => Livraison::STATUT_LIVREE]);

        $annulees = app(MissionLivreurService::class)->annulerMissions($livreur->id, 'Suspension');
        $mission = \App\Models\Livraison::where('livreur_id', $livreur->id)->first();

        $this->assertSame(0, $annulees);
        $this->assertSame(Livraison::STATUT_LIVREE, $mission->statut);
    }

    public function test_attribution_refusee_a_livreur_suspendu(): void
    {
        $service = app(MissionLivreurService::class);
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'suspended', 'email' => 'livreur-suspend-attrib-'.uniqid().'@example.ci']);
        $this->fakeTransaction(['escrow_status' => 'held']);

        $this->expectException(ConflictHttpException::class);
        $service->attribuer(self::TX, $livreur->id);

        $this->assertDatabaseMissing('livraisons', ['transaction_ref' => self::TX]);
    }

    public function test_suspension_annule_puis_attribution_refusee_pour_livreur_suspendu(): void
    {
        $user = $this->user(['email' => 'susp-attrib-'.uniqid().'@example.ci']);
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-attrib-'.uniqid().'@example.ci']);
        $candidatureService = app(CandidatureLivreurService::class);
        $missionsService = app(MissionLivreurService::class);
        $candidature = $candidatureService->create($user->id, ['zone' => 'Cocody']);
        $candidatureService->transition($candidature, \App\Enums\StatutCandidatureLivreur::APPROVED, null, $admin->id, \Illuminate\Http\Request::create('/', 'POST'));
        $candidatureService->transition($candidature->fresh(), \App\Enums\StatutCandidatureLivreur::SUSPENDED, 'Retard repetitionne', $admin->id, \Illuminate\Http\Request::create('/', 'POST'));

        $this->fakeTransaction(['escrow_status' => 'held']);
        // Lot 2 : creer() est gaté comme l'attribution — la mission préexistante
        // de ce scénario (livreur suspendu) est posée directement en base.
        Livraison::create(['transaction_ref' => self::TX, 'livreur_id' => $user->id, 'statut' => Livraison::STATUT_PROPOSEE]);
        $mission = \App\Models\Livraison::where('livreur_id', $user->id)->first();
        $this->assertNotNull($mission);
        $this->assertSame(Livraison::STATUT_PROPOSEE, $mission->fresh()->statut);

        // Suspension → annulation de la mission non terminale.
        $missionsService->annulerMissions($user->id, 'Retard repetitionne');
        $this->assertSame(Livraison::STATUT_ANNULEE, $mission->fresh()->statut);

        // Attribution pour ce livreur suspendu → refus (statut vérifié dans la transaction).
        $this->expectException(ConflictHttpException::class);
        $missionsService->attribuer(self::TX, $user->id);
    }
}
