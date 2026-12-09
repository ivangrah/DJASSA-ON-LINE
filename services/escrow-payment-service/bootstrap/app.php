<?php

use App\Console\Commands\ReconcilierEscrow;
use App\Console\Commands\VerifierDelaisEscrow;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// Le service possède son propre vendor/ (composer.json + composer.lock).
// Ce chargeur prépend garantit que App\ et Tests\ désignent LES FICHIERS DU SERVICE,
// jamais ceux d'un autre service.
spl_autoload_register(function (string $class): void {
    foreach (['App\\' => __DIR__.'/../app/', 'Tests\\' => __DIR__.'/../tests/'] as $prefix => $base) {
        if (str_starts_with($class, $prefix)) {
            $file = $base.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) { require $file; return; }
        }
    }
}, true, true);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php', apiPrefix: '', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        // Télémétrie de sécurité EN PREMIER : request_id disponible partout
        // (journalisation, réponses), sans changer l'ordre des autres.
        $middleware->prepend(\App\Http\Middleware\SecurityTelemetry::class);

        // IP client réelle derrière le gateway : en-têtes proxy acceptés UNIQUEMENT
        // depuis le réseau Docker interne djassa-net (172.20.0.0/16, gateway actuel
        // 172.20.0.16, aucune IP statique dans docker-compose). Sans cela $request->ip()
        // vaut l'IP du conteneur gateway pour tous les clients (limite PIN par IP partagée).
        $middleware->trustProxies(
            at: ['172.20.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        // A2 : identité gateway signée vérifiée avant le mode maintenance
        // (qui croit X-User-Role), après SecurityTelemetry préfixé ci-dessus.
        $middleware->append(\App\Http\Middleware\VerifyGatewayIdentity::class);
        $middleware->append(\App\Http\Middleware\MaintenanceMode::class);
    })
    ->withExceptions(fn (Exceptions $exceptions) => null)
    ->withCommands([ReconcilierEscrow::class, VerifierDelaisEscrow::class])
    ->withSchedule(function (Schedule $schedule): void {
        // Délais du séquestre : passage en litige (jamais de libération), toutes les heures.
        // Pas de withoutOverlapping() : la commande est idempotente et verrouille
        // chaque transaction ; cela évite d'exiger une table de verrous de cache.
        $schedule->command('escrow:delais --appliquer')->hourly();
    })
    ->create();
