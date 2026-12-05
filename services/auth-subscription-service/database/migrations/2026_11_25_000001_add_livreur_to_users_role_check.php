<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Étape 3 — extension de users_role_check avec le rôle « livreur » (v1.3).
 *
 * Seule la contrainte de rôle est remplacée ; aucune autre contrainte, colonne
 * ou donnée n'est modifiée. Le rôle est ajouté comme superset : les trois
 * rôles historiques restent acceptés.
 *
 * Le down() est volontairement sécurisé : si des comptes ont déjà été promus
 * « livreur », il refuse de restaurer l'ancienne contrainte (qui les rendrait
 * invalides) et s'arrête avec un message explicite. Dans ce cas, une migration
 * manuelle est requise (d'abord dépromouvoir les comptes concernés).
 */
return new class extends Migration
{
    private const CONSTRAINT = 'users_role_check';
    private const ROLES_INITIAL = ['particulier', 'vendeur_pro', 'admin'];
    private const ROLES_WITH_LIVREUR = ['particulier', 'vendeur_pro', 'admin', 'livreur'];

    public function up(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT '.self::CONSTRAINT.
            ' CHECK (role IN ('.self::sqlRoles(self::ROLES_WITH_LIVREUR).'))'
        );
    }

    public function down(): void
    {
        $livreurs = (int) DB::table('users')->where('role', 'livreur')->count();

        if ($livreurs > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$livreurs.
                ' compte(s) avec le rôle « livreur » existe(nt). '.
                'Restaurer la contrainte initiale les rendrait invalides. '.
                'Migration manuelle requise : dépromouvoir ces comptes avant le rollback.'
            );
        }

        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT '.self::CONSTRAINT.
            ' CHECK (role IN ('.self::sqlRoles(self::ROLES_INITIAL).'))'
        );
    }

    /** @param array<int, string> $roles */
    private static function sqlRoles(array $roles): string
    {
        return implode(', ', array_map(
            static fn (string $role): string => DB::getPdo()->quote($role),
            $roles
        ));
    }
};
