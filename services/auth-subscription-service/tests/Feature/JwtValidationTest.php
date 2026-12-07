<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class JwtValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_jwt_renvoie_les_headers_pour_la_gateway(): void
    {
        $user = User::create([
            'nom' => 'JWT Test', 'email' => 'jwt@example.ci', 'password' => bcrypt('password123'),
            'role' => User::ROLE_VENDEUR_PRO, 'plan_abonnement' => User::PLAN_PRO,
            'abonnement_actif_jusqu_au' => now()->addMonth(),
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $sig = hash_hmac('sha256', "GET\n/internal/jwt/validate\n[]", (string) config('services.internal.signing_key'));

        $response = $this->withToken($token)
            ->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate');

        $response->assertStatus(200)
            ->assertHeader('X-User-Id', $user->id)
            ->assertHeader('X-User-Role', User::ROLE_VENDEUR_PRO);
    }

    public function test_token_invalide_est_refuse(): void
    {
        $sig = hash_hmac('sha256', "GET\n/internal/jwt/validate\n[]", (string) config('services.internal.signing_key'));
        $this->withToken('token-invalide')->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate')->assertStatus(401);
    }

    public function test_appel_sans_autorisation_interne_est_refuse(): void
    {
        $this->getJson('/internal/jwt/validate')->assertStatus(401);
    }

    public function test_get_user_inclut_boutique_verifiee_et_is_pro(): void
    {
        $user = User::create([
            'nom' => 'Boutique Test', 'email' => 'boutique@example.ci', 'password' => bcrypt('password123'),
            'role' => User::ROLE_VENDEUR_PRO, 'plan_abonnement' => User::PLAN_PRO, 'verifie' => true,
        ]);
        $this->internal->boutiqueResponse = [
            'nom_boutique' => 'Boutique Koffi', 'slug' => 'boutique-koffi', 'verifie' => true,
        ];

        $path = '/internal/auth/users/'.$user->id;
        $sig = hash_hmac('sha256', "GET\n{$path}\n[]", (string) config('services.internal.signing_key'));
        $this->withHeader('X-Djassa-Signature', $sig)
            ->getJson($path)
            ->assertStatus(200)
            ->assertJsonPath('role', User::ROLE_VENDEUR_PRO)
            ->assertJsonPath('is_pro', true)
            ->assertJsonPath('verifie', true)
            ->assertJsonPath('boutique.verifie', true)
            ->assertJsonPath('boutique.nom_boutique', 'Boutique Koffi');
    }
}
