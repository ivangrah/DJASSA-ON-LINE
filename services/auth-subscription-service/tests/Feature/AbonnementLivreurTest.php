<?php

namespace Tests\Feature;

use App\Console\Commands\ConsumeAuthEvents;
use App\Models\Abonnement;
use App\Models\Livraison;
use App\Models\User;
use App\Services\MissionLivreurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * Lot 2 — abonnement livreur PAYANT (5 000 FCFA après approbation admin).
 * Décision D-L1 : candidature → approbation → paiement → livreur éligible.
 */
class AbonnementLivreurTest extends TestCase
{
    use RefreshDatabase;

    private const TX = '77777777-7777-4777-8777-777777777777';

    protected function setUp(): void
    {
        parent::setUp();
        $this->internal->transactions = [self::TX => ['escrow_status' => 'held', 'id' => self::TX]];
        $this->internal->transactionException = null;
        $this->internal->checkoutException = null;
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Aya Livreur', 'email' => 'abo-liv-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function approvedLivreur(array $override = []): User
    {
        return $this->user(array_merge([
            'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved', 'plan_abonnement' => null,
        ], $override));
    }

    private function token(User $u): string
    {
        return $u->createToken('test')->plainTextToken;
    }

    private function abonnementLivreur(User $u, array $override = []): Abonnement
    {
        return Abonnement::create(array_merge([
            'utilisateur_id' => $u->id, 'formule' => Abonnement::FORMULE_LIVREUR ?? 'livreur',
            'montant_fcfa' => 5000, 'statut' => Abonnement::STATUT_ACTIVE,
            'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDays(5), 'fin_at' => now()->addDays(25),
        ], $override));
    }

    private function activerViaEvent(Abonnement $abo, array $extra = []): void
    {
        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', array_merge([
            'type' => 'abonnement', 'reference' => $abo->reference,
            'formule' => $abo->formule, 'montant_fcfa' => 5000, 'devise' => 'XOF',
        ], $extra));
    }

    // ---------- Upgrade livreur : gates ----------

    public function test_upgrade_livreur_refuse_sans_approbation(): void
    {
        $particulier = $this->user(['statut_livreur' => 'pending']);
        $this->withToken($this->token($particulier))
            ->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])
            ->assertStatus(422)->assertJsonPath('code', 'livreur_non_approuve');

        $this->assertSame(0, Abonnement::where('utilisateur_id', $particulier->id)->count());
        $this->assertSame([], $this->internal->checkouts);
    }

    public function test_upgrade_livreur_refuse_livreur_suspendu(): void
    {
        $suspendu = $this->approvedLivreur(['statut_livreur' => 'suspended']);
        $this->withToken($this->token($suspendu))
            ->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])
            ->assertStatus(422)->assertJsonPath('code', 'livreur_non_approuve');
    }

    public function test_upgrade_livreur_approuve_cree_intention_pending_5000(): void
    {
        $livreur = $this->approvedLivreur();
        $r = $this->withToken($this->token($livreur))
            ->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])
            ->assertStatus(200);

        $r->assertJsonPath('abonnement.formule', 'livreur')
            ->assertJsonPath('abonnement.montant_fcfa', '5000.00')
            ->assertJsonPath('abonnement.statut', 'pending');
        $this->assertStringStartsWith('DJASSA-LIV-', (string) $r->json('reference'));
        $this->assertSame([[
            'user_id' => $livreur->id, 'reference' => $r->json('reference'), 'montant' => 5000.0,
        ]], $this->internal->checkouts);
        $this->assertNotNull(Abonnement::first()->geniuspay_ref);
        // Avant paiement : toujours inéligible.
        $this->assertFalse($livreur->fresh()->hasActiveLivreurPlan());
    }

    public function test_double_upgrade_livreur_reutilise_la_meme_intention_pending(): void
    {
        $livreur = $this->approvedLivreur();
        $token = $this->token($livreur);
        $first = $this->withToken($token)->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])->assertStatus(200);
        $this->app['auth']->forgetGuards();
        $second = $this->withToken($token)->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])->assertStatus(200);

        $this->assertSame($first->json('reference'), $second->json('reference'));
        $this->assertSame(1, Abonnement::where('utilisateur_id', $livreur->id)
            ->where('statut', Abonnement::STATUT_PENDING)->count());
    }

    public function test_upgrade_livreur_deja_actif_refuse(): void
    {
        $livreur = $this->approvedLivreur();
        $this->abonnementLivreur($livreur);
        $this->withToken($this->token($livreur))
            ->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])
            ->assertStatus(422)->assertJsonPath('code', 'abonnement_livreur_deja_actif');
        $this->assertSame([], $this->internal->checkouts);
    }

    // ---------- Activation payment.succeeded ----------

    public function test_activation_livreur_eloigne_role_plan_et_rend_eligible(): void
    {
        $livreur = $this->approvedLivreur(['plan_abonnement' => 'gratuit']);
        $abo = Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => Abonnement::STATUT_PENDING, 'reference' => 'DJASSA-LIV-ACTIVATION1',
        ]);

        $this->activerViaEvent($abo);

        $abo->refresh();
        $this->assertSame(Abonnement::STATUT_ACTIVE, $abo->statut);
        $this->assertNotNull($abo->fin_at);
        $this->assertTrue($abo->fin_at->isFuture());
        $this->assertNull($abo->cancelled_at);
        $livreur->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $livreur->role);
        $this->assertSame('gratuit', $livreur->plan_abonnement);
        $this->assertSame('approved', $livreur->statut_livreur);
        $this->assertNull($livreur->abonnement_actif_jusqu_au);
        $this->assertTrue($livreur->hasActiveLivreurPlan());
    }

    public function test_activation_livreur_idempotente(): void
    {
        $livreur = $this->approvedLivreur();
        $abo = Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => Abonnement::STATUT_PENDING, 'reference' => 'DJASSA-LIV-IDEM00001',
        ]);
        $this->activerViaEvent($abo);
        $fin1 = $abo->fresh()->fin_at->toIso8601String();
        $this->activerViaEvent($abo);
        $this->assertSame($fin1, $abo->fresh()->fin_at->toIso8601String());
    }

    public function test_activation_livreur_empile_sur_la_fin_active(): void
    {
        $livreur = $this->approvedLivreur();
        $finActuelle = now()->addDays(10);
        $this->abonnementLivreur($livreur, ['fin_at' => $finActuelle]);
        $pending = Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => Abonnement::STATUT_PENDING, 'reference' => 'DJASSA-LIV-EMPIL0001',
        ]);

        $this->activerViaEvent($pending);

        $pending->refresh();
        // PostgreSQL timestamptz tronque les microsecondes : comparaison à la seconde.
        $this->assertTrue($pending->debut_at->copy()->startOfSecond()->equalTo($finActuelle->copy()->startOfSecond()), 'debut = fin de la période active');
        $this->assertTrue($pending->fin_at->copy()->startOfSecond()->equalTo($finActuelle->copy()->addMonth()->startOfSecond()));
    }

    // ---------- Expiration : inéligible, clôture possible ----------

    public function test_plan_expire_rend_ineligible_mais_cloture_possible(): void
    {
        $livreur = $this->approvedLivreur();
        $this->abonnementLivreur($livreur, [
            'debut_at' => now()->subMonths(2), 'fin_at' => now()->subDay(),
        ]);
        $this->assertFalse($livreur->fresh()->hasActiveLivreurPlan());
        // L'expiration n'efface pas l'approbation.
        $this->assertSame('approved', $livreur->fresh()->statut_livreur);

        $service = app(MissionLivreurService::class);

        // Attribution admin refusée.
        try {
            $service->attribuer(self::TX, $livreur->id);
            $this->fail('Attribution sans plan actif doit être refusée.');
        } catch (ConflictHttpException) {
        }
        $this->assertDatabaseMissing('livraisons', ['transaction_ref' => self::TX]);

        // Acceptation et démarrage refusés.
        $proposee = Livraison::create(['transaction_ref' => (string) Str::uuid(), 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_PROPOSEE]);
        try {
            $service->accepter($proposee->id, $livreur->id);
            $this->fail('Acceptation sans plan actif doit être refusée.');
        } catch (ConflictHttpException) {
        }
        $acceptee = Livraison::create(['transaction_ref' => (string) Str::uuid(), 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_ACCEPTEE]);
        try {
            $service->demarrer($acceptee->id, $livreur->id);
            $this->fail('Démarrage sans plan actif doit être refusé.');
        } catch (ConflictHttpException) {
        }

        // Clôture d'une mission en cours : jamais bloquée par l'expiration.
        $enCours = Livraison::create(['transaction_ref' => (string) Str::uuid(), 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_EN_COURS]);
        $livree = $service->transition($enCours->id, Livraison::STATUT_LIVREE);
        $this->assertSame(Livraison::STATUT_LIVREE, $livree->statut);
    }

    public function test_echec_mission_en_cours_possible_malgre_expiration(): void
    {
        $livreur = $this->approvedLivreur();
        $this->abonnementLivreur($livreur, ['debut_at' => now()->subMonths(2), 'fin_at' => now()->subDay()]);
        $enCours = Livraison::create(['transaction_ref' => (string) Str::uuid(), 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_EN_COURS]);

        $mission = app(MissionLivreurService::class)->signalerEchec($enCours->id, $livreur->id);
        $this->assertSame(Livraison::STATUT_ECHEC, $mission->statut);
    }

    // ---------- Cancel livreur ----------

    public function test_cancel_livreur_eligible_jusqua_fin_et_renouvellement_refuse(): void
    {
        $livreur = $this->approvedLivreur(['plan_abonnement' => 'gratuit']);
        $abo = $this->abonnementLivreur($livreur);
        $fin = $abo->fin_at->copy();

        $this->withToken($this->token($livreur))
            ->postJson('/api/v1/abonnements/cancel', ['formule' => 'livreur'])
            ->assertStatus(200);

        $abo->refresh();
        $this->assertSame(Abonnement::STATUT_CANCELLED, $abo->statut);
        $this->assertNotNull($abo->cancelled_at);
        $this->assertTrue($abo->fin_at->equalTo($fin));
        $livreur->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $livreur->role);
        $this->assertSame('gratuit', $livreur->plan_abonnement);
        $this->assertSame('approved', $livreur->statut_livreur);
        // Mois payé : toujours éligible jusqu'à fin_at.
        $this->assertTrue($livreur->hasActiveLivreurPlan());

        // Renouvellement refusé pendant la période résiliée.
        $this->withToken($this->token($livreur))
            ->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])
            ->assertStatus(422)->assertJsonPath('code', 'abonnement_livreur_resilie');

        // Après fin_at : le paiement du mois suivant réactive le parcours.
        $abo->update(['fin_at' => now()->subDay()]);
        $this->assertFalse($livreur->fresh()->hasActiveLivreurPlan());
        $this->withToken($this->token($livreur))
            ->postJson('/api/v1/abonnements/upgrade', ['formule' => 'livreur'])
            ->assertStatus(200);
    }

    // ---------- needs_plan / select-plan / me ----------

    public function test_needs_plan_livreur_sans_plan_puis_avec_plan(): void
    {
        $livreur = $this->approvedLivreur();
        $token = $this->token($livreur);
        $this->withToken($token)->getJson('/api/v1/abonnements/me')
            ->assertStatus(200)->assertJsonPath('needs_plan', true)
            ->assertJsonPath('has_active_livreur_plan', false);
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertStatus(200)->assertJsonPath('user.needs_plan', true);

        $this->abonnementLivreur($livreur);
        $this->withToken($token)->getJson('/api/v1/abonnements/me')
            ->assertStatus(200)->assertJsonPath('needs_plan', false)
            ->assertJsonPath('has_active_livreur_plan', true);
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertStatus(200)->assertJsonPath('user.needs_plan', false);
    }

    public function test_select_plan_livreur_approuve_pointe_vers_paiement_livreur(): void
    {
        $livreur = $this->approvedLivreur();
        $this->withToken($this->token($livreur))
            ->postJson('/api/v1/auth/select-plan', ['plan' => 'pro'])
            ->assertStatus(422)->assertJsonPath('code', 'abonnement_livreur_requis');

        $livreur->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $livreur->role);
        $this->assertNull($livreur->plan_abonnement);
        $this->assertSame(0, Abonnement::where('utilisateur_id', $livreur->id)->count());
    }

    public function test_me_expose_les_deux_formules_sans_retirer_les_champs_existants(): void
    {
        $livreur = $this->approvedLivreur(['plan_abonnement' => 'pro']);
        $pro = Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'pro', 'montant_fcfa' => 5000,
            'statut' => Abonnement::STATUT_ACTIVE, 'reference' => 'DJASSA-PRO-ME000001',
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);
        $liv = $this->abonnementLivreur($livreur, ['statut' => Abonnement::STATUT_CANCELLED, 'cancelled_at' => now()]);

        $r = $this->withToken($this->token($livreur))->getJson('/api/v1/abonnements/me')->assertStatus(200);
        $r->assertJsonPath('plan', 'pro')
            ->assertJsonPath('abonnement.id', $pro->id)
            ->assertJsonPath('abonnement_pro.id', $pro->id)
            ->assertJsonPath('abonnement_livreur.id', $liv->id)
            ->assertJsonPath('abonnements.pro.statut', 'active')
            ->assertJsonPath('abonnements.livreur.statut', 'cancelled')
            ->assertJsonPath('has_active_pro_plan', false); // plan users non synchronisé dans ce fixture
        $this->assertNotNull($r->json('abonnements.livreur.cancelled_at'));
        $this->assertNotNull($r->json('abonnement_livreur.fin_at'));
    }

    public function test_formules_index_inclut_livreur(): void
    {
        $user = $this->user();
        $this->withToken($this->token($user))->getJson('/api/v1/abonnements/formules')
            ->assertStatus(200)
            ->assertJsonPath('formules.2.formule', 'livreur')
            ->assertJsonPath('formules.2.prix_fcfa', '5000');
    }

    // ---------- Non-régression pro ----------

    public function test_upgrade_pro_par_defaut_inchange(): void
    {
        $user = $this->user(['plan_abonnement' => 'gratuit']);
        $r = $this->withToken($this->token($user))
            ->postJson('/api/v1/abonnements/upgrade', [])
            ->assertStatus(200);
        $r->assertJsonPath('abonnement.formule', 'pro');
        $this->assertStringStartsWith('DJASSA-PRO-', (string) $r->json('reference'));

        $abo = Abonnement::first();
        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', ['type' => 'abonnement', 'reference' => $abo->reference]);
        $this->assertSame(User::ROLE_VENDEUR_PRO, $user->fresh()->role);
    }

    public function test_cancel_pro_par_defaut_ne_touche_pas_livreur(): void
    {
        $livreur = $this->approvedLivreur(['plan_abonnement' => 'pro', 'abonnement_actif_jusqu_au' => now()->addMonth()]);
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'pro', 'montant_fcfa' => 5000,
            'statut' => Abonnement::STATUT_ACTIVE, 'reference' => 'DJASSA-PRO-CANCEL01',
            'fin_at' => now()->addMonth(),
        ]);
        $liv = $this->abonnementLivreur($livreur);

        $this->withToken($this->token($livreur))->postJson('/api/v1/abonnements/cancel')->assertStatus(200);

        $this->assertSame(Abonnement::STATUT_CANCELLED, Abonnement::where('reference', 'DJASSA-PRO-CANCEL01')->first()->statut);
        $this->assertNotNull(Abonnement::where('reference', 'DJASSA-PRO-CANCEL01')->first()->cancelled_at);
        $this->assertSame(Abonnement::STATUT_ACTIVE, $liv->fresh()->statut);
        $this->assertTrue($livreur->fresh()->hasActiveLivreurPlan());
        $livreur->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $livreur->role); // cancel pro ne dégrade jamais un livreur
        $this->assertSame('gratuit', $livreur->plan_abonnement);
    }
}
