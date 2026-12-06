<?php

namespace Tests\Feature;

use App\Console\Commands\ConsumeAuthEvents;
use App\Models\Abonnement;
use App\Models\CandidatureLivreur;
use App\Models\Livraison;
use App\Models\LivreurTarif;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Attribution automatique des missions (décision 2026-12-06) + supervision admin.
 * Contrainte schéma signalée : livraisons.livreur_id NOT NULL, pas de statut
 * « en_attente », pas de commune_enlevement — l'attente = absence de ligne
 * active pour la transaction (re-déclenchée par les événements), jamais un
 * assigné hors zone.
 */
class AttributionAutomatiqueTest extends TestCase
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
            'nom' => 'Livreur Auto', 'email' => 'auto-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function admin(): User
    {
        return $this->user(['role' => User::ROLE_ADMIN, 'nom' => 'Admin Auto']);
    }

    private function token(User $u): string
    {
        return $u->createToken('test')->plainTextToken;
    }

    private function tx(): string
    {
        $ref = (string) Str::uuid();
        $this->internal->transactions[$ref] = ['escrow_status' => 'held', 'id' => $ref];

        return $ref;
    }

    /** Livreur complet : candidature (zones/résidence, ancienneté réglable), plan, tarifs. */
    private function livreurEligible(array $opts = []): User
    {
        $livreur = $this->user([
            'role' => User::ROLE_LIVREUR,
            'statut_livreur' => $opts['statut_livreur'] ?? 'approved',
            'nom' => $opts['nom'] ?? 'Livreur Auto',
        ]);
        $candidature = CandidatureLivreur::create([
            'user_id' => $livreur->id,
            'statut' => $opts['candidature_statut'] ?? 'approved',
            'ville' => 'Abidjan', 'zone' => 'Zone test',
            'commune_residence' => $opts['residence'] ?? 'Yopougon',
            'zones_couvertes' => $opts['zones'] ?? ['Yopougon', 'Plateau'],
        ]);
        // created_at hors fillable : l'ancienneté réglable est posée directement
        // ( timestamps Eloquent tronqués à la seconde → fixture non déterministe sinon).
        DB::table('candidatures_livreur')->where('id', $candidature->id)
            ->update(['created_at' => $opts['candidature_created_at'] ?? now()->subDays(30)]);
        if ($opts['plan'] ?? true) {
            Abonnement::create([
                'utilisateur_id' => $livreur->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
                'statut' => 'active', 'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
                'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
            ]);
        }
        foreach ($opts['tarifs'] ?? [] as $commune => $montant) {
            LivreurTarif::create(['livreur_id' => $livreur->id, 'commune' => $commune, 'montant_fcfa' => $montant]);
        }

        return $livreur;
    }

    private function refuserEnBase(string $txRef, User $livreur): Livraison
    {
        return Livraison::create([
            'transaction_ref' => $txRef, 'livreur_id' => $livreur->id,
            'statut' => Livraison::STATUT_REFUSEE, 'commune_destination' => 'Koumassi',
        ]);
    }

    // ---------- Création auto ----------

    public function test_creation_auto_residence_avant_zone_avec_snapshot_et_audit(): void
    {
        $admin = $this->admin();
        $zone = $this->livreurEligible(['residence' => 'Abobo', 'zones' => ['Yopougon'], 'tarifs' => ['Plateau' => 1800]]);
        $residence = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Abobo'], 'tarifs' => ['Plateau' => 2500]]);
        $tx = $this->tx();

        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => $tx,
            'commune_enlevement' => 'Yopougon', 'commune_destination' => 'Plateau',
        ])->assertStatus(201)->assertJsonPath('data.livreur_id', $residence->id)
            ->assertJsonPath('data.mode_attribution', 'automatique');

        $mission = Livraison::where('transaction_ref', $tx)->firstOrFail();
        $this->assertSame('2500.00', (string) $mission->tarif_snapshot_fcfa);
        $this->assertDatabaseHas('audit_logs', ['action' => 'mission.auto_assignee']);
    }

    public function test_creation_auto_departage_equite_puis_anciennete(): void
    {
        $admin = $this->admin();
        // Même tier (zone enlèvement) : A a déjà une mission active → B gagne.
        $a = $this->livreurEligible(['residence' => 'Abobo', 'zones' => ['Yopougon'], 'candidature_created_at' => now()->subDays(60)]);
        $b = $this->livreurEligible(['residence' => 'Abobo', 'zones' => ['Yopougon'], 'candidature_created_at' => now()->subDays(10)]);
        Livraison::create(['transaction_ref' => $this->tx(), 'livreur_id' => $a->id, 'statut' => Livraison::STATUT_PROPOSEE]);

        $tx1 = $this->tx();
        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => $tx1, 'commune_enlevement' => 'Yopougon',
        ])->assertStatus(201)->assertJsonPath('data.livreur_id', $b->id);

        // À charge égale (B a maintenant 1 mission, A aussi 1), la plus ancienne candidature gagne.
        $tx2 = $this->tx();
        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => $tx2, 'commune_enlevement' => 'Yopougon',
        ])->assertStatus(201)->assertJsonPath('data.livreur_id', $a->id);
    }

    public function test_creation_auto_aucun_eligible_attente_persistee(): void
    {
        $admin = $this->admin();
        $this->livreurEligible(['residence' => 'Koumassi', 'zones' => ['Koumassi']]);
        $tx = $this->tx();

        $r = $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => $tx, 'commune_enlevement' => 'Yopougon', 'commune_destination' => 'Plateau',
        ])->assertStatus(202)->assertJsonPath('data.statut', 'en_attente')
            ->assertJsonPath('data.livreur_id', null)
            ->assertJsonPath('data.mode_attribution', 'automatique');

        $ligne = Livraison::where('transaction_ref', $tx)->firstOrFail();
        $this->assertSame($r->json('data.id'), $ligne->id);
        $this->assertSame(Livraison::STATUT_EN_ATTENTE, $ligne->statut);
        $this->assertNull($ligne->livreur_id);
        $this->assertSame('Yopougon', $ligne->commune_enlevement);
        $this->assertSame('Plateau', $ligne->commune_destination);
        $this->assertSame([], $ligne->livreurs_exclus);
    }

    public function test_double_creation_auto_meme_transaction_sans_doublon_ni_500(): void
    {
        $admin = $this->admin();
        $tx = $this->tx();
        $payload = ['transaction_ref' => $tx, 'commune_enlevement' => 'Yopougon'];
        $token = $this->token($admin);

        $first = $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', $payload)->assertStatus(202);
        $second = $this->withToken($token)->postJson('/api/v1/admin/livreur/missions', $payload)->assertStatus(202);

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Livraison::where('transaction_ref', $tx)->count());
    }

    public function test_activation_plan_assigne_la_meme_ligne_en_attente(): void
    {
        $admin = $this->admin();
        $candidat = $this->livreurEligible([
            'residence' => 'Abobo', 'zones' => ['Koumassi'], 'plan' => false, 'tarifs' => ['Koumassi' => 1100],
        ]);
        $tx = $this->tx();
        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => $tx, 'commune_enlevement' => 'Yopougon', 'commune_destination' => 'Koumassi',
        ])->assertStatus(202);
        $attente = Livraison::where('transaction_ref', $tx)->firstOrFail();
        $this->assertSame(Livraison::STATUT_EN_ATTENTE, $attente->statut);

        $abo = Abonnement::create([
            'utilisateur_id' => $candidat->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => 'pending', 'reference' => 'DJASSA-LIV-TRIGGER02',
        ]);
        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', [
            'type' => 'abonnement', 'reference' => $abo->reference, 'formule' => 'livreur',
        ]);

        $ligne = Livraison::where('transaction_ref', $tx)->firstOrFail();
        $this->assertSame($attente->id, $ligne->id, 'Même ligne : en_attente → proposee, zéro doublon.');
        $this->assertSame(Livraison::STATUT_PROPOSEE, $ligne->statut);
        $this->assertSame($candidat->id, $ligne->livreur_id);
        $this->assertSame(1, Livraison::where('transaction_ref', $tx)->count());
    }

    public function test_refus_sans_suivant_cree_en_attente_avec_exclusions_puis_deblocage(): void
    {
        $a = $this->livreurEligible([
            'residence' => 'Yopougon', 'zones' => ['Yopougon', 'Koumassi'], 'tarifs' => ['Koumassi' => 1000],
        ]);
        $b = $this->livreurEligible(['residence' => 'Abobo', 'zones' => ['Koumassi']]); // pas encore de tarif Koumassi
        $tx = $this->tx();
        $mission = Livraison::create([
            'transaction_ref' => $tx, 'livreur_id' => $a->id,
            'statut' => Livraison::STATUT_PROPOSEE, 'commune_enlevement' => 'Yopougon',
            'commune_destination' => 'Koumassi', 'tarif_snapshot_fcfa' => 1000,
        ]);

        $this->withToken($this->token($a))->postJson('/api/v1/livreur/missions/'.$mission->id.'/refuse', [])
            ->assertStatus(200);

        $attente = Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_EN_ATTENTE)->first();
        $this->assertNotNull($attente, 'Sans suivant éligible, une ligne en_attente doit être créée.');
        $this->assertSame('Yopougon', $attente->commune_enlevement);
        $this->assertSame('Koumassi', $attente->commune_destination);
        $this->assertContains($a->id, $attente->livreurs_exclus);

        // B publie son tarif → déclencheur PUT : la même ligne passe à B, jamais à A.
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($b))->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Koumassi', 'montant_fcfa' => 1250],
        ]])->assertStatus(200);

        $attente->refresh();
        $this->assertSame($attente->id, $attente->fresh()->id);
        $this->assertSame(Livraison::STATUT_PROPOSEE, $attente->statut);
        $this->assertSame($b->id, $attente->livreur_id);
        $this->assertSame(2, Livraison::where('transaction_ref', $tx)->count());
    }

    public function test_liste_admin_expose_en_attente_et_override_refuse_en_attente(): void
    {
        $admin = $this->admin();
        $livreur = $this->livreurEligible();
        $attente = Livraison::create([
            'transaction_ref' => $this->tx(), 'livreur_id' => null,
            'statut' => Livraison::STATUT_EN_ATTENTE,
            'commune_enlevement' => 'Yopougon', 'commune_destination' => 'Plateau',
            'livreurs_exclus' => [],
        ]);

        $this->withToken($this->token($admin))->getJson('/api/v1/admin/livreur/missions?statut=en_attente')
            ->assertStatus(200)->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $attente->id)
            ->assertJsonPath('data.0.livreur_id', null)
            ->assertJsonPath('data.0.livreur_prenom', null)
            ->assertJsonPath('data.0.commune_enlevement', 'Yopougon');

        // Override sur une ligne en_attente : le moteur assigne, pas l'override → 409.
        $this->withToken($this->token($admin))->postJson(
            '/api/v1/admin/livreur/missions/'.$attente->id.'/assigner', ['livreur_id' => $livreur->id]
        )->assertStatus(409);
        $this->assertSame(Livraison::STATUT_EN_ATTENTE, $attente->fresh()->statut);
    }

    public function test_creation_auto_tarif_destination_manquant_non_eligible(): void
    {
        $admin = $this->admin();
        $sansTarif = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Yopougon']]);
        $avecTarif = $this->livreurEligible(['residence' => 'Abobo', 'zones' => ['Yopougon'], 'tarifs' => ['Plateau' => 1500]]);
        $tx = $this->tx();

        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => $tx, 'commune_enlevement' => 'Yopougon', 'commune_destination' => 'Plateau',
        ])->assertStatus(201)->assertJsonPath('data.livreur_id', $avecTarif->id);
        $this->assertNotSame($sansTarif->id, Livraison::where('transaction_ref', $tx)->value('livreur_id'));
    }

    // ---------- Refus → réassignation ----------

    public function test_refus_reassigne_suivant_et_exclut_refuseurs(): void
    {
        $admin = $this->admin();
        $a = $this->livreurEligible([
            'residence' => 'Yopougon', 'zones' => ['Yopougon', 'Koumassi'],
            'candidature_created_at' => now()->subDays(60), 'tarifs' => ['Koumassi' => 1000],
        ]);
        $b = $this->livreurEligible([
            'residence' => 'Abobo', 'zones' => ['Koumassi'],
            'candidature_created_at' => now()->subDays(5), 'tarifs' => ['Koumassi' => 1200],
        ]);
        $tx = $this->tx();
        $mission = Livraison::create([
            'transaction_ref' => $tx, 'livreur_id' => $a->id,
            'statut' => Livraison::STATUT_PROPOSEE, 'commune_destination' => 'Koumassi',
            'tarif_snapshot_fcfa' => 1000,
        ]);

        $this->withToken($this->token($a))->postJson('/api/v1/livreur/missions/'.$mission->id.'/refuse', ['motif' => 'Trop loin'])
            ->assertStatus(200)->assertJsonPath('data.statut', Livraison::STATUT_REFUSEE);

        $successeur = Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_PROPOSEE)->first();
        $this->assertNotNull($successeur, 'Le suivant éligible doit être assigné après refus.');
        $this->assertSame($b->id, $successeur->livreur_id);
        $this->assertSame('1200.00', (string) $successeur->tarif_snapshot_fcfa);

        // B refuse à son tour : A (refuseur) n'est jamais re-proposé → ligne en_attente, exclus [A, B].
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($b))->postJson('/api/v1/livreur/missions/'.$successeur->id.'/refuse', [])
            ->assertStatus(200);
        $attente = Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_EN_ATTENTE)->first();
        $this->assertNotNull($attente);
        $this->assertNull($attente->livreur_id);
        $this->assertContains($a->id, $attente->livreurs_exclus);
        $this->assertContains($b->id, $attente->livreurs_exclus);
        $this->assertSame(0, Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_PROPOSEE)->count());
        $this->assertSame(3, Livraison::where('transaction_ref', $tx)->count());
    }

    // ---------- Déclencheurs : activation plan, PUT tarif, approbation ----------

    public function test_activation_plan_assigne_mission_en_attente(): void
    {
        $refuseur = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Koumassi'], 'tarifs' => ['Koumassi' => 900]]);
        $candidat = $this->livreurEligible([
            'residence' => 'Abobo', 'zones' => ['Koumassi'], 'plan' => false, 'tarifs' => ['Koumassi' => 1100],
        ]);
        $tx = $this->tx();
        $this->refuserEnBase($tx, $refuseur);

        $abo = Abonnement::create([
            'utilisateur_id' => $candidat->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => 'pending', 'reference' => 'DJASSA-LIV-TRIGGER01',
        ]);
        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', [
            'type' => 'abonnement', 'reference' => $abo->reference, 'formule' => 'livreur',
        ]);

        $mission = Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_PROPOSEE)->first();
        $this->assertNotNull($mission);
        $this->assertSame($candidat->id, $mission->livreur_id);
    }

    public function test_put_tarif_debloque_mission_en_attente(): void
    {
        $refuseur = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Koumassi'], 'tarifs' => ['Koumassi' => 900]]);
        $candidat = $this->livreurEligible(['residence' => 'Abobo', 'zones' => ['Koumassi']]); // pas de tarif Koumassi
        $tx = $this->tx();
        $this->refuserEnBase($tx, $refuseur);
        $this->assertSame(0, Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_PROPOSEE)->count());

        $this->withToken($this->token($candidat))->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Koumassi', 'montant_fcfa' => 1300],
        ]])->assertStatus(200);

        $mission = Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_PROPOSEE)->first();
        $this->assertNotNull($mission, 'Le PUT du tarif manquant doit débloquer l\'assignation.');
        $this->assertSame($candidat->id, $mission->livreur_id);
        $this->assertSame('1300.00', (string) $mission->tarif_snapshot_fcfa);
    }

    public function test_approbation_debloque_mission_en_attente(): void
    {
        $admin = $this->admin();
        $refuseur = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Koumassi'], 'tarifs' => ['Koumassi' => 900]]);
        $candidat = $this->livreurEligible([
            'residence' => 'Abobo', 'zones' => ['Koumassi'], 'tarifs' => ['Koumassi' => 1400],
            'statut_livreur' => 'pending', 'candidature_statut' => 'pending',
        ]);
        $tx = $this->tx();
        $this->refuserEnBase($tx, $refuseur);
        $candidature = CandidatureLivreur::where('user_id', $candidat->id)->firstOrFail();

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))
            ->postJson('/api/v1/admin/livreur/candidatures/'.$candidature->id.'/approve', [])
            ->assertStatus(200);

        $mission = Livraison::where('transaction_ref', $tx)
            ->where('statut', Livraison::STATUT_PROPOSEE)->first();
        $this->assertNotNull($mission);
        $this->assertSame($candidat->id, $mission->livreur_id);
    }

    public function test_mission_acceptee_jamais_reassignee_par_trigger(): void
    {
        $a = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Koumassi'], 'tarifs' => ['Koumassi' => 900]]);
        $b = $this->livreurEligible(['residence' => 'Yopougon', 'zones' => ['Koumassi'], 'tarifs' => ['Koumassi' => 800]]);
        $mission = Livraison::create([
            'transaction_ref' => $this->tx(), 'livreur_id' => $a->id,
            'statut' => Livraison::STATUT_ACCEPTEE, 'commune_destination' => 'Koumassi',
        ]);

        // Déclencheur PUT tarifs de B : aucune réassignation d'une mission acceptée.
        $this->withToken($this->token($b))->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Koumassi', 'montant_fcfa' => 700],
        ]])->assertStatus(200);

        $mission->refresh();
        $this->assertSame($a->id, $mission->livreur_id);
        $this->assertSame(Livraison::STATUT_ACCEPTEE, $mission->statut);
    }

    // ---------- Override admin + liste supervision ----------

    public function test_override_admin_journalise_et_gates(): void
    {
        $admin = $this->admin();
        $actuel = $this->livreurEligible(['tarifs' => ['Plateau' => 1000]]);
        $cible = $this->livreurEligible(['tarifs' => ['Plateau' => 1600]]);
        $sansPlan = $this->livreurEligible(['plan' => false]);
        $mission = Livraison::create([
            'transaction_ref' => $this->tx(), 'livreur_id' => $actuel->id,
            'statut' => Livraison::STATUT_PROPOSEE, 'commune_destination' => 'Plateau',
            'tarif_snapshot_fcfa' => 1000,
        ]);

        // Livreur inéligible (sans plan) → refus propre, assigné inchangé.
        $this->withToken($this->token($admin))->postJson(
            '/api/v1/admin/livreur/missions/'.$mission->id.'/assigner', ['livreur_id' => $sansPlan->id]
        )->assertStatus(409);
        $this->assertSame($actuel->id, $mission->fresh()->livreur_id);

        // Override valide → réassigné, snapshot recalculé, audit admin.*.
        $this->withToken($this->token($admin))->postJson(
            '/api/v1/admin/livreur/missions/'.$mission->id.'/assigner', ['livreur_id' => $cible->id]
        )->assertStatus(200)->assertJsonPath('data.livreur_id', $cible->id);
        $this->assertSame('1600.00', (string) $mission->fresh()->tarif_snapshot_fcfa);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.mission.assignation_manuelle', 'user_id' => $admin->id,
        ]);
    }

    public function test_override_refuse_mission_en_cours(): void
    {
        $admin = $this->admin();
        $actuel = $this->livreurEligible();
        $cible = $this->livreurEligible();
        $mission = Livraison::create([
            'transaction_ref' => $this->tx(), 'livreur_id' => $actuel->id,
            'statut' => Livraison::STATUT_EN_COURS,
        ]);

        $this->withToken($this->token($admin))->postJson(
            '/api/v1/admin/livreur/missions/'.$mission->id.'/assigner', ['livreur_id' => $cible->id]
        )->assertStatus(409);
        $this->assertSame($actuel->id, $mission->fresh()->livreur_id);
    }

    public function test_liste_admin_missions_pagination_filtre_et_garde(): void
    {
        $admin = $this->admin();
        $livreur = $this->livreurEligible(['nom' => 'Awa Supervision']);
        Livraison::create(['transaction_ref' => $this->tx(), 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_PROPOSEE, 'commune_destination' => 'Plateau']);
        Livraison::create(['transaction_ref' => $this->tx(), 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_EN_COURS]);

        $r = $this->withToken($this->token($admin))->getJson('/api/v1/admin/livreur/missions?statut=proposee')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.statut', Livraison::STATUT_PROPOSEE)
            ->assertJsonPath('data.0.livreur_id', $livreur->id)
            ->assertJsonPath('data.0.livreur_prenom', 'Awa')
            ->assertJsonPath('data.0.commune_destination', 'Plateau');
        $this->assertArrayHasKey('commune_enlevement', $r->json('data.0')); // colonne absente → null explicite
        $this->assertArrayHasKey('tarif_snapshot_fcfa', $r->json('data.0'));
        $this->assertArrayNotHasKey('montant', $r->json('data.0'));

        $tiers = $this->user();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($tiers))->getJson('/api/v1/admin/livreur/missions')->assertStatus(403);
    }
}
