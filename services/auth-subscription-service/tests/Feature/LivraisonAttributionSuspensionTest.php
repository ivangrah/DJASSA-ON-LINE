<?php

namespace Tests\Feature;

use App\Models\Livraison;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * Validation — concurrence attribution/suspension sur deux vraies connexions PostgreSQL.
 *
 * Scénario : la connexion A acquiert le verrou ligne de l'utilisateur (FOR UPDATE),
 * garde sa transaction ouverte ; la connexion B, avec lock_timeout = 500ms, doit
 * échouer (SQLSTATE 55P03). A se commit, B peut alors acquérir le verrou et
 * vérifier l'état final.
 */
class LivraisonAttributionSuspensionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $base = config('database.connections.pgsql');
        config(['database.connections.pgsql2' => array_merge($base, ['name' => 'pgsql2'])]);
        DB::purge('pgsql');
        DB::purge('pgsql2');
    }

    protected function makeLivreur(): User
    {
        return User::create([
            'nom' => 'Conc', 'email' => 'conc-'.uniqid().'@example.ci',
            'password' => bcrypt('password123'), 'role' => User::ROLE_LIVREUR,
            'statut' => 'actif', 'statut_livreur' => 'approved',
        ]);
    }

    protected function pdoA(): PDO
    {
        return DB::connection('pgsql')->getPdo();
    }

    protected function pdoB(): PDO
    {
        $pdo = DB::connection('pgsql2')->getPdo();
        $pdo->exec("SET lock_timeout = '500ms'");

        return $pdo;
    }

    /** Scénario 1 : suspension contre attribution. */
    public function test_scenario1_suspension_vs_attribution(): void
    {
        $livreur = $this->makeLivreur();
        $mission = Livraison::create([
            'transaction_ref' => Str::uuid()->toString(),
            'livreur_id' => $livreur->id,
            'statut' => Livraison::STATUT_PROPOSEE,
        ]);

        $pdoA = $this->pdoA();
        $pdoB = $this->pdoB();

        // A : verrou ligne livreur + suspension + annulation, transaction ouverte.
        $pdoA->beginTransaction();
        $pdoA->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        $pdoA->exec("UPDATE users SET statut_livreur = 'suspended' WHERE id = '{$livreur->id}'");
        $pdoA->exec("UPDATE livraisons SET statut = 'annulee', motif_annulation = 'Suspension du compte livreur (test 1)' WHERE livreur_id = '{$livreur->id}' AND statut IN ('proposee','acceptee','en_cours','echec')");

        // B : tentatives avec timeout à 500 ms → 55P03.
        $pdoB->beginTransaction();
        $exc = null;
        try {
            $pdoB->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        } catch (\Throwable $e) {
            $exc = $e;
        }

        $this->assertNotNull($exc, 'B devrait avoir échoué pendant que A tient le verrou.');
        $this->assertSame('55P03', (string) $exc->errorInfo[0]);

        // A commit → B ré-essaye et lit l'état final.
        $pdoA->commit();
        if ($pdoB->inTransaction()) {
            $pdoB->rollBack();
        }
        $pdoB->beginTransaction();
        $pdoB->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        $ligne = $pdoB->query("SELECT statut_livreur FROM users WHERE id = '{$livreur->id}'")->fetch(PDO::FETCH_ASSOC);
        $pdoB->rollBack();

        $this->assertSame('suspended', $ligne['statut_livreur']);
        $this->assertSame(Livraison::STATUT_ANNULEE, $mission->fresh()->statut);

        $this->cleanup($livreur);
    }

    /** Scénario 2 : deux attributions de la même mission. */
    public function test_scenario2_double_attribution_meme_mission(): void
    {
        $livreur = $this->makeLivreur();
        $tx = Str::uuid()->toString();

        $pdoA = $this->pdoA();
        $pdoB = $this->pdoB();

        // A : verrou ligne livreur + création de la mission, transaction ouverte.
        $pdoA->beginTransaction();
        $pdoA->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        $pdoA->exec("INSERT INTO livraisons (id, transaction_ref, livreur_id, statut, created_at, updated_at) VALUES (gen_random_uuid(), '{$tx}', '{$livreur->id}', 'proposee', now(), now())");

        // B : timeout → 55P03.
        $pdoB->beginTransaction();
        $exc = null;
        try {
            $pdoB->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        } catch (\Throwable $e) {
            $exc = $e;
        }
        $this->assertNotNull($exc);
        $this->assertSame('55P03', (string) $exc->errorInfo[0]);
        $pdoB->rollBack();

        // A commit → B ré-essaye : la mission existe pour le même livreur → idempotent.
        $pdoA->commit();
        $pdoB->beginTransaction();
        $pdoB->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        $nombre = (int) $pdoB->query("SELECT count(*) FROM livraisons WHERE transaction_ref = '{$tx}' AND livreur_id = '{$livreur->id}'")->fetch(PDO::FETCH_COLUMN);
        $pdoB->rollBack();
        $this->assertSame(1, $nombre);

        $this->cleanup($livreur);
    }

    /** Scénario 3 : un livreur attribué à deux missions. */
    public function test_scenario3_livreur_avec_deux_missions(): void
    {
        $livreur = $this->makeLivreur();
        $tx1 = Str::uuid()->toString();
        $tx2 = Str::uuid()->toString();

        $pdoA = $this->pdoA();
        $pdoB = $this->pdoB();

        // A : verrou ligne livreur + mission T1, transaction ouverte.
        $pdoA->beginTransaction();
        $pdoA->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        $pdoA->exec("INSERT INTO livraisons (id, transaction_ref, livreur_id, statut, created_at, updated_at) VALUES (gen_random_uuid(), '{$tx1}', '{$livreur->id}', 'proposee', now(), now())");

        // B : timeout → 55P03.
        $pdoB->beginTransaction();
        $exc = null;
        try {
            $pdoB->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        } catch (\Throwable $e) {
            $exc = $e;
        }
        $this->assertNotNull($exc);
        $this->assertSame('55P03', (string) $exc->errorInfo[0]);
        $pdoB->rollBack();

        // A commit → B ré-essaye + crée la 2e mission → 2 missions pour le livreur.
        $pdoA->commit();
        if ($pdoB->inTransaction()) {
            $pdoB->rollBack();
        }
        $pdoB->beginTransaction();
        $pdoB->exec("SELECT id FROM users WHERE id = '{$livreur->id}' FOR UPDATE");
        $pdoB->exec("INSERT INTO livraisons (id, transaction_ref, livreur_id, statut, created_at, updated_at) VALUES (gen_random_uuid(), '{$tx2}', '{$livreur->id}', 'proposee', now(), now())");
        $nombre = (int) $pdoB->query("SELECT count(*) FROM livraisons WHERE livreur_id = '{$livreur->id}'")->fetch(PDO::FETCH_COLUMN);
        $pdoB->rollBack();
        $this->assertSame(2, $nombre);

        $this->cleanup($livreur);
    }

    protected function cleanup(User $livreur): void
    {
        DB::table('livraisons')->where('livreur_id', $livreur->id)->delete();
        $livreur->delete();
    }
}
