<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protection stricte /admin/* : le rôle est relu en base depuis l'identité
 * authentifiée (compte Sanctum, sinon X-User-Id injecté par la gateway après
 * validation JWT). X-User-Role fourni par le client est volontairement ignoré :
 * un jeton non-admin ne peut pas se déclarer administrateur par en-tête.
 * Même patron que EnsureLivreurApproved.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');
        abort_unless($id !== '', 401, 'Authentification requise.');

        $user = User::select(['id', 'role', 'statut'])->find($id);
        abort_unless($user !== null, 401, 'Compte introuvable.');
        abort_unless(
            $user->role === User::ROLE_ADMIN && $user->statut === 'actif',
            403,
            'Accès réservé aux administrateurs.'
        );

        return $next($request);
    }
}
