<?php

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
    ->withCommands([\App\Console\Commands\ConsumeAuthEvents::class])
    ->withMiddleware(function (Middleware $middleware): void {
        // Télémétrie de sécurité EN PREMIER : request_id disponible partout
        // (journalisation, réponses), sans changer l'ordre des autres.
        $middleware->prepend(\App\Http\Middleware\SecurityTelemetry::class);

        // IP client réelle derrière le gateway : en-têtes proxy acceptés UNIQUEMENT
        // depuis le réseau Docker interne djassa-net (172.20.0.0/16, gateway actuel
        // 172.20.0.16, aucune IP statique dans docker-compose). Sans cela $request->ip()
        // vaut l'IP du conteneur gateway pour tous les clients (limites par IP partagées).
        $middleware->trustProxies(
            at: ['172.20.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'livreur' => \App\Http\Middleware\EnsureLivreurApproved::class,
            'maintenance' => \App\Http\Middleware\MaintenanceMode::class,
        ]);
        // A2 : identité gateway signée vérifiée avant le mode maintenance
        // (qui croit X-User-Role), après SecurityTelemetry préfixé ci-dessus.
        $middleware->append(\App\Http\Middleware\VerifyGatewayIdentity::class);
        // Mode Maintenance global (les admins passent, voir le middleware).
        $middleware->append(\App\Http\Middleware\MaintenanceMode::class);
    })
    ->withExceptions(fn (Exceptions $exceptions) => null)
    ->create();
