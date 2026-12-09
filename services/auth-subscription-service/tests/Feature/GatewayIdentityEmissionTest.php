<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** LOT1 A2 : /internal/jwt/validate signe l'identité quand la clé privée est configurée. */
class GatewayIdentityEmissionTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $overrides = []): User
    {
        return User::create(array_merge([
            'nom' => 'A2 Test', 'email' => 'a2-'.uniqid().'@example.ci',
            'password' => Hash::make('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif', 'plan_abonnement' => 'gratuit',
        ], $overrides));
    }

    private function validerGateway(string $token)
    {
        $this->app['auth']->forgetGuards();
        $sig = hash_hmac('sha256', "GET\n/internal/jwt/validate\n[]", (string) config('services.internal.signing_key'));

        return $this->withToken($token)->withHeader('X-Djassa-Signature', $sig)
            ->getJson('/internal/jwt/validate');
    }

    /** @return array{0: string, 1: string} [publique base64, privée base64] éphémères */
    private function configurerKeypairEphemere(): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $publique = sodium_crypto_sign_publickey($keypair);
        $privee = sodium_crypto_sign_secretkey($keypair);
        $priveeB64 = base64_encode($privee);
        config([
            'services.gateway_identity.private_key' => $priveeB64,
            'services.gateway_identity.public_key' => base64_encode($publique),
        ]);
        sodium_memzero($privee);

        return [base64_encode($publique), $priveeB64];
    }

    private function assertSignatureVerifiable($response, User $user, string $publiqueB64): void
    {
        $response->assertOk()
            ->assertHeader('X-User-Id', $user->id)
            ->assertHeader('X-User-Role', $user->role);
        $ts = $response->headers->get('X-Identity-Ts');
        $signature = $response->headers->get('X-Identity-Signature');
        $this->assertNotEmpty($ts);
        $this->assertNotEmpty($signature);
        $canonical = "djassa-identity-v1\n{$user->id}\n{$user->role}\n{$ts}";
        $this->assertTrue(sodium_crypto_sign_verify_detached(
            (string) base64_decode((string) $signature, true),
            $canonical,
            (string) base64_decode($publiqueB64, true)
        ));
    }

    public function test_validate_sanctum_renvoie_les_en_tetes_signes_quand_la_cle_est_configuree(): void
    {
        [$publique] = $this->configurerKeypairEphemere();
        $user = $this->user();
        $token = $user->createToken('test')->plainTextToken;

        $this->assertSignatureVerifiable($this->validerGateway($token), $user, $publique);
    }

    public function test_validate_jwt_renvoie_les_en_tetes_signes_quand_la_cle_est_configuree(): void
    {
        [$publique] = $this->configurerKeypairEphemere();
        $user = $this->user(['role' => User::ROLE_VENDEUR_PRO]);
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->assertOk()->json('token');

        $this->assertSignatureVerifiable($this->validerGateway($token), $user, $publique);
    }

    public function test_validate_sans_cle_configuree_ne_renvoie_pas_de_signature(): void
    {
        config(['services.gateway_identity.private_key' => '']);
        $user = $this->user();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->validerGateway($token);
        $response->assertOk()->assertHeader('X-User-Id', $user->id);
        $this->assertEmpty($response->headers->get('X-Identity-Signature'));
        $this->assertEmpty($response->headers->get('X-Identity-Ts'));
    }
}
