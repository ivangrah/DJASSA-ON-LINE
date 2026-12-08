<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Endpoint interne de résolution des adresses e-mail pour les campagnes admin :
 * signature HMAC obligatoire, pagination 50, comptes actifs uniquement,
 * admin exclu de « all ».
 */
class InternalUserEmailsTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/internal/auth/users/emails';

    private function sig(string $path): string
    {
        return hash_hmac('sha256', "GET\n{$path}\n", (string) config('services.internal.signing_key'));
    }

    private function appeler(array $query = [], bool $signe = true)
    {
        $url = self::PATH.'?'.http_build_query($query);

        return $this->call('GET', $url, [], [], [], $signe ? ['HTTP_X_DJASSA_SIGNATURE' => $this->sig(self::PATH)] : []);
    }

    private function user(string $role = User::ROLE_PARTICULIER, string $statut = 'actif'): User
    {
        return User::create([
            'nom' => 'Utilisateur',
            'email' => 'u-'.Str::uuid().'@example.ci',
            'password' => bcrypt('password123'),
            'role' => $role,
            'statut' => $statut,
        ]);
    }

    public function test_signature_interne_obligatoire(): void
    {
        $this->appeler(signe: false)->assertStatus(401);
        $this->call('GET', self::PATH.'?audience=all', [], [], [], ['HTTP_X_DJASSA_SIGNATURE' => str_repeat('0', 64)])
            ->assertStatus(401);
    }

    public function test_pagination_de_50(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->user();
        }

        $page1 = $this->appeler(['audience' => 'all', 'page' => 1])->assertOk();
        $this->assertCount(50, $page1->json('data'));
        $page1->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 55);

        $page2 = $this->appeler(['audience' => 'all', 'page' => 2])->assertOk();
        $this->assertCount(5, $page2->json('data'));
        $page2->assertJsonPath('meta.current_page', 2);
    }

    public function test_filtre_par_role_vendeur_pro(): void
    {
        $vendeurs = [$this->user(User::ROLE_VENDEUR_PRO), $this->user(User::ROLE_VENDEUR_PRO)];
        $this->user(User::ROLE_PARTICULIER);

        $data = $this->appeler(['audience' => 'vendeur_pro'])->assertOk()->json('data');

        $emails = array_column($data, 'email');
        sort($emails);
        $attendus = array_map(fn (User $u) => $u->email, $vendeurs);
        sort($attendus);
        $this->assertSame($attendus, $emails);
        $this->assertSame(['id', 'email'], array_keys($data[0]));
    }

    public function test_all_exclut_admin_et_inclut_livreur(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $livreur = $this->user(User::ROLE_LIVREUR);
        $particulier = $this->user(User::ROLE_PARTICULIER);

        $emails = array_column($this->appeler(['audience' => 'all'])->assertOk()->json('data'), 'email');

        $this->assertContains($livreur->email, $emails);
        $this->assertContains($particulier->email, $emails);
        $this->assertNotContains($admin->email, $emails);
    }

    public function test_compte_suspendu_exclu(): void
    {
        $suspendu = $this->user(User::ROLE_PARTICULIER, 'suspendu');
        $actif = $this->user(User::ROLE_PARTICULIER);

        $emails = array_column($this->appeler(['audience' => 'particulier'])->assertOk()->json('data'), 'email');

        $this->assertContains($actif->email, $emails);
        $this->assertNotContains($suspendu->email, $emails);
    }

    public function test_audience_invalide_422(): void
    {
        $this->appeler(['audience' => 'admin'])->assertStatus(422);
    }
}
