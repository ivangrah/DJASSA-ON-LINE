<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\CandidatureLivreur;
use App\Models\Livraison;
use App\Models\LivreurTarif;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Amendement 2026-12-06 — KYC candidature, tarifs par commune, matching, suivi, API interne tarif. */
class LivreurKycTarifsMatchingTest extends TestCase
{
    use RefreshDatabase;

    private const TX = '88888888-8888-4888-8888-888888888888';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->internal->transactions = [self::TX => [
            'escrow_status' => 'held', 'id' => self::TX,
        ]];
        $this->internal->transactionException = null;
    }

    private function user(array $override = []): User
    {
        return User::create(array_merge([
            'nom' => 'Kofi Test', 'email' => 'kyc-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ], $override));
    }

    private function admin(): User
    {
        return $this->user(['role' => User::ROLE_ADMIN, 'nom' => 'Admin Kyc']);
    }

    private function token(User $u): string
    {
        return $u->createToken('test')->plainTextToken;
    }

    private function payloadKyc(array $override = []): array
    {
        return array_merge([
            'ville' => 'Abidjan', 'zone' => 'Yopougon',
            'commune_residence' => 'Yopougon',
            'zones_couvertes' => ['Yopougon', 'Plateau'],
            'vehicule_type' => 'moto', 'vehicule_immatriculation' => 'AB-1234',
            'telephone_mobile_money' => '+2250700000000',
            'piece_recto' => UploadedFile::fake()->create('recto.pdf', 120, 'application/pdf'),
            'piece_verso' => UploadedFile::fake()->create('verso.pdf', 120, 'application/pdf'),
            'photo' => UploadedFile::fake()->create('photo.jpg', 120, 'image/jpeg'),
        ], $override);
    }

    private function deposerCandidature(User $u): CandidatureLivreur
    {
        $this->app['auth']->forgetGuards();
        $r = $this->withToken($this->token($u))
            ->post('/api/v1/livreur/candidature', $this->payloadKyc())
            ->assertStatus(201);

        return CandidatureLivreur::findOrFail($r->json('data.id'));
    }

    private function approuver(User $admin, CandidatureLivreur $c): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))
            ->postJson('/api/v1/admin/livreur/candidatures/'.$c->id.'/approve', [])
            ->assertStatus(200);
    }

    private function livreurApprouveAvecPlan(array $candidatureAttrs = []): User
    {
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        CandidatureLivreur::create(array_merge([
            'user_id' => $livreur->id, 'statut' => 'approved', 'ville' => 'Abidjan', 'zone' => 'Yopougon',
            'commune_residence' => 'Yopougon', 'zones_couvertes' => ['Yopougon', 'Plateau'],
        ], $candidatureAttrs));
        Abonnement::create([
            'utilisateur_id' => $livreur->id, 'formule' => 'livreur', 'montant_fcfa' => 5000,
            'statut' => 'active', 'reference' => 'DJASSA-LIV-'.strtoupper(bin2hex(random_bytes(6))),
            'debut_at' => now()->subDay(), 'fin_at' => now()->addMonth(),
        ]);

        return $livreur;
    }

    // ---------- Candidature KYC ----------

    public function test_candidature_complete_stockee_en_prive(): void
    {
        $u = $this->user();
        $c = $this->deposerCandidature($u);

        $this->assertSame('pending', $c->statut);
        $this->assertSame('Yopougon', $c->commune_residence);
        $this->assertSame(['Yopougon', 'Plateau'], $c->zones_couvertes);
        $this->assertSame('moto', $c->vehicule_type);
        $this->assertNotEmpty($c->piece_recto_path);
        $this->assertNotEmpty($c->piece_verso_path);
        $this->assertNotEmpty($c->photo_path);
        Storage::disk('local')->assertExists($c->piece_recto_path);
        Storage::disk('local')->assertExists($c->photo_path);

        $r = $this->withToken($this->token($u))->getJson('/api/v1/livreur/candidature')->assertStatus(200);
        $r->assertJsonPath('data.statut', 'pending')
            ->assertJsonPath('data.commune_residence', 'Yopougon')
            ->assertJsonPath('data.motif_refus', null);
        $this->assertArrayNotHasKey('piece_recto_path', $r->json('data'));
        $this->assertArrayNotHasKey('photo_path', $r->json('data'));
    }

    public function test_candidature_sans_documents_refusee_422(): void
    {
        $u = $this->user();
        $data = $this->payloadKyc();
        unset($data['piece_recto'], $data['piece_verso'], $data['photo']);
        $this->withToken($this->token($u))->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/livreur/candidature', $data)->assertStatus(422);
        $this->assertSame(0, CandidatureLivreur::where('user_id', $u->id)->count());
    }

    public function test_candidature_pending_complete_conflit_422(): void
    {
        $u = $this->user();
        $token = $this->token($u);
        $this->withToken($token)->post('/api/v1/livreur/candidature', $this->payloadKyc())->assertStatus(201);
        $this->withToken($token)->post('/api/v1/livreur/candidature', $this->payloadKyc())
            ->assertStatus(422)->assertJsonPath('code', 'candidature_active_existante');
        $this->assertSame(1, CandidatureLivreur::where('user_id', $u->id)->count());
    }

    public function test_admin_rejet_motif_obligatoire_puis_resoumission(): void
    {
        $u = $this->user();
        $admin = $this->admin();
        $c = $this->deposerCandidature($u);
        $adminToken = $this->token($admin);
        $this->app['auth']->forgetGuards();

        $this->withToken($adminToken)->postJson('/api/v1/admin/livreur/candidatures/'.$c->id.'/reject', [])
            ->assertStatus(422);
        $this->assertSame('pending', $c->fresh()->statut);

        $this->withToken($adminToken)->postJson('/api/v1/admin/livreur/candidatures/'.$c->id.'/reject', ['motif' => 'Piece illisible'])
            ->assertStatus(200)->assertJsonPath('data.motif_refus', 'Piece illisible');
        $this->assertSame($admin->id, $c->fresh()->revu_par_uuid);
        $this->assertNotNull($c->fresh()->revu_at);

        // Resoumission après refus : nouvelle ligne pending, motif de l'ancienne conservé.
        $nouvelle = $this->deposerCandidature($u);
        $this->assertNotSame($c->id, $nouvelle->id);
        $this->assertSame('pending', $nouvelle->statut);
        $this->assertSame('Piece illisible', $c->fresh()->motif_refus);
    }

    public function test_admin_approbation_pose_revu_par_et_at(): void
    {
        $u = $this->user();
        $admin = $this->admin();
        $c = $this->deposerCandidature($u);
        $this->approuver($admin, $c);

        $c->refresh();
        $this->assertSame('approved', $c->statut);
        $this->assertSame($admin->id, $c->revu_par_uuid);
        $this->assertNotNull($c->revu_at);
        $this->assertSame(User::ROLE_LIVREUR, $u->fresh()->role);
    }

    public function test_document_admin_seul_acces_et_audite(): void
    {
        $u = $this->user();
        $c = $this->deposerCandidature($u);

        // Non-admin : refusé.
        $this->withToken($this->token($u))
            ->get('/api/v1/admin/livreur/candidatures/'.$c->id.'/documents/piece_recto')
            ->assertStatus(403);

        $admin = $this->admin();
        $this->app['auth']->forgetGuards();
        $r = $this->withToken($this->token($admin))
            ->get('/api/v1/admin/livreur/candidatures/'.$c->id.'/documents/piece_recto')
            ->assertStatus(200);
        $r->assertHeader('content-disposition');
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.livreur.document_consulte', 'user_id' => $admin->id]);
    }

    // ---------- Tarifs ----------

    public function test_tarifs_put_remplacement_et_hors_zone_422(): void
    {
        $livreur = $this->livreurApprouveAvecPlan();
        $token = $this->token($livreur);

        $this->withToken($token)->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Yopougon', 'montant_fcfa' => 1500],
            ['commune' => 'Plateau', 'montant_fcfa' => 2500],
        ]])->assertStatus(200);
        $grille = collect($this->withToken($token)->getJson('/api/v1/livreur/tarifs')->json('data'));
        $this->assertSame('1500.00', $grille->firstWhere('commune', 'Yopougon')['montant_fcfa']);

        $this->withToken($token)->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Yopougon', 'montant_fcfa' => 1800],
        ]])->assertStatus(200);
        $this->withToken($token)->getJson('/api/v1/livreur/tarifs')
            ->assertStatus(200)->assertJsonCount(1, 'data');

        $this->withToken($token)->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Abobo', 'montant_fcfa' => 1000],
        ]])->assertStatus(422)->assertJsonPath('code', 'commune_hors_zone');
        // La grille précédente est intacte après le refus.
        $this->assertSame(1, LivreurTarif::where('livreur_id', $livreur->id)->count());
    }

    public function test_tarifs_refuses_sans_approbation_et_montant_nul(): void
    {
        $particulier = $this->user();
        $this->withToken($this->token($particulier))->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Yopougon', 'montant_fcfa' => 1000],
        ]])->assertStatus(403);

        $livreur = $this->livreurApprouveAvecPlan();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($livreur))->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Yopougon', 'montant_fcfa' => 0],
        ]])->assertStatus(422);
    }

    public function test_tarifs_modifiables_des_approbation_avant_paiement(): void
    {
        // Règle tranchée : grille dès l'approbation, plan actif seulement pour les missions.
        $livreur = $this->user(['role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved']);
        CandidatureLivreur::create([
            'user_id' => $livreur->id, 'statut' => 'approved', 'ville' => 'Abidjan', 'zone' => 'Yopougon',
            'commune_residence' => 'Yopougon', 'zones_couvertes' => ['Yopougon'],
        ]);
        $this->assertFalse($livreur->hasActiveLivreurPlan());
        $this->withToken($this->token($livreur))->putJson('/api/v1/livreur/tarifs', ['tarifs' => [
            ['commune' => 'Yopougon', 'montant_fcfa' => 1200],
        ]])->assertStatus(200);
    }

    // ---------- Matching + attribution snapshot ----------

    public function test_matching_residence_avant_zone(): void
    {
        $admin = $this->admin();
        $residence = $this->livreurApprouveAvecPlan(['commune_residence' => 'Yopougon', 'zones_couvertes' => ['Abobo']]);
        $zone = $this->livreurApprouveAvecPlan(['commune_residence' => 'Abobo', 'zones_couvertes' => ['Yopougon']]);
        $aucune = $this->livreurApprouveAvecPlan(['commune_residence' => 'Koumassi', 'zones_couvertes' => ['Koumassi']]);

        $r = $this->withToken($this->token($admin))
            ->getJson('/api/v1/admin/livreur/missions/candidats?commune_enlevement=Yopougon')
            ->assertStatus(200);
        $data = collect($r->json('data'));
        $this->assertSame([$residence->id, $zone->id, $aucune->id], $data->pluck('livreur_id')->all());
        $this->assertSame(['residence', 'zone', 'aucune'], $data->pluck('correspondance')->all());
    }

    public function test_attribution_snapshot_tarif_et_refus_sans_tarif_destination(): void
    {
        $admin = $this->admin();
        $livreur = $this->livreurApprouveAvecPlan();
        LivreurTarif::create(['livreur_id' => $livreur->id, 'commune' => 'Plateau', 'montant_fcfa' => 2500]);

        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => self::TX, 'livreur_id' => $livreur->id,
            'commune_destination' => 'Plateau',
        ])->assertStatus(201);

        $mission = Livraison::where('transaction_ref', self::TX)->firstOrFail();
        $this->assertSame('Plateau', $mission->commune_destination);
        $this->assertSame('2500.00', (string) $mission->tarif_snapshot_fcfa);

        // Destination connue sans tarif publié → attribution refusée (409).
        $other = $this->livreurApprouveAvecPlan();
        $this->internal->transactions['99999999-9999-4999-8999-999999999999'] = ['escrow_status' => 'held'];
        $this->withToken($this->token($admin))->postJson('/api/v1/admin/livreur/missions', [
            'transaction_ref' => '99999999-9999-4999-8999-999999999999', 'livreur_id' => $other->id,
            'commune_destination' => 'Plateau',
        ])->assertStatus(409);
    }

    // ---------- Suivi ----------

    private function missionDeSuivi(): array
    {
        $acheteur = $this->user(['nom' => 'Acheteur Suivi']);
        $vendeur = $this->user(['nom' => 'Vendeur Suivi']);
        $livreur = $this->livreurApprouveAvecPlan();
        $this->internal->transactions[self::TX] = [
            'escrow_status' => 'held', 'id' => self::TX,
            'acheteur_id' => $acheteur->id, 'vendeur_id' => $vendeur->id,
        ];
        $path = 'candidatures/'.$livreur->id.'/photo-test.jpg';
        Storage::disk('local')->put($path, 'photo-bytes');
        CandidatureLivreur::where('user_id', $livreur->id)->update(['photo_path' => $path]);
        $mission = Livraison::create([
            'transaction_ref' => self::TX, 'livreur_id' => $livreur->id, 'statut' => Livraison::STATUT_EN_COURS,
        ]);

        return [$acheteur, $vendeur, $livreur, $mission];
    }

    public function test_suivi_accessible_acheteur_vendeur_livreur_refuse_tiers(): void
    {
        [$acheteur, $vendeur, $livreur, $mission] = $this->missionDeSuivi();

        foreach ([$acheteur, $vendeur, $livreur] as $partie) {
            $r = $this->withToken($this->token($partie))
                ->getJson('/api/v1/livreur/missions/'.$mission->id.'/suivi')
                ->assertStatus(200);
            $r->assertJsonPath('data.statut', Livraison::STATUT_EN_COURS)
                ->assertJsonPath('data.livreur.prenom', 'Kofi');
            $this->assertArrayNotHasKey('montant', $r->json('data'));
            $this->assertArrayNotHasKey('tarif_snapshot_fcfa', $r->json('data'));
            $this->app['auth']->forgetGuards();
        }

        $tiers = $this->user();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($tiers))
            ->getJson('/api/v1/livreur/missions/'.$mission->id.'/suivi')
            ->assertStatus(404);

        // Photo du livreur : stream réservé aux parties, jamais d'URL publique.
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($acheteur))
            ->get('/api/v1/livreur/missions/'.$mission->id.'/livreur-photo')
            ->assertStatus(200);
    }

    // ---------- Internal tarif ----------

    public function test_internal_tarif_signe(): void
    {
        $livreur = $this->livreurApprouveAvecPlan();
        LivreurTarif::create(['livreur_id' => $livreur->id, 'commune' => 'Yopougon', 'montant_fcfa' => 1500]);
        $path = '/internal/auth/livreur-tarifs/'.$livreur->id;
        $sig = hash_hmac('sha256', "GET\n{$path}\n[]", (string) config('services.internal.signing_key'));

        $this->withHeaders(['X-Djassa-Signature' => $sig])
            ->getJson($path.'?commune=Yopougon')
            ->assertStatus(200)->assertJsonPath('montant_fcfa', '1500.00');

        $this->withHeaders(['X-Djassa-Signature' => $sig])
            ->getJson($path.'?commune=Abobo')
            ->assertStatus(404)->assertJsonPath('code', 'tarif_introuvable');

        $this->withHeaders(['X-Djassa-Signature' => 'mauvaise'])
            ->getJson($path.'?commune=Yopougon')
            ->assertStatus(401);
    }
}
