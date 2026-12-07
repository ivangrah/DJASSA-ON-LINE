<?php

namespace App\Services;

use App\Models\JwtRevokedToken;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * JWT HS256 minimal et strict (Lot 4, aucune librairie JWT dans le dépôt) :
 * signature HMAC-SHA256 comparée en temps constant, alg différent de HS256
 * (dont none) explicitement rejeté, décodage base64url strict, exp vérifié.
 * Claims : sub, iat, exp, jti, tev (epoch JWT de l'utilisateur, Lot 4ter) —
 * aucun rôle porté (relu en base à chaque validation).
 * Révocation (Lot 4ter) : epoch par utilisateur (reset/changement de rôle/
 * suspension admin/disable MFA incrémentent → tous les JWT antérieurs
 * refusés) + denylist par jti (logout de la session courante).
 */
class AuthJwtService
{
    private function secret(): string
    {
        $secret = (string) config('services.auth_jwt.secret', '');
        if (strlen($secret) < 32) {
            throw new RuntimeException('AUTH_JWT_SECRET manquant ou trop court.');
        }

        return $secret;
    }

    /** TTL par défaut : admin 12 h, autres comptes 30 jours. */
    public function issue(User $user, ?\DateTimeInterface $expiresAt = null): string
    {
        $now = time();
        $exp = $expiresAt !== null
            ? $expiresAt->getTimestamp()
            : $now + ($user->isAdmin() ? 12 * 3600 : 30 * 86400);
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = $this->base64UrlEncode(json_encode([
            'sub' => (string) $user->id,
            'iat' => $now,
            'exp' => $exp,
            'jti' => (string) Str::uuid(),
            'tev' => (int) ($user->jwt_epoch ?? 0),
        ], JSON_THROW_ON_ERROR));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $header.'.'.$payload, $this->secret(), true));

        return $header.'.'.$payload.'.'.$signature;
    }

    /** Est-ce qu'un Bearer ressemble à un JWT (3 segments base64url) ? */
    public function estFormeJwt(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/', $token) === 1;
    }

    /**
     * Vérification stricte ; retourne les claims ou null (jamais d'exception
     * pour un jeton invalide — signature, alg, format ou expiration).
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $headerJson = $this->base64UrlDecodeStrict($headerB64);
        $payloadJson = $this->base64UrlDecodeStrict($payloadB64);
        $signature = $this->base64UrlDecodeStrict($signatureB64);
        if ($headerJson === null || $payloadJson === null || $signature === null || $signature === '') {
            return null;
        }
        $header = json_decode($headerJson, true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            return null; // alg=none et tout autre algorithme : rejet explicite
        }
        $expected = hash_hmac('sha256', $headerB64.'.'.$payloadB64, $this->secret(), true);
        if (! hash_equals($expected, $signature)) {
            return null;
        }
        $claims = json_decode($payloadJson, true);
        if (! is_array($claims) || empty($claims['sub']) || ! isset($claims['exp'])
            || ! is_numeric($claims['exp']) || (int) $claims['exp'] <= time()) {
            return null;
        }

        return $claims;
    }

    /**
     * Révocation (Lot 4ter) : claims crypto-valides contre l'utilisateur relu
     * en base — tev doit égaler l'epoch courant et le jti ne doit pas être
     * en denylist. À appliquer par TOUS les points de validation.
     */
    public function estAccepte(array $claims, User $user): bool
    {
        if ((string) ($claims['sub'] ?? '') !== (string) $user->id) {
            return false;
        }
        if (! isset($claims['tev']) || (int) $claims['tev'] !== (int) ($user->jwt_epoch ?? 0)) {
            return false;
        }
        $jti = (string) ($claims['jti'] ?? '');
        if ($jti === '') {
            return false;
        }

        return ! JwtRevokedToken::query()->where('jti', $jti)->exists();
    }

    /**
     * Révoque un JWT (logout) : signature vérifiée AVANT inscription en
     * denylist. Nettoyage opportuniste des lignes expirées à l'écriture.
     * Retourne false si le jeton est déjà invalide ou révoqué.
     */
    public function revoke(string $token): bool
    {
        $claims = $this->verify($token);
        if ($claims === null || empty($claims['jti']) || empty($claims['sub'])) {
            return false;
        }
        JwtRevokedToken::query()->where('expires_at', '<=', now())->delete();
        JwtRevokedToken::query()->firstOrCreate(
            ['jti' => (string) $claims['jti']],
            [
                'utilisateur_id' => (string) $claims['sub'],
                'expires_at' => Carbon::createFromTimestamp((int) $claims['exp']),
            ]
        );

        return true;
    }

    /** Incrémente l'epoch JWT de l'utilisateur (révoque tous ses JWT émis). */
    public function incrementerEpoch(User|string $user): void
    {
        User::query()->whereKey($user instanceof User ? $user->id : $user)->increment('jwt_epoch');
    }

    private function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function base64UrlDecodeStrict(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/^[A-Za-z0-9_-]+$/', $encoded) !== 1) {
            return null;
        }
        $padded = strtr($encoded, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
