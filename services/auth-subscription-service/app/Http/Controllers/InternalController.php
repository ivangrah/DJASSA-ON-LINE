<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Livraison;
use App\Models\LivreurTarif;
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
    /**
     * Signature HMAC obligatoire sur le corps brut réel uniquement
     * (METHOD \n pathInfo \n corps). Aucun fallback : un header
     * `X-Gateway-Internal` seul ne suffit jamais, et une signature
     * calculée sur un corps vide/'[]'/'{}' est rejetée dès qu'un autre
     * corps est effectivement envoyé.
     */
    private function verify(Request $request): void
    {
        $key = config('services.internal.signing_key');
        abort_if(empty($key), 503);

        $signature = (string) $request->header('X-Djassa-Signature');
        abort_if($signature === '', 401, 'Signature interne manquante.');

        $expected = hash_hmac('sha256', $request->getMethod()."\n".$request->getPathInfo()."\n".$request->getContent(), $key);
        abort_unless(hash_equals($expected, $signature), 401, 'Signature interne invalide.');
    }

    /**
     * Garde du seul endpoint jwt/validate (appel en auth_request par la gateway,
     * qui ne peut pas signer en HMAC) : signature HMAC canonique OU secret dédié
     * X-Gateway-Validate-Secret (>= 32 caractères, égalité à temps constant).
     * Fail-closed si le secret est absent ou trop court. Ce secret n'ouvre
     * AUCUNE autre route interne : verify() reste exigée partout ailleurs.
     */
    private function verifyValidate(Request $request): void
    {
        $secret = (string) (config('services.internal.gateway_validate_secret') ?? '');
        $provided = (string) $request->header('X-Gateway-Validate-Secret');
        if (strlen($secret) >= 32 && $provided !== '' && hash_equals($secret, $provided)) {
            return;
        }

        $this->verify($request);
    }

    /** Validation JWT centrale pour le gateway : renvoie X-User-Id / X-User-Role. */
    public function validateJwt(Request $request): JsonResponse
    {
        $this->verifyValidate($request);

        // Token depuis l'en-tête Bearer (mobile/legacy) OU depuis le cookie HttpOnly (web).
        $token = $request->bearerToken() ?: $request->cookie('djassa_token');
        if (! $token) {
            return response()->json(['message' => 'Token manquant.'], 401);
        }

        // Lot 4 JWT : forme JWT → vérification stricte HS256 + compte relu en
        // base (suspension immédiate). Un JWT invalide ne retombe jamais sur
        // Sanctum. Les anciens jetons Sanctum restent acceptés (transition).
        $jwt = app(\App\Services\AuthJwtService::class);
        if ($jwt->estFormeJwt($token)) {
            $claims = $jwt->verify($token);
            $jwtUser = $claims !== null ? User::query()->find((string) $claims['sub']) : null;
            if ($jwtUser === null || $jwtUser->statut !== 'actif'
                || ! $jwt->estAccepte($claims, $jwtUser)) {
                return response()->json(['message' => 'Token invalide.'], 401);
            }

            return $this->signerIdentiteGateway(response()->json(['id' => $jwtUser->id, 'role' => $jwtUser->role])
                ->header('X-User-Id', (string) $jwtUser->id)
                ->header('X-User-Role', (string) $jwtUser->role)
                ->header('X-User-Plan', (string) $jwtUser->plan_abonnement), (string) $jwtUser->id, (string) $jwtUser->role);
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
        if ($user->statut !== 'actif') {
            // Suspension admin effective via la gateway (web + mobile) : réponse générique.
            return response()->json(['message' => 'Token invalide.'], 401);
        }

        $pat->forceFill(['last_used_at' => now()])->save();
        Log::debug('[JWT] token validé', ['user_id' => $user->id]);

        return $this->signerIdentiteGateway(response()->json(['id' => $user->id, 'role' => $user->role])
            ->header('X-User-Id', (string) $user->id)
            ->header('X-User-Role', (string) $user->role)
            ->header('X-User-Plan', (string) $user->plan_abonnement), (string) $user->id, (string) $user->role);
    }

    /**
     * A2 : si la clé Ed25519 de signature est configurée (env, ce service
     * uniquement), ajoute X-Identity-Ts / X-Identity-Signature (base64) sur
     * le canonique « djassa-identity-v1\n{id}\n{role}\n{ts} ». Sans clé ou
     * clé inexploitable : réponse inchangée (les services rejetteront alors
     * l'identité non signée) et journal sobre, jamais la clé ni la signature.
     */
    private function signerIdentiteGateway(JsonResponse $response, string $id, string $role): JsonResponse
    {
        $privateKeyB64 = (string) (config('services.gateway_identity.private_key') ?? '');
        if ($privateKeyB64 === '') {
            return $response;
        }

        $secretKey = function_exists('sodium_crypto_sign_detached')
            ? base64_decode($privateKeyB64, true)
            : false;
        if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            Log::warning('[gateway-identity] clé de signature inexploitable, réponse non signée');
            return $response;
        }

        $ts = time();
        $signature = sodium_crypto_sign_detached("djassa-identity-v1\n{$id}\n{$role}\n{$ts}", $secretKey);
        sodium_memzero($secretKey);

        return $response
            ->header('X-Identity-Ts', (string) $ts)
            ->header('X-Identity-Signature', base64_encode($signature));
    }

    /**
     * Adresses e-mail des comptes ACTIFS pour les campagnes admin (HMAC interne).
     * GET /internal/auth/users/emails?audience=all|vendeur_pro|particulier&page=N
     *
     * Pagination fixe de 50, seuls id et email sortent (jamais le mot de passe).
     * « all » = particulier + vendeur_pro + livreur : les comptes admin sont
     * exclus (équipe interne, jamais destinataires d'une campagne).
     */
    public function userEmails(Request $request): JsonResponse
    {
        $this->verify($request);

        $audience = (string) $request->query('audience', 'all');
        if (! in_array($audience, ['all', 'vendeur_pro', 'particulier'], true)) {
            return response()->json(['message' => 'Audience invalide.'], 422);
        }
        $page = max(1, (int) $request->query('page', 1));

        $query = User::query()
            ->where('statut', 'actif')
            ->whereNotNull('email')->where('email', '<>', '');

        if ($audience === 'vendeur_pro') $query->where('role', User::ROLE_VENDEUR_PRO);
        elseif ($audience === 'particulier') $query->where('role', User::ROLE_PARTICULIER);
        else $query->whereIn('role', [User::ROLE_PARTICULIER, User::ROLE_VENDEUR_PRO, User::ROLE_LIVREUR]);

        $pagines = $query->orderBy('id')->paginate(50, ['id', 'email'], 'page', $page);

        return response()->json([
            'data' => $pagines->items(),
            'meta' => [
                'current_page' => $pagines->currentPage(),
                'last_page' => $pagines->lastPage(),
                'total' => $pagines->total(),
            ],
        ]);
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
     * jamais de flottant. Clé d'idempotence OBLIGATOIRE (même contrat que
     * le débit) : écriture ledger unique dans la même transaction que le
     * crédit, un rejeu (réponse perdue) ne recrédite jamais une seconde
     * fois. Utilisateur absent → 404, aucun crédit silencieux.
     */
    public function creditWallet(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        $data = $request->validate([
            'montant_centimes' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:191'],
            'nature' => ['nullable', 'in:credit,compensation'],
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

    /**
     * Désignation auto lecture seule (lot livreur auto, appelée par l'escrow
     * AVANT création de TX) : POST /internal/livreur/designe-auto
     * {commune_destination requis, commune_enlevement?} → 200 {data: {livreur_id,
     * tarif_snapshot_fcfa}} du meilleur candidat éligible, 422 si aucun.
     * Aucune écriture : la mission sera créée ensuite avec ce livreur_id.
     */
    public function designeLivreurAuto(Request $request): JsonResponse
    {
        $this->verify($request);
        $data = $request->validate([
            'commune_destination' => ['required', 'string', 'max:100'],
            'commune_enlevement' => ['nullable', 'string', 'max:100'],
        ]);

        $designe = app(\App\Services\MissionLivreurService::class)->designerAutomatiquement(
            $data['commune_enlevement'] ?? null,
            $data['commune_destination']
        );
        if ($designe === null) {
            return response()->json(['message' => 'Aucun livreur disponible pour cette commune.', 'code' => 'livreur_auto_introuvable'], 422);
        }

        return response()->json(['data' => [
            'livreur_id' => $designe['livreur_id'],
            'tarif_snapshot_fcfa' => $designe['tarif_snapshot_fcfa'],
        ]]);
    }

    /**
     * Création SYSTÈME d'une mission (Lot 3, appelée par l'escrow au checkout
     * livraison) : POST /internal/livreur/missions {transaction_ref UUID,
     * commune_enlevement?, commune_destination?, livreur_id?} → livreur_id
     * présent : attribution explicite (attribuer, revalidée sous verrou) ;
     * absent : moteur d'attribution automatique existant. 201 si la ligne vient
     * d'être créée (proposee ou en_attente persistée), 200 si une ligne active
     * existait déjà pour cette transaction (idempotent, ligne gagnante).
     */
    public function creerMissionSysteme(Request $request): JsonResponse
    {
        $this->verify($request);
        $data = $request->validate([
            'transaction_ref' => ['required', 'uuid'],
            'commune_enlevement' => ['nullable', 'string', 'max:80'],
            'commune_destination' => ['nullable', 'string', 'max:80'],
            'livreur_id' => ['nullable', 'uuid'],
        ]);
        $avant = $this->missionActivePour($data['transaction_ref']);

        try {
            $service = app(\App\Services\MissionLivreurService::class);
            $mission = ! empty($data['livreur_id'])
                ? $service->attribuer(
                    $data['transaction_ref'],
                    $data['livreur_id'],
                    $data['commune_enlevement'] ?? null,
                    $data['commune_destination'] ?? null
                )
                : $service->creerAutomatique(
                    $data['transaction_ref'],
                    $data['commune_enlevement'] ?? null,
                    $data['commune_destination'] ?? null
                );
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            return response()->json(['message' => 'Transaction escrow introuvable.', 'code' => 'transaction_introuvable'], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'mission_en_conflit'], 409);
        } catch (RuntimeException) {
            return response()->json(['message' => 'Service escrow indisponible.', 'code' => 'escrow_indisponible'], 503);
        }

        return response()->json(['data' => [
            'id' => $mission->id,
            'statut' => $mission->statut,
            'livreur_id' => $mission->livreur_id,
            'mode_attribution' => 'automatique',
        ]], $avant !== null ? 200 : 201);
    }

    /**
     * Résolution interne d'une mission par transaction (Lot 3, conversion
     * COD escrow) : GET /internal/livreur/missions/par-transaction/{ref} —
     * même ligne active, sans contrôle de partie (signature HMAC exigée).
     */
    public function missionParTransaction(Request $request, string $transactionRef): JsonResponse
    {
        $this->verify($request);
        $mission = $this->missionActivePour($transactionRef);
        if ($mission === null) {
            return response()->json(['message' => 'Mission introuvable.', 'code' => 'mission_introuvable'], 404);
        }

        return response()->json(['data' => [
            'id' => $mission->id,
            'statut' => $mission->statut,
            'livreur_id' => $mission->livreur_id,
            'tarif_snapshot_fcfa' => $mission->tarif_snapshot_fcfa !== null ? (string) $mission->tarif_snapshot_fcfa : null,
            'commune_destination' => $mission->commune_destination,
        ]]);
    }

    /** Ligne active d'une transaction (unicité partielle : au plus une ; en_attente incluse). */
    private function missionActivePour(string $transactionRef): ?Livraison
    {
        return Livraison::query()
            ->where('transaction_ref', $transactionRef)
            ->whereNotIn('statut', [Livraison::STATUT_REFUSEE, Livraison::STATUT_ANNULEE])
            ->first();
    }

    /**
     * Tarif actif d'un livreur pour une commune (Lot 2.2, pour le lot escrow
     * suivant) : GET /internal/auth/livreur-tarifs/{livreur_id}?commune=…
     * Même signature interne HMAC que les autres endpoints /internal/*.
     * 200 {livreur_id, commune, montant_fcfa} · 404 tarif_introuvable · 422 commune absente.
     */
    public function livreurTarif(Request $request, string $livreurId): JsonResponse
    {
        $this->verify($request);
        $commune = trim((string) $request->query('commune', ''));
        if ($commune === '') {
            return response()->json(['message' => 'Paramètre commune requis.', 'code' => 'commune_requise'], 422);
        }
        $tarif = LivreurTarif::query()
            ->where('livreur_id', $livreurId)
            ->where('actif', true)
            ->whereRaw('LOWER(TRIM(commune)) = ?', [LivreurTarif::normaliserCommune($commune)])
            ->first();
        if ($tarif === null) {
            return response()->json(['message' => 'Aucun tarif actif pour cette commune.', 'code' => 'tarif_introuvable'], 404);
        }

        return response()->json([
            'livreur_id' => $livreurId,
            'commune' => $tarif->commune,
            'montant_fcfa' => (string) $tarif->montant_fcfa,
        ]);
    }

    /** Centimes entiers → FCFA en chaîne décimale exacte (aucun flottant). */
    private function centimesVersFcfa(int $centimes): string
    {
        $signe = $centimes < 0 ? '-' : '';
        $absolu = abs($centimes);

        return $signe.intdiv($absolu, 100).'.'.str_pad((string) ($absolu % 100), 2, '0', STR_PAD_LEFT);
    }
}
