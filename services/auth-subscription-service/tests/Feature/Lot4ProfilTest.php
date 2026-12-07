<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lot 4bis P1-6 — changement de mot de passe profil admin authentifié + révocation des autres jetons. */
class Lot4ProfilTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'nom' => 'Admin Profil', 'email' => 'admin-profil-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_ADMIN,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ]);
    }

    public function test_mauvais_mot_de_passe_courant_refuse(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('courant')->plainTextToken;

        $this->withToken($token)->patchJson('/api/v1/admin/profile', [
            'password' => 'nouveau-mot-de-passe-1', 'current_password' => 'mauvais',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertTrue(Hash::check('password123', $admin->fresh()->password));
    }

    public function test_changement_revoque_les_autres_jetons_pas_le_courant(): void
    {
        $admin = $this->admin();
        $courant = $admin->createToken('courant')->plainTextToken;
        $autre = $admin->createToken('autre-session')->plainTextToken;

        $this->withToken($courant)->patchJson('/api/v1/admin/profile', [
            'password' => 'nouveau-mot-de-passe-1', 'current_password' => 'password123',
        ])->assertStatus(200);

        $this->assertTrue(Hash::check('nouveau-mot-de-passe-1', $admin->fresh()->password));
        // L'autre jeton est révoqué ; le jeton courant reste valide.
        $this->app['auth']->forgetGuards();
        $this->withToken($autre)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($courant)->getJson('/api/v1/auth/me')->assertStatus(200);
    }
}
