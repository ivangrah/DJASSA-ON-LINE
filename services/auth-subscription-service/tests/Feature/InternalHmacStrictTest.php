<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot AUTH C2/C3 : les routes /internal/* exigent la signature HMAC sur le
 * corps brut réel. Aucun fallback `X-Gateway-Internal: 1`, aucune variante
 * acceptée calculée sur '', '[]' ou '{}' quand un autre corps est envoyé.
 */
class InternalHmacStrictTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'nom' => 'HMAC Test', 'email' => 'hmac-'.Str::uuid().'@example.ci',
            'password' => bcrypt('password123'), 'role' => User::ROLE_PARTICULIER,
            'statut' => 'actif',
        ]);
    }

    private function sig(string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', $method."\n".$path."\n".$body, (string) config('services.internal.signing_key'));
    }

    public function test_sans_signature_mais_avec_header_gateway_refuse_401(): void
    {
        $user = $this->user();
        $token = $user->createToken('test')->plainTextToken;

        // Validation JWT gateway : le header historique ne suffit plus.
        $this->call('GET', '/internal/jwt/validate', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_GATEWAY_INTERNAL' => '1',
        ])->assertStatus(401);

        // Lecture utilisateur interne : idem.
        $this->call('GET', '/internal/auth/users/'.$user->id, [], [], [], [
            'HTTP_X_GATEWAY_INTERNAL' => '1',
        ])->assertStatus(401);

        // Écriture wallet : idem, et aucun effet de bord.
        $body = json_encode(['montant_centimes' => 10000, 'idempotency_key' => 'credit-sans-sig'], JSON_UNESCAPED_SLASHES);
        $this->call('POST', '/internal/auth/users/'.$user->id.'/wallet/credit', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_INTERNAL' => '1',
        ], $body)->assertStatus(401);
        $this->assertSame('0.00', (string) $user->fresh()->solde_portefeuille);
    }

    public function test_signature_signee_correctement_sur_corps_reel_passe_200(): void
    {
        $user = $this->user();
        $path = '/internal/auth/users/'.$user->id;

        // Corps réel vide (GET sans payload) signé sur ''.
        $this->call('GET', $path, [], [], [], [
            'HTTP_X_DJASSA_SIGNATURE' => $this->sig('GET', $path, ''),
        ])->assertStatus(200)->assertJsonPath('id', $user->id);

        // Corps réel '[]' (client interne json_encode([])) signé sur '[]'.
        $this->call('GET', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DJASSA_SIGNATURE' => $this->sig('GET', $path, '[]'),
        ], '[]')->assertStatus(200)->assertJsonPath('id', $user->id);
    }

    public function test_signature_sur_corps_vide_ou_liste_vide_avec_payload_reel_refusee_401(): void
    {
        $user = $this->user();
        $path = '/internal/auth/users/'.$user->id.'/wallet/credit';
        $body = json_encode(['montant_centimes' => 10000, 'idempotency_key' => 'credit-sig-vide'], JSON_UNESCAPED_SLASHES);

        foreach (['', '[]', '{}'] as $corpsSigne) {
            $this->call('POST', $path, [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_DJASSA_SIGNATURE' => $this->sig('POST', $path, $corpsSigne),
            ], $body)->assertStatus(401);
        }

        $this->assertSame('0.00', (string) $user->fresh()->solde_portefeuille);
    }
}
