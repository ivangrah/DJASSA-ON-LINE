<?php

namespace App\Providers;

use App\Services\GoogleTokenVerifier;
use App\Services\InternalApiClient;
use App\Services\RedisEventConsumer;
use App\Services\AuditService;
use App\Services\MaintenanceService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GoogleTokenVerifier::class);
        $this->app->singleton(InternalApiClient::class, fn () => new InternalApiClient(
            (string) config('services.internal.api_url'), config('services.internal.signing_key')
        ));
        $this->app->singleton(RedisEventConsumer::class, fn () => new RedisEventConsumer(
            (string) config('services.redis.host', '127.0.0.1'),
            (int) config('services.redis.port', 6379),
            (string) config('services.redis.stream', 'djassa.events')
        ));
        $this->app->singleton(\App\Services\MaintenanceService::class, fn () => new \App\Services\MaintenanceService(
            (string) config('services.redis.host', '127.0.0.1'),
            (int) config('services.redis.port', 6379),
        ));
        $this->app->singleton(\App\Services\AuditService::class);
    }

    public function boot(): void
    {
        // Limiteurs dédiés aux parcours publics de réinitialisation : des
        // compteurs séparés par endpoint (et par IP) évitent qu'un spam de
        // forgot-password bloque login, verify ou reset.
        RateLimiter::for('auth-forgot-password', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('auth-reset-verify', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('auth-reset-password', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        \Illuminate\Database\Eloquent\Model::preventLazyLoading(! app()->isProduction());

        // Garde des routes authentifiées (Lot 4 JWT) : JWT HS256 vérifié
        // (compte relu en base, suspension immédiate) avec repli Sanctum
        // pour les jetons déjà émis pendant la transition.
        \Illuminate\Support\Facades\Auth::viaRequest('jwt-sanctum', function ($request) {
            $token = (string) ($request->bearerToken() ?: $request->cookie('djassa_token') ?? '');
            if ($token === '') {
                return null;
            }
            $jwt = app(\App\Services\AuthJwtService::class);
            if ($jwt->estFormeJwt($token)) {
                $claims = $jwt->verify($token);
                if ($claims === null) {
                    return null;
                }
                $user = \App\Models\User::query()->find((string) $claims['sub']);

                return ($user !== null && $user->statut === 'actif' && $jwt->estAccepte($claims, $user)) ? $user : null;
            }
            $pat = \App\Models\PersonalAccessToken::findToken($token);
            if ($pat === null || ($pat->expires_at !== null && $pat->expires_at->isPast())) {
                return null;
            }
            if (! $pat->tokenable instanceof \App\Models\User) {
                return null;
            }
            $pat->tokenable->withAccessToken($pat);

            return $pat->tokenable;
        });

        require base_path('routes/internal.php');

        if (config('app.env') === 'production') {
            $secrets = [
                'DJASSA_INTERNAL_SIGNING_KEY' => (string) config('services.internal.signing_key'),
                'OTP_PEPPER' => (string) config('brevo.otp_pepper'),
                'ADMIN_MFA_ENCRYPTION_KEY' => (string) config('services.admin_mfa.encryption_key'),
                'ADMIN_MFA_HASH_PEPPER' => (string) config('services.admin_mfa.hash_pepper'),
                'AUTH_JWT_SECRET' => (string) config('services.auth_jwt.secret'),
            ];
            foreach ($secrets as $nom => $valeur) {
                if (strlen($valeur) < 32) {
                    throw new RuntimeException($nom.' obligatoire en production et doit faire au moins 32 caractères.');
                }
            }
        }
    }
}
