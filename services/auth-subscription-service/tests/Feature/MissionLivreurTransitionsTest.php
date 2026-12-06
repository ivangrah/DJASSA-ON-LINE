<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\Livraison;
use App\Models\User;
use App\Services\MissionLivreurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Machine d'états des missions de livraison : actions livreur (accepter, refuser,
 * démarrer, échec, reprise), propriété de la mission, idempotence, transitions
 * interdites, réattribution après refus et absence de tout accès escrow.
 */
class MissionLivreurTransitionsTest extends TestCase
{
    use RefreshDatabase;

    private const TX = '22222222-2222-2222-2222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        config(['brevo.otp_pepper' => 'test-otp-pepper-transitions']);
        $this->internal->transactions = [self::TX => ['escrow_status' => 'held', 'id' => self::TX]];
        $this->internal->transactionException = null;
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Livreur Transition', 'email' => 'livreur-transition-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function livreur(array $override = []): User
    {
        $livreur = $this->user(array_merge([
            'role' => User::ROLE_LIVREUR,
            'statut_livreur' => 'approved',
        ], $override));
        // Lot 2 : acceptation/démarrage exigent un abonnement livreur en cours.
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => Abonnement::FORMULE_LIVREUR,
            'montant_fcfa' => Abonnement::PRIX_LIVREUR, 'statut' => Abonnement::STATUT_ACTIVE,
            'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);

        return $livreur;
    }

    private function mission(User $livreur, string $statut = Livraison::STATUT_PROPOSEE, ?string $tx = null): Livraison
    {
        return Livraison::create([
            'transaction_ref' => $tx ?? (string) Str::uuid(),
            'livreur_id' => $livreur->id,
            'statut' => $statut,
        ]);
    }

    private function token(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    /** Appelle une action livreur avec l'identité donnée et vérifie code HTTP + statut éventuel. */
    private function action(User $livreur, Livraison $mission, string $action, int $attendu, ?string $statutAttendu = null, array $payload = [])
    {
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($this->token($livreur))
            ->postJson('/api/v1/livreur/missions/'.$mission->id.'/'.$action, $payload);
        $response->assertStatus($attendu);
        if ($statutAttendu !== null) {
            $response->assertJsonPath('data.statut', $statutAttendu);
        }

        return $response;
    }

    public function test_machine_etats_complete_acceptation_demarrage_echec_reprise(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'accept', 200, Livraison::STATUT_ACCEPTEE);
        $this->action($livreur, $mission, 'start', 200, Livraison::STATUT_EN_COURS);
        $this->action($livreur, $mission, 'echec', 200, Livraison::STATUT_ECHEC);
        $this->action($livreur, $mission, 'reprise', 200, Livraison::STATUT_EN_COURS);

        $this->assertSame(Livraison::STATUT_EN_COURS, $mission->fresh()->statut);
    }

    public function test_machine_etats_constantes_et_transitions_autorisees(): void
    {
        $this->assertSame([
            Livraison::STATUT_EN_ATTENTE => [Livraison::STATUT_PROPOSEE, Livraison::STATUT_ANNULEE],
            Livraison::STATUT_PROPOSEE => [Livraison::STATUT_ACCEPTEE, Livraison::STATUT_REFUSEE, Livraison::STATUT_ANNULEE],
            Livraison::STATUT_ACCEPTEE => [Livraison::STATUT_EN_COURS, Livraison::STATUT_ANNULEE],
            Livraison::STATUT_EN_COURS => [Livraison::STATUT_LIVREE, Livraison::STATUT_ECHEC],
            Livraison::STATUT_ECHEC => [Livraison::STATUT_EN_COURS, Livraison::STATUT_ANNULEE],
            Livraison::STATUT_LIVREE => [],
            Livraison::STATUT_REFUSEE => [],
            Livraison::STATUT_ANNULEE => [],
        ], Livraison::TRANSITIONS);

        $this->assertSame(
            [Livraison::STATUT_LIVREE, Livraison::STATUT_REFUSEE, Livraison::STATUT_ANNULEE],
            Livraison::TERMINALES
        );
        $this->assertContains(Livraison::STATUT_ECHEC, Livraison::ACTIVES);
    }

    public function test_acceptation_idempotente(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'accept', 200, Livraison::STATUT_ACCEPTEE);
        $this->action($livreur, $mission, 'accept', 200, Livraison::STATUT_ACCEPTEE);

        $this->assertSame(1, Livraison::whereKey($mission->id)->count());
    }

    public function test_refus_idempotent_puis_reattribution_admin_a_un_autre_livreur(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $a = $this->livreur();
        $b = $this->livreur();
        $mission = $this->mission($a, Livraison::STATUT_PROPOSEE, self::TX);

        $this->action($a, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE);
        $this->action($a, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE);

        // La mission refusée reste en historique et ne bloque plus la transaction.
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($this->token($admin))
            ->postJson('/api/v1/admin/livreur/missions', [
                'transaction_ref' => self::TX, 'livreur_id' => $b->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE)
            ->assertJsonPath('data.livreur_id', $b->id);

        $this->assertNotSame($mission->id, $response->json('data.id'));
        $this->assertSame(2, Livraison::where('transaction_ref', self::TX)->count());
        $this->assertSame(Livraison::STATUT_REFUSEE, $mission->fresh()->statut);
    }

    public function test_une_seule_mission_active_par_transaction_apres_reattribution(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $a = $this->livreur();
        $b = $this->livreur();
        $c = $this->livreur();
        $mission = $this->mission($a, Livraison::STATUT_PROPOSEE, self::TX);
        $this->action($a, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE);

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))
            ->postJson('/api/v1/admin/livreur/missions', ['transaction_ref' => self::TX, 'livreur_id' => $b->id])
            ->assertStatus(201);

        // Une deuxième mission active pour la même transaction est refusée.
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))
            ->postJson('/api/v1/admin/livreur/missions', ['transaction_ref' => self::TX, 'livreur_id' => $c->id])
            ->assertStatus(409);
    }

    public function test_refus_avec_motif_conserve_le_motif_et_reste_consultable(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE, ['motif' => 'Objet trop volumineux']);

        $this->assertSame('Objet trop volumineux', $mission->fresh()->motif_refus);
        $this->assertNull($mission->fresh()->motif_annulation);

        // L'ancienne mission refusée reste consultable par son livreur (historique conservé).
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($livreur))
            ->getJson('/api/v1/livreur/missions/'.$mission->id)
            ->assertStatus(200)
            ->assertJsonPath('data.statut', Livraison::STATUT_REFUSEE)
            ->assertJsonPath('data.motif_refus', 'Objet trop volumineux');
    }

    public function test_double_refus_idempotent_ne_remplace_pas_le_motif(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE, ['motif' => 'Premier motif']);
        $this->action($livreur, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE, ['motif' => 'Second motif']);

        $this->assertSame('Premier motif', $mission->fresh()->motif_refus);
        $this->assertSame(1, Livraison::whereKey($mission->id)->count());
    }

    public function test_refus_motif_trop_long_retourne_422(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'refuse', 422, null, ['motif' => str_repeat('a', 501)]);

        $this->assertSame(Livraison::STATUT_PROPOSEE, $mission->fresh()->statut);
        $this->assertNull($mission->fresh()->motif_refus);
    }

    public function test_refus_sans_motif_laisse_motif_refus_null(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE);

        $this->assertSame(Livraison::STATUT_REFUSEE, $mission->fresh()->statut);
        $this->assertNull($mission->fresh()->motif_refus);
    }

    public function test_refus_puis_aucune_reactivation_possible_seule_une_nouvelle_mission(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);
        $a = $this->livreur();
        $b = $this->livreur();
        $mission = $this->mission($a, Livraison::STATUT_PROPOSEE, self::TX);

        $this->action($a, $mission, 'refuse', 200, Livraison::STATUT_REFUSEE, ['motif' => 'Indisponible']);
        // Aucune transition depuis refusee vers en_cours (ou tout autre état actif).
        $this->action($a, $mission, 'start', 409);
        $this->action($a, $mission, 'accept', 409);

        // Seule une nouvelle attribution admin crée une mission proposee.
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))
            ->postJson('/api/v1/admin/livreur/missions', ['transaction_ref' => self::TX, 'livreur_id' => $b->id])
            ->assertStatus(201)
            ->assertJsonPath('data.statut', Livraison::STATUT_PROPOSEE);

        $this->assertSame(Livraison::STATUT_REFUSEE, $mission->fresh()->statut);
        $this->assertSame('Indisponible', $mission->fresh()->motif_refus);
    }

    public function test_mauvais_livreur_retourne_404_pour_chaque_action(): void
    {
        $proprietaire = $this->livreur();
        $autre = $this->livreur();
        $mission = $this->mission($proprietaire);

        foreach (['accept', 'refuse', 'start', 'echec', 'reprise'] as $action) {
            $this->action($autre, $mission, $action, 404);
        }

        $this->assertSame(Livraison::STATUT_PROPOSEE, $mission->fresh()->statut);
    }

    public function test_transitions_interdites_retournent_409(): void
    {
        $livreur = $this->livreur();

        // proposee : seules accept/refuse sont possibles.
        $proposee = $this->mission($livreur);
        $this->action($livreur, $proposee, 'start', 409);
        $this->action($livreur, $proposee, 'echec', 409);
        $this->action($livreur, $proposee, 'reprise', 409);

        // acceptee : pas d'échec ni de reprise.
        $acceptee = $this->mission($livreur, Livraison::STATUT_ACCEPTEE);
        $this->action($livreur, $acceptee, 'echec', 409);
        $this->action($livreur, $acceptee, 'reprise', 409);

        // en_cours : ni acceptation, ni refus, ni reprise directe.
        $enCours = $this->mission($livreur, Livraison::STATUT_EN_COURS);
        $this->action($livreur, $enCours, 'accept', 409);
        $this->action($livreur, $enCours, 'refuse', 409);
        $this->action($livreur, $enCours, 'reprise', 409);

        // echec : la reprise est la seule suite (hors annulation).
        $echec = $this->mission($livreur, Livraison::STATUT_ECHEC);
        $this->action($livreur, $echec, 'start', 409);
        $this->action($livreur, $echec, 'accept', 409);

        // refusee est terminale.
        $refusee = $this->mission($livreur, Livraison::STATUT_REFUSEE);
        $this->action($livreur, $refusee, 'accept', 409);
        $this->action($livreur, $refusee, 'start', 409);
    }

    public function test_missions_terminales_aucune_transition(): void
    {
        $livreur = $this->livreur();

        foreach ([Livraison::STATUT_LIVREE, Livraison::STATUT_ANNULEE] as $terminal) {
            $mission = $this->mission($livreur, $terminal);
            foreach (['accept', 'refuse', 'start', 'echec', 'reprise'] as $action) {
                $this->action($livreur, $mission, $action, 409);
            }
            $this->assertSame($terminal, $mission->fresh()->statut);
        }
    }

    public function test_reponse_action_minimale_sans_montant_pin_ni_coordonnees(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $response = $this->action($livreur, $mission, 'accept', 200);
        $data = $response->json('data');

        $this->assertSame(
            ['id', 'transaction_ref', 'livreur_id', 'statut', 'motif_annulation', 'motif_refus', 'created_at', 'updated_at'],
            array_keys($data)
        );
        foreach (['montant', 'pin', 'pin_hash', 'acheteur_id', 'coordonnees', 'adresse'] as $interdit) {
            $this->assertArrayNotHasKey($interdit, $data);
        }
    }

    public function test_actions_livreur_ne_sollicitent_jamais_escrow(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $this->action($livreur, $mission, 'accept', 200);
        $this->action($livreur, $mission, 'start', 200);
        $this->action($livreur, $mission, 'echec', 200);
        $this->action($livreur, $mission, 'reprise', 200);

        $this->assertSame([], $this->internal->calls);
    }

    public function test_suspension_annule_une_mission_en_echec_mais_pas_une_refusee(): void
    {
        $livreur = $this->livreur();
        $enEchec = $this->mission($livreur, Livraison::STATUT_ECHEC);
        $refusee = $this->mission($livreur, Livraison::STATUT_REFUSEE);

        $annulees = app(MissionLivreurService::class)->annulerMissions($livreur->id, 'Suspension');

        $this->assertSame(1, $annulees);
        $this->assertSame(Livraison::STATUT_ANNULEE, $enEchec->fresh()->statut);
        $this->assertSame(Livraison::STATUT_REFUSEE, $refusee->fresh()->statut);
    }

    public function test_livreur_suspendu_ou_non_livreur_retourne_403(): void
    {
        $livreur = $this->livreur();
        $mission = $this->mission($livreur);

        $livreur->update(['statut_livreur' => 'suspended']);
        $this->action($livreur, $mission, 'accept', 403);

        $particulier = $this->user();
        $this->action($particulier, $mission, 'accept', 403);
    }

    public function test_identifiant_non_uuid_retourne_404(): void
    {
        $livreur = $this->livreur();
        $this->app['auth']->forgetGuards();

        $this->withToken($this->token($livreur))
            ->postJson('/api/v1/livreur/missions/pas-un-uuid/accept')
            ->assertStatus(404);
    }
}
