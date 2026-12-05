<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WalletEcriture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Endpoints /internal/* (réseau Docker + signature HMAC). */
class InternalController extends Controller
{
    private function verify(Request $request): void
    {
        $key = config('services.internal.signing_key');
        abort_if(empty($key), 503);

        $signature = (string) $request->header('X-Djassa-Signature');
        if ($signature !== '') {
            $body = $request->getContent();
            if (in_array($body, ['', '[]', '{}'], true)) {
                $body = '';
            }
            foreach (array_unique([$body, '', '[]', '{}']) as $candidate) {
                $expected = hash_hmac('sha256', $request->getMethod()."\n".$request->getPathInfo()."\n".$candidate, $key);
                if (hash_equals($expected, $signature)) {
                    return;
                }
            }
            abort(401, 'Signature interne invalide.');
        }

        // auth_request de nginx ne peut pas calculer de HMAC : header réservé au gateway.
        abort_unless($request->header('X-Gateway-Internal') === '1', 401);
    }

    /** Validation JWT centrale pour le gateway : renvoie X-User-Id / X-User-Role. */
    public function validateJwt(Request $request): JsonResponse
    {
        $this->verify($request);

        // Token depuis l'en-tête Bearer (mobile/legacy) OU depuis le cookie HttpOnly (web).
        $token = $request->bearerToken() ?: $request->cookie('djassa_token');
        if (! $token) {
            return response()->json(['message' => 'Token manquant.'], 401);
        }

        $pat = PersonalAccessToken::findToken($token);
        if (! $pat || ($pat->expires_at && $pat->expires_at->isPast())) {
            return response()->json(['message' => 'Token invalide.'], 401);
        }

        /** @var User|null $user */
        $user = $pat->tokenable;
        if (! $user) {
            return response()->json(['message' => 'Utilisateur introuvable.'], 401);
        }

        $pat->forceFill(['last_used_at' => now()])->save();
        Log::debug('[JWT] token validé', ['user_id' => $user->id]);

        return response()->json(['id' => $user->id, 'role' => $user->role])
            ->header('X-User-Id', (string) $user->id)
            ->header('X-User-Role', (string) $user->role)
            ->header('X-User-Plan', (string) $user->plan_abonnement);
    }

    public function getUser(string $id): JsonResponse
    {
        $this->verify($request = request());
        $user = User::query()->select(['id','nom','email','telephone','role','plan_abonnement','verifie'])->findOrFail($id);

        $data = $user->toArray();
        $data['is_pro'] = $user->role === User::ROLE_VENDEUR_PRO;
        $data['boutique'] = null;
        try {
            $boutique = app(\App\Services\InternalApiClient::class)->getBoutiqueByUser($id);
            if ($boutique !== null) {
                $data['boutique'] = [
                    'nom_boutique' => $boutique['nom_boutique'] ?? null,
                    'slug' => $boutique['slug'] ?? null,
                    'verifie' => (bool) ($boutique['verifie'] ?? false),
                ];
            }
        } catch (\Throwable $e) {
            // Catalog indisponible : on ne casse pas la messagerie ; le champ reste null.
            Log::warning('[internal] getUser: boutique indisponible', ['user_id' => $id]);
        }

        return response()->json($data);
    }

    /** Compte de destinataires pour campagnes admin (HMAC interne). */
    public function countUsers(Request $request): JsonResponse
    {
        $this->verify($request);
        $audience = (string) $request->query('audience', 'all');
        $target = trim((string) $request->query('user_id', ''));
        $q = User::query()->where('statut', 'actif');
        if ($audience === 'vendeur_pro') $q->where('role', 'vendeur_pro');
        elseif ($audience === 'particulier') $q->where('role', 'particulier');
        elseif ($audience === 'user' && $target !== '') {
            $q->where(function ($x) use ($target) {
                $x->where('email', $target);
                if (preg_match('/^[0-9a-fA-F-]{36}$/', $target)) $x->orWhereKey($target);
            });
        } elseif ($audience === 'user') {
            return response()->json(['count' => 0]);
        }
        return response()->json(['count' => $q->count()]);
    }

    /**
     * Crédit wallet (libération du séquestre) ou compensation d'un payout
     * échoué. Montant toujours en centimes entiers côté API interne —
     * jamais de flottant. Avec clé d'idempotence : écriture ledger unique,
     * un rejeu (réponse perdue) ne recrédite jamais une seconde fois.
     */
    public function creditWallet(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        $data = $request->validate([
            'montant_centimes' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['nullable', 'string', 'max:191'],
            'nature' => ['nullable', 'in:credit,compensation'],
            'transaction_ref' => ['nullable', 'uuid'],
            'source_type' => ['nullable', 'string', 'max:50'],
            'source_id' => ['nullable', 'uuid'],
        ]);

        $montantFcfa = $this->centimesVersFcfa((int) $data['montant_centimes']);
        $cle = $data['idempotency_key'] ?? null;

        if ($cle === null) {
            // Sans clé, pas de trace ledger : conservé pour compatibilité,
            // aucun appelant du périmètre wallet ne l'utilise plus.
            User::whereKey($id)->increment('solde_portefeuille', $montantFcfa);

            return response()->json(['ok' => true, 'user_id' => $id, 'idempotent' => false]);
        }

        return DB::transaction(function () use ($id, $data, $montantFcfa, $cle) {
            /** @var User|null $user */
            $user = User::query()->lockForUpdate()->find($id);
            if ($user === null) {
                return response()->json(['message' => 'Utilisateur introuvable.'], 404);
            }

            $existante = WalletEcriture::query()->where('idempotency_key', $cle)->first();
            if ($existante !== null) {
                if ((string) $existante->user_id !== (string) $id) {
                    return response()->json(['message' => 'Clé d’idempotence déjà utilisée pour un autre compte.'], 409);
                }

                return response()->json(['ok' => true, 'user_id' => $id, 'idempotent' => true, 'ecriture_id' => $existante->id, 'solde_portefeuille' => (string) $user->solde_portefeuille]);
            }

            if ((int) $data['montant_centimes'] === 0) {
                // Aucune écriture possible (montant > 0) : crédit nul = no-op.
                return response()->json(['ok' => true, 'user_id' => $id, 'idempotent' => false, 'solde_portefeuille' => (string) $user->solde_portefeuille]);
            }

            User::whereKey($id)->increment('solde_portefeuille', $montantFcfa);
            $user->refresh();

            $compensation = ($data['nature'] ?? 'credit') === 'compensation';
            $ecriture = WalletEcriture::create([
                'user_id' => $id,
                'sens' => $compensation ? WalletEcriture::SENS_COMPENSATION : WalletEcriture::SENS_CREDIT,
                'montant' => $montantFcfa,
                'solde_apres' => (string) $user->solde_portefeuille,
                'transaction_ref' => $data['transaction_ref'] ?? null,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'idempotency_key' => $cle,
                'cle_compensation' => $compensation ? $cle : null,
            ]);

            return response()->json(['ok' => true, 'user_id' => $id, 'idempotent' => false, 'ecriture_id' => $ecriture->id, 'solde_portefeuille' => (string) $user->solde_portefeuille]);
        });
    }

    /**
     * Débit wallet atomique avant payout Mobile Money : le decrement est
     * conditionné au solde (une seule ligne, même transaction que
     * l'écriture ledger). Solde insuffisant → 422 sans écriture, la clé
     * reste réutilisable après recrédit. Rejeu même clé → écriture
     * existante, jamais de second débit.
     */
    public function debitWallet(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        $data = $request->validate([
            'montant_centimes' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:191'],
            'transaction_ref' => ['nullable', 'uuid'],
            'source_type' => ['nullable', 'string', 'max:50'],
            'source_id' => ['nullable', 'uuid'],
        ]);

        $montantFcfa = $this->centimesVersFcfa((int) $data['montant_centimes']);
        $cle = $data['idempotency_key'];

        return DB::transaction(function () use ($id, $data, $montantFcfa, $cle) {
            /** @var User|null $user */
            $user = User::query()->lockForUpdate()->find($id);
            if ($user === null) {
                return response()->json(['message' => 'Utilisateur introuvable.'], 404);
            }

            $existante = WalletEcriture::query()->where('idempotency_key', $cle)->first();
            if ($existante !== null) {
                if ((string) $existante->user_id !== (string) $id) {
                    return response()->json(['message' => 'Clé d’idempotence déjà utilisée pour un autre compte.'], 409);
                }

                return response()->json(['ok' => true, 'user_id' => $id, 'idempotent' => true, 'ecriture_id' => $existante->id, 'solde_portefeuille' => (string) $user->solde_portefeuille]);
            }

            // Débit conditionnel atomique : jamais de solde négatif, jamais
            // deux retraits sur la même tranche de solde.
            $debite = User::query()
                ->whereKey($id)
                ->where('solde_portefeuille', '>=', $montantFcfa)
                ->decrement('solde_portefeuille', $montantFcfa);

            if ($debite === 0) {
                return response()->json(['message' => 'Solde wallet insuffisant.', 'code' => 'solde_insuffisant'], 422);
            }

            $user->refresh();
            $ecriture = WalletEcriture::create([
                'user_id' => $id,
                'sens' => WalletEcriture::SENS_DEBIT,
                'montant' => $montantFcfa,
                'solde_apres' => (string) $user->solde_portefeuille,
                'transaction_ref' => $data['transaction_ref'] ?? null,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'idempotency_key' => $cle,
                'cle_compensation' => null,
            ]);

            return response()->json(['ok' => true, 'user_id' => $id, 'idempotent' => false, 'ecriture_id' => $ecriture->id, 'solde_portefeuille' => (string) $user->solde_portefeuille]);
        });
    }

    /** Centimes entiers → FCFA en chaîne décimale exacte (aucun flottant). */
    private function centimesVersFcfa(int $centimes): string
    {
        $signe = $centimes < 0 ? '-' : '';
        $absolu = abs($centimes);

        return $signe.intdiv($absolu, 100).'.'.str_pad((string) ($absolu % 100), 2, '0', STR_PAD_LEFT);
    }
}
