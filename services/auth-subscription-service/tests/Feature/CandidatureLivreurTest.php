<?php

namespace Tests\Feature;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Jobs\SendEmailOtp;
use App\Models\CandidatureLivreur;
use App\Models\CandidatureLivreurHistorique;
use App\Models\User;
use App\Services\CandidatureLivreurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Étape 5 — candidatures livreur, transitions tracées et garde backend. */
class CandidatureLivreurTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['brevo.otp_pepper' => 'test-otp-pepper-etape-5']);
        Queue::fake();
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Livreur Test',
            'email' => 'livreur-test-'.uniqid().'@example.ci',
            'password' => bcrypt('password123'),
            'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function service(): CandidatureLivreurService
    {
        return app(CandidatureLivreurService::class);
    }

    public function test_inscription_livreur_cree_candidature_pending_sans_promouvoir_le_role(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'nom' => 'Candidat Test', 'email' => 'candidat-etape5@example.ci',
            'telephone' => '+2250700000099', 'password' => 'password123',
            'password_confirmation' => 'password123', 'ville' => 'Abidjan',
            'souhaite_livreur' => true, 'zone' => 'Yopougon',
        ])->assertStatus(200)->assertJsonPath('user.role', User::ROLE_PARTICULIER)
          ->assertJsonPath('user.statut_livreur', Statut::PENDING);

        $user = User::where('email', 'candidat-etape5@example.ci')->firstOrFail();
        $this->assertSame(User::ROLE_PARTICULIER, $user->role);
        $this->assertSame(Statut::PENDING, $user->statut_livreur);
        $this->assertNull($user->email_verified_at);

        $candidature = CandidatureLivreur::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(Statut::PENDING, $candidature->statut);
        $this->assertSame('Yopougon', $candidature->zone);
        Queue::assertPushed(SendEmailOtp::class, function (SendEmailOtp $job) use ($user) {
            return $job->email === $user->email && preg_match('/^\d{6}$/', $job->code) === 1;
        });
    }

    public function test_creation_de_candidature_est_idempotente(): void
    {
        $user = $this->user();
        $service = $this->service();

        $first = $service->create($user->id, ['zone' => 'Cocody']);
        $second = $service->create($user->id, ['zone' => 'Autre zone']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, CandidatureLivreur::where('user_id', $user->id)->count());
        $this->assertSame(1, CandidatureLivreurHistorique::where('candidature_id', $first->id)->count());
    }

    public function test_depot_de_candidature_via_api_conflit_si_pending_complete(): void
    {
        // Lot 2.2 : dépôt KYC complet obligatoire (multipart) ; une pending
        // déjà documentée bloque tout nouveau dépôt (422 propre).
        \Illuminate\Support\Facades\Storage::fake('local');
        $user = $this->user();
        $token = $user->createToken('test')->plainTextToken;
        $payload = [
            'ville' => 'Abidjan', 'zone' => 'Marcory',
            'commune_residence' => 'Marcory', 'zones_couvertes' => ['Marcory'],
            'vehicule_type' => 'velo',
            'piece_recto' => \Illuminate\Http\UploadedFile::fake()->create('r.pdf', 50, 'application/pdf'),
            'piece_verso' => \Illuminate\Http\UploadedFile::fake()->create('v.pdf', 50, 'application/pdf'),
            'photo' => \Illuminate\Http\UploadedFile::fake()->create('p.jpg', 50, 'image/jpeg'),
        ];

        $this->withToken($token)->post('/api/v1/livreur/candidature', $payload)->assertStatus(201);
        $this->withToken($token)->post('/api/v1/livreur/candidature', $payload)
            ->assertStatus(422)->assertJsonPath('code', 'candidature_active_existante');

        $this->assertSame(1, CandidatureLivreur::where('user_id', $user->id)->count());
    }

    public function test_approbation_promet_le_compte_et_ecrit_l_historique(): void
    {
        $user = $this->user();
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-etape5@example.ci']);
        $service = $this->service();
        $candidature = $service->create($user->id, ['zone' => 'Treichville']);

        $service->transition($candidature, Statut::APPROVED, null, $admin->id, Request::create('/', 'POST'));

        $user->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $user->role);
        $this->assertSame(Statut::APPROVED, $user->statut_livreur);
        $this->assertSame('actif', $user->statut);
        $this->assertSame(Statut::APPROVED, $candidature->fresh()->statut);
        $this->assertSame(2, CandidatureLivreurHistorique::where('candidature_id', $candidature->id)->count());
        $this->assertSame($admin->id, $candidature->fresh()->reviewed_by);
    }

    public function test_suspension_conserve_historique_motif_et_statut_global(): void
    {
        $user = $this->user();
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-suspend@example.ci']);
        $service = $this->service();
        $candidature = $service->create($user->id, ['zone' => 'Koumassi']);
        $service->transition($candidature, Statut::APPROVED, null, $admin->id, Request::create('/', 'POST'));

        $service->transition($candidature->fresh(), Statut::SUSPENDED, 'Retard repetitionne', $admin->id, Request::create('/', 'POST'));

        $user->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $user->role);
        $this->assertSame(Statut::SUSPENDED, $user->statut_livreur);
        $this->assertSame('actif', $user->statut);
        $fresh = $candidature->fresh();
        $this->assertSame(Statut::APPROVED, $fresh->statut_precedent);
        $this->assertSame('Retard repetitionne', $fresh->motif_annulation);

        $history = CandidatureLivreurHistorique::where('candidature_id', $candidature->id)
            ->where('statut_nouveau', Statut::SUSPENDED)->firstOrFail();
        $this->assertSame('Retard repetitionne', $history->motif);
        $this->assertSame('Retard repetitionne', $history->motif_annulation);
        $this->assertSame($admin->id, $history->admin_id);
        $this->assertNotNull($history->created_at);
    }

    public function test_reactivation_se_fait_sur_la_meme_ligne_sans_doublon(): void
    {
        $user = $this->user();
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-reactivation@example.ci']);
        $service = $this->service();
        $candidature = $service->create($user->id, ['zone' => 'Port-Bouet']);
        $service->transition($candidature, Statut::APPROVED, null, $admin->id, Request::create('/', 'POST'));
        $service->transition($candidature->fresh(), Statut::SUSPENDED, 'Suspension temporaire', $admin->id, Request::create('/', 'POST'));

        $service->transition($candidature->fresh(), Statut::APPROVED, null, $admin->id, Request::create('/', 'POST'));

        $this->assertSame($candidature->id, $candidature->fresh()->id);
        $this->assertSame(1, CandidatureLivreur::where('user_id', $user->id)->count());
        $this->assertSame(Statut::APPROVED, $user->fresh()->statut_livreur);
        $this->assertSame(User::ROLE_LIVREUR, $user->fresh()->role);
        $this->assertSame(4, CandidatureLivreurHistorique::where('candidature_id', $candidature->id)->count());
    }

    public function test_candidature_rejetee_est_terminale_et_une_nouvelle_candidature_est_possible(): void
    {
        $user = $this->user();
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-rejet@example.ci']);
        $service = $this->service();
        $candidature = $service->create($user->id, ['zone' => 'Bingerville']);
        $service->transition($candidature, Statut::REJECTED, 'Dossier incomplet', $admin->id, Request::create('/', 'POST'));

        $this->assertSame(Statut::REJECTED, $candidature->fresh()->statut);
        $this->assertSame('Dossier incomplet', $candidature->fresh()->motif_rejet);

        try {
            $service->transition($candidature->fresh(), Statut::APPROVED, null, $admin->id, Request::create('/', 'POST'));
            $this->fail('Une candidature rejetee ne doit pas etre promue.');
        } catch (ValidationException) {
            $this->assertSame(Statut::REJECTED, $candidature->fresh()->statut);
        }

        $new = $service->create($user->id, ['zone' => 'Abidjan Nord']);
        $this->assertNotSame($candidature->id, $new->id);
        $this->assertSame(Statut::PENDING, $new->statut);
        $this->assertSame(2, CandidatureLivreur::where('user_id', $user->id)->count());
        $this->assertSame(1, CandidatureLivreur::where('user_id', $user->id)
            ->whereIn('statut', Statut::ACTIFS)->count());
    }

    private function registerLivreurRoute(): void
    {
        $this->app['router']->get('/__test/livreur', fn () => response()->json(['ok' => true]))
            ->middleware(['auth:sanctum', 'livreur']);
    }

    public function test_middleware_livreur_refuse_sans_identite(): void
    {
        $this->registerLivreurRoute();
        $this->getJson('/__test/livreur')->assertStatus(401);
    }

    public function test_middleware_livreur_refuse_un_candidat_non_approuve(): void
    {
        $this->registerLivreurRoute();
        $pending = $this->user();
        $this->service()->create($pending->id, ['zone' => 'Attente']);
        $this->withToken($pending->createToken('test')->plainTextToken)->getJson('/__test/livreur')
            ->assertStatus(403);
    }

    public function test_middleware_livreur_accepte_un_compte_approuve(): void
    {
        $this->registerLivreurRoute();
        $approved = $this->user(['role' => User::ROLE_LIVREUR,
            'statut_livreur' => Statut::APPROVED, 'email' => 'approved-mw@example.ci']);
        $this->withToken($approved->createToken('test')->plainTextToken)->getJson('/__test/livreur')
            ->assertStatus(200)->assertJsonPath('ok', true);
    }

    public function test_liste_admin_refuse_un_particulier(): void
    {
        $user = $this->user();
        $this->service()->create($user->id, ['zone' => 'Anyama']);
        $this->withToken($user->createToken('test')->plainTextToken)
            ->getJson('/api/v1/admin/livreur/candidatures')->assertStatus(403);
    }

    public function test_liste_admin_est_paginee(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN, 'email' => 'admin-liste@example.ci']);
        $user = $this->user();
        $this->service()->create($user->id, ['zone' => 'Anyama']);
        $this->withToken($admin->createToken('test')->plainTextToken)
            ->getJson('/api/v1/admin/livreur/candidatures')->assertStatus(200)
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.current_page', 1);
    }

    public function test_user_resource_expose_statut_livreur_sans_exposer_de_secret(): void
    {
        $user = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => Statut::APPROVED]);

        $this->withToken($user->createToken('test')->plainTextToken)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.is_livreur', true)
            ->assertJsonPath('user.statut_livreur', Statut::APPROVED);
    }
}
