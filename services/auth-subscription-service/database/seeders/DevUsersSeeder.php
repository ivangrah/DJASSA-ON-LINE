<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Comptes de développement local uniquement.
 * Garde-fou : refuse de s'exécuter en production.
 * Mot de passe commun : Password123! (haché par le cast 'hashed' du modèle User).
 */
class DevUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('DevUsersSeeder interdit en production.');
        }

        $definitions = [
            ['nom' => 'Admin Djassa', 'email' => 'admin@djassa.ci', 'role' => User::ROLE_ADMIN, 'statut_livreur' => null],
            ['nom' => 'Vendeur Djassa', 'email' => 'vendeur@djassa.ci', 'role' => User::ROLE_VENDEUR_PRO, 'statut_livreur' => null],
            ['nom' => 'Livreur Djassa', 'email' => 'livreur@djassa.ci', 'role' => User::ROLE_LIVREUR, 'statut_livreur' => 'approved'],
            ['nom' => 'Particulier Djassa', 'email' => 'particulier@djassa.ci', 'role' => User::ROLE_PARTICULIER, 'statut_livreur' => null],
        ];

        foreach ($definitions as $definition) {
            $user = User::firstOrCreate(
                ['email' => $definition['email']],
                [
                    'nom' => $definition['nom'],
                    'password' => 'Password123!',
                    'role' => $definition['role'],
                    'statut' => 'actif',
                    'verifie' => true,
                    'email_verified_at' => now(),
                    'statut_livreur' => $definition['statut_livreur'],
                ],
            );

            $this->command?->info(sprintf('%s : %s (%s)', $user->wasRecentlyCreated ? 'créé' : 'existant', $definition['email'], $definition['role']));
        }
    }
}
