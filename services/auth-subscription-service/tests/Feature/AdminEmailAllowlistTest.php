<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Dashboard admin réservé à l'e-mail configuré (ADMIN_DASHBOARD_EMAIL) :
 * un compte au rôle admin mais d'un autre e-mail est refusé.
 * Sans e-mail configuré, le rôle admin seul fait toujours foi (compat).
 */
class AdminEmailAllowlistTest extends TestCase
{
    use RefreshDatabase;

    private function adminAvecEmail(string $email): User
    {
        return User::create([
            'nom' => 'Admin Test',
            'email' => $email,
            'password' => Hash::make('password123'),
            'role' => User::ROLE_ADMIN,
            'statut' => 'actif',
            'verifie' => true,
        ]);
    }

    private function appelerAdmin(User $user): void
    {
        $token = $user->createToken('test')->plainTextToken;
        $this->withToken($token)->withHeaders([
            'X-User-Role' => 'admin', 'X-User-Id' => $user->id, 'Accept' => 'application/json',
        ]);
    }

    public function test_admin_avec_email_autorise_accede_au_dashboard(): void
    {
        config(['services.admin_dashboard_email' => 'patron@example.ci']);
        $this->appelerAdmin($this->adminAvecEmail('patron@example.ci'));

        $this->getJson('/api/v1/admin/users')->assertStatus(200);
    }

    public function test_admin_avec_autre_email_est_refuse(): void
    {
        config(['services.admin_dashboard_email' => 'patron@example.ci']);
        $this->appelerAdmin($this->adminAvecEmail('autre-admin@example.ci'));

        $this->getJson('/api/v1/admin/users')->assertStatus(403);
    }

    public function test_sans_email_configure_le_role_admin_fait_foi(): void
    {
        config(['services.admin_dashboard_email' => '']);
        $this->appelerAdmin($this->adminAvecEmail('libre@example.ci'));

        $this->getJson('/api/v1/admin/users')->assertStatus(200);
    }
}
