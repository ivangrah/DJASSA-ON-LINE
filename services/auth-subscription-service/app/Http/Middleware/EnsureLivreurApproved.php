<?php

namespace App\Http\Middleware;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protection des opérations livreur : identité issue du gateway (X-User-Id),
 * puis re-vérification en base du rôle, du statut métier et du statut du compte.
 * X-User-Role fourni par le client est volontairement ignoré.
 */
class EnsureLivreurApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        // Identité : compte Sanctum si présent (jamais un header client comme preuve),
        // sinon X-User-Id injecté par le gateway après validation JWT.
        $id = (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');
        abort_unless($id !== '', 401, 'Authentification requise.');

        $user = User::select(['id', 'role', 'statut', 'statut_livreur'])->find($id);
        abort_unless($user !== null, 401, 'Compte introuvable.');
        abort_unless(
            $user->role === User::ROLE_LIVREUR
            && $user->statut_livreur === Statut::APPROVED
            && $user->statut === 'actif',
            403,
            'Accès réservé aux livreurs approuvés.'
        );

        $request->attributes->set('livreur_id', $user->id);

        return $next($request);
    }
}
