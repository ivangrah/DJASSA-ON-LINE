<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * A2 — identité gateway signée Ed25519 (auth émet, les services vérifient).
 *
 * Passe sans vérification : routes internal/* et up, chemins exemptés du
 * mode maintenance (login/register/google/maintenance), et requêtes sans
 * aucune identité X-User-* (routes publiques : les contrôleurs qui exigent
 * une identité refusent alors eux-mêmes). Dès qu'une identité est présente
 * (même partiellement), elle n'est crue que si X-Identity-Ts est dans la
 * tolérance et que la signature Ed25519 sur le canonique
 * « djassa-identity-v1\n{id}\n{role}\n{ts} » est valide avec la clé publique
 * configurée. Tout échec → 401 générique.
 */
final class VerifyGatewayIdentity
{
    /** Chemins exemptés, alignés sur MaintenanceMode (aucun ne croit X-User-*). */
    private const EXEMPT_PATHS = [
        'api/v1/auth/login',
        'api/v1/auth/register',
        'api/v1/auth/google',
        'api/v1/maintenance',
        'up',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();
        if (str_starts_with($path, 'internal/') || in_array($path, self::EXEMPT_PATHS, true)) {
            return $next($request);
        }

        $id = (string) $request->header('X-User-Id', '');
        $role = (string) $request->header('X-User-Role', '');
        if ($id === '' && $role === '') {
            return $next($request);
        }

        if ($this->rejectReason($request, $id, $role) !== null) {
            return response()->json(['message' => 'Identité gateway invalide.'], 401);
        }

        return $next($request);
    }

    /** Raison du rejet (journal sobre, jamais la signature ni la clé), null si valide. */
    private function rejectReason(Request $request, string $id, string $role): ?string
    {
        $reason = null;

        if ($id === '' || $role === '') {
            $reason = 'identite_partielle';
        } elseif (! function_exists('sodium_crypto_sign_verify_detached')) {
            $reason = 'sodium_absent';
        } else {
            $tsRaw = trim((string) $request->header('X-Identity-Ts', ''));
            if ($tsRaw === '' || ! ctype_digit($tsRaw)) {
                $reason = 'ts_invalide';
            } else {
                $tolerance = (int) config('services.gateway_identity.tolerance_seconds', 60);
                if (abs(time() - (int) $tsRaw) > $tolerance) {
                    $reason = 'ts_expire';
                } else {
                    $publicKey = base64_decode((string) config('services.gateway_identity.public_key', ''), true);
                    $signature = base64_decode((string) $request->header('X-Identity-Signature', ''), true);
                    if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                        || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                        $reason = 'cle_ou_signature_invalide';
                    } else {
                        $canonical = "djassa-identity-v1\n{$id}\n{$role}\n".(int) $tsRaw;
                        if (! sodium_crypto_sign_verify_detached($signature, $canonical, $publicKey)) {
                            $reason = 'signature_invalide';
                        }
                    }
                }
            }
        }

        if ($reason !== null) {
            Log::warning('[gateway-identity] identité rejetée', [
                'path' => $request->path(),
                'reason' => $reason,
            ]);
        }

        return $reason;
    }
}
