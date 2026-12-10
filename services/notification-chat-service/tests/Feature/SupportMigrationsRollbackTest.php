<?php

namespace Tests\Feature;

use App\Models\SupportAuditLog;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Cycle up -> down -> up des 3 migrations support (2026_12_10_000001/2/3).
 *
 * Ordre des FK intra-service : support_messages.ticket_id -> support_tickets
 * (000002 consomme 000001, donc le rollback doit etre inverse : 3, 2, 1).
 * support_audit_log.ticket_id est un UUID logique SANS FK (volontaire) ;
 * son down() doit aussi supprimer le trigger append-only et sa fonction.
 *
 * Isolation : RefreshDatabase + bootstrap forcent djassa_chat_test ; le test
 * re-verifie current_database() avant tout rollback destructure.
 */
class SupportMigrationsRollbackTest extends TestCase
{
    use RefreshDatabase;

    /** Fichier de migration => table creee, en ordre lexicographique (up). */
    private const MIGRATIONS = [
        '2026_12_10_000001_create_support_tickets_table.php' => 'support_tickets',
        '2026_12_10_000002_create_support_messages_table.php' => 'support_messages',
        '2026_12_10_000003_create_support_audit_log_table.php' => 'support_audit_log',
    ];

    /**
     * Chemin relatif a la racine du service : --path est resolu par le
     * Migrator sous le base path (un chemin absolu serait prefixe en doublon).
     */
    private function migrationPath(string $file): string
    {
        return 'database/migrations/'.$file;
    }

    private function migrateFile(string $file): void
    {
        $code = Artisan::call('migrate', [
            '--path' => $this->migrationPath($file),
            '--force' => true,
        ]);
        $this->assertSame(0, $code, 'migrate '.$file.' : '.Artisan::output());
    }

    private function rollbackFile(string $file): void
    {
        // Pas de --step : avec --step=N, Laravel prend les N dernieres
        // migrations du batch (ici 2026_12_10_000004, hors perimetre) puis
        // les filtre par --path -> "Migration not found", rien n'est annule.
        // Sans --step, le rollback du dernier batch execute le down() du
        // seul fichier --path (prouve manuellement sur djassa_chat_test).
        $code = Artisan::call('migrate:rollback', [
            '--path' => $this->migrationPath($file),
            '--force' => true,
        ]);
        $this->assertSame(0, $code, 'rollback '.$file.' : '.Artisan::output());
    }

    private function scalarCount(string $sql): int
    {
        return (int) DB::selectOne($sql)->c;
    }

    public function test_cycle_up_down_up_des_migrations_support(): void
    {
        // Garde d'isolation : jamais de rollback sur la base dev reelle.
        $this->assertSame(
            'djassa_chat_test',
            DB::selectOne('SELECT current_database() AS db')->db,
            'Base de test attendue djassa_chat_test avant tout rollback.'
        );

        try {
            // 1. Tables presentes apres RefreshDatabase (migrate:fresh complet).
            foreach (self::MIGRATIONS as $table) {
                $this->assertTrue(Schema::hasTable($table), "Table {$table} absente apres migrate:fresh.");
            }
            $this->assertSame(1, $this->scalarCount(
                "SELECT count(*) AS c FROM pg_trigger WHERE tgname = 'trg_support_audit_log_no_mutation' AND NOT tgisinternal"
            ));
            $this->assertSame(1, $this->scalarCount(
                "SELECT count(*) AS c FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid "
                ."WHERE con.contype = 'f' AND cl.relname = 'support_messages'"
            ));

            // 2. Rollback en ordre inverse (FK messages -> tickets en premier).
            $files = array_keys(self::MIGRATIONS);
            foreach (array_reverse($files) as $file) {
                $this->rollbackFile($file);
                $this->assertFalse(
                    Schema::hasTable(self::MIGRATIONS[$file]),
                    'Table '.self::MIGRATIONS[$file].' encore presente apres rollback de '.$file.'.'
                );
            }
            // Le down() de 000003 doit avoir supprime fonction + trigger.
            $this->assertSame(0, $this->scalarCount(
                "SELECT count(*) AS c FROM pg_proc WHERE proname = 'support_audit_log_deny_mutation'"
            ));
            $this->assertSame(0, $this->scalarCount(
                "SELECT count(*) AS c FROM pg_trigger WHERE tgname = 'trg_support_audit_log_no_mutation'"
            ));

            // 3. Re-migration en ordre normal (createur avant consommateur).
            foreach ($files as $file) {
                $this->migrateFile($file);
                $this->assertTrue(
                    Schema::hasTable(self::MIGRATIONS[$file]),
                    'Table '.self::MIGRATIONS[$file].' absente apres re-migration.'
                );
            }
            $this->assertSame(1, $this->scalarCount(
                "SELECT count(*) AS c FROM pg_trigger WHERE tgname = 'trg_support_audit_log_no_mutation' AND NOT tgisinternal"
            ));
            $this->assertSame(1, $this->scalarCount(
                "SELECT count(*) AS c FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid "
                ."WHERE con.contype = 'f' AND cl.relname = 'support_messages'"
            ));

            // 4. Insert minimal OK dans chacune des 3 tables re-creees.
            $ticket = SupportTicket::create([
                'demandeur_id' => self::USER,
                'demandeur_role' => 'particulier',
                'categorie' => 'autre',
                'sujet' => 'Ticket apres rollback',
                'statut' => 'ouvert',
                'priorite' => 'normale',
            ]);

            SupportMessage::create([
                'ticket_id' => $ticket->id,
                'auteur_id' => self::USER,
                'auteur_role' => 'particulier',
                'auteur_type' => 'demandeur',
                'contenu' => 'Message apres rollback.',
            ]);

            SupportAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => self::USER,
                'actor_role' => 'admin',
                'action' => 'ticket.created',
                'meta' => ['source' => 'rollback_test'],
            ]);

            $this->assertDatabaseCount('support_tickets', 1);
            $this->assertDatabaseCount('support_messages', 1);
            $this->assertDatabaseCount('support_audit_log', 1);
            $this->assertDatabaseHas('support_messages', ['ticket_id' => $ticket->id]);
            $this->assertDatabaseHas('support_audit_log', [
                'ticket_id' => $ticket->id,
                'action' => 'ticket.created',
            ]);
        } finally {
            // Filet de securite pour la suite : si le test echoue apres un
            // rollback, on re-migre ce qui manque (ordre createur < consommateur)
            // plutot que de laisser la base de test sans les tables support.
            foreach (self::MIGRATIONS as $file => $table) {
                if (! Schema::hasTable($table)) {
                    Artisan::call('migrate', [
                        '--path' => $this->migrationPath($file),
                        '--force' => true,
                    ]);
                }
            }
        }
    }
}
