<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\GoogleTokenRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\SelectPlanRequest;
use App\Http\Resources\AbonnementResource;
use App\Http\Resources\UserResource;
use App\Jobs\SendEmailOtp;
use App\Jobs\SendWelcomeEmail;
use App\Models\Abonnement;
use App\Models\User;
use App\Models\AdminMfaChallenge;
use App\Models\AdminMfaEnrollment;
use App\Models\AdminMfaRecoveryCode;
use App\Services\AdminMfaService;
use App\Services\CandidatureLivreurService;
use App\Services\EmailVerificationService;
use App\Services\GoogleTokenVerifier;
use App\Services\InternalApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AuthController extends Controller
{
    public function __construct(
        private readonly GoogleTokenVerifier $google,
        private readonly InternalApiClient $internal,
        private readonly \App\Services\AuditService $audit,
        private readonly CandidatureLivreurService $candidatures,
        private readonly EmailVerificationService $emailVerification,
        private readonly AdminMfaService $mfa,
    ) {
    }

    /** Émission unique : JWT HS256, TTL admin 12 h / autres 30 j dans exp (Lots 3-4). */
    private function issueToken(User $user): string
    {
        return app(\App\Services\AuthJwtService::class)->issue($user);
    }

    /** E-mail de bienvenue : jamais bloquant pour la création du compte. */
    private function envoyerBienvenue(User $user): void
    {
        try {
            SendWelcomeEmail::dispatch($user->email, (string) $user->nom)->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('[Auth] E-mail de bienvenue non mis en file', ['error' => $e->getMessage()]);
        }
    }

    private function respond(User $user, string $token, array $extra = []): JsonResponse    {
        // Cookie HttpOnly : le jeton n'est plus lisible par le JavaScript (mitigation XSS).
        // Le jeton reste aussi renvoyé en JSON pour les clients mobiles (Bearer).
        $cookie = cookie(
            'djassa_token', $token,
            60 * 24 * 7, '/', null,
            app()->environment('production'),
            true, false, 'Lax'
        );

        return response()->json(array_merge([
            'user' => UserResource::make($this->withBoutique($user)),
            'token' => $token,
            'token_type' => 'Bearer',
        ], $extra))->withCookie($cookie);
    }

    /** Enrichit la ressource sans relation Eloquent cross-base (API interne signée). */
    private function withBoutique(User $user): User
    {
        try {
            $user->boutiquePayload = $this->internal->getBoutiqueByUser($user->id);
        } catch (RuntimeException) {
            $user->boutiquePayload = null; // le catalogue n'est pas encore disponible
        }

        return $user;
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $wantsLivreur = (bool) ($data['souhaite_livreur'] ?? false);

        // Inscription « Je souhaite devenir livreur » : compte particulier,
        // candidature pending et OTP envoyé après commit, dans une seule transaction.
        $user = DB::transaction(function () use ($data, $wantsLivreur): User {
            $user = User::create([
                'nom' => $data['nom'],
                'email' => $data['email'],
                'telephone' => \App\Rules\TelephoneIvoirien::normaliser($data['telephone']),
                'password' => $data['password'],
                'ville' => $data['ville'] ?? 'Abidjan',
                'role' => User::ROLE_PARTICULIER,
                'plan_abonnement' => null, // onboarding obligatoire
            ]);

            if ($wantsLivreur) {
                $this->candidatures->create($user->id, [
                    'ville' => $data['ville'] ?? 'Abidjan',
                    'zone' => $data['zone'],
                    'photo' => $data['photo'] ?? null,
                ]);
                $otp = $this->emailVerification->issue($user->id);
                SendEmailOtp::dispatch($user->email, $otp)->afterCommit();
            }

            return $user;
        });

        // La candidature et le statut métier sont écrits dans la transaction :
        // rafraîchir le modèle pour que UserResource reflète l'état réel en base.
        $user->refresh();
        $this->envoyerBienvenue($user);

        return $this->respond($user, $this->issueToken($user));
    }

    /**
     * Hash bcrypt factice (mot de passe aléatoire jamais émis) : vérifié quand
     * le compte est absent ou sans mot de passe, pour que l'échec prenne le
     * même temps qu'un mot de passe faux (anti-énumération temporelle). Il ne
     * peut jamais authentifier : le succès exige un compte réel avec hash.
     */
    private const DUMMY_HASH = '$2y$12$KDkszTa74y.ahxVG9BvaOuZLBrys4VnQTKXNJ71OZoKMWSEVUPp1.';

    /**
     * Porte MFA admin (Lot 3) : aucun jeton Sanctum n'est émis avant le
     * challenge. Admin avec MFA active → {mfa_required, challenge_token} ;
     * sans enrôlement actif → (ré)enrôlement pending + challenge, secret
     * montré une seule fois. Retourne null pour les non-admins (flux
     * inchangé). À appeler APRÈS le refus compte suspendu.
     */
    private function adminMfaGate(User $user, Request $request): ?JsonResponse
    {
        if (! $user->isAdmin()) {
            return null;
        }
        // Interrupteur local de test (ADMIN_MFA_REQUIRED) : le défaut reste true,
        // seule une valeur explicite en environnement ignoré peut désactiver la porte.
        if (! config('services.admin_mfa.required', true)) {
            return null;
        }
        $enrollment = AdminMfaEnrollment::query()->where('user_id', $user->id)->first();
        [$token, $expires] = $this->mfa->createChallenge($user->id);

        if ($enrollment !== null && $enrollment->statut === 'active') {
            $this->audit->record('login_mfa_required', $user->id, $request);

            return response()->json([
                'mfa_required' => true,
                'challenge_token' => $token,
                'expires_at' => $expires->toIso8601String(),
            ]);
        }

        $secretBase32 = $this->mfa->generateSecretBase32();
        AdminMfaEnrollment::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'methode' => 'totp', 'statut' => 'pending',
                'secret_encrypted' => $this->mfa->encryptSecret($secretBase32),
                'last_used_step' => null, 'confirmed_at' => null, 'disabled_at' => null,
            ]
        );
        $this->audit->record('login_mfa_enrollment_required', $user->id, $request);

        return response()->json([
            'mfa_enrollment_required' => true,
            'challenge_token' => $token,
            'expires_at' => $expires->toIso8601String(),
            'otpauth_uri' => $this->mfa->otpauthUri($user->email, $secretBase32),
            'secret_base32' => $secretBase32,
        ]);
    }

    /** Échec MFA générique : tentatives persistées hors rollback, aucun détail qui fuite. */
    private function mfaEchec(AdminMfaChallenge $challenge): JsonResponse
    {
        $this->mfa->incrementerTentatives($challenge);

        return response()->json(['message' => 'Code invalide.'], 401);
    }

    /**
     * POST /auth/mfa/verify {challenge_token, code xor recovery_code} :
     * TOTP valide (anti-rejeu par pas) ou recovery à usage unique atomique
     * → jeton Sanctum normal. Sinon 401 générique, tentatives persistées.
     */
    public function mfaVerify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_token' => ['required', 'string', 'max:128'],
            'code' => ['nullable', 'string', 'max:32'],
            'recovery_code' => ['nullable', 'string', 'max:64'],
        ]);
        $hasCode = filled($data['code'] ?? null);
        $hasRecovery = filled($data['recovery_code'] ?? null);
        if ($hasCode === $hasRecovery) {
            return response()->json(['message' => 'Fournir exactement un code ou un code de récupération.'], 422);
        }

        $challenge = $this->mfa->challengeValide($data['challenge_token']);
        if ($challenge === null) {
            return response()->json(['message' => 'Code invalide.'], 401);
        }
        $user = User::query()->find($challenge->user_id);
        $enrollment = $user !== null
            ? AdminMfaEnrollment::query()->where('user_id', $user->id)->first() : null;
        if ($user === null || $user->statut !== 'actif' || ! $user->isAdmin()
            || $enrollment === null || $enrollment->statut !== 'active'
            || blank($enrollment->secret_encrypted)) {
            return $this->mfaEchec($challenge);
        }

        if ($hasCode) {
            $step = $this->mfa->verifyTotp(
                $this->mfa->decodeBase32($this->mfa->decryptSecret($enrollment->secret_encrypted)),
                (string) $data['code'],
                now()->timestamp
            );
            if ($step === null) {
                return $this->mfaEchec($challenge);
            }
            $ok = DB::transaction(function () use ($enrollment, $step): bool {
                $verrouille = AdminMfaEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
                if ($verrouille === null || $verrouille->statut !== 'active'
                    || ($verrouille->last_used_step !== null && $step <= (int) $verrouille->last_used_step)) {
                    return false; // anti-rejeu : pas déjà consommé
                }
                $verrouille->update(['last_used_step' => $step]);

                return true;
            });
            if (! $ok) {
                return $this->mfaEchec($challenge);
            }
        } elseif (! $this->mfa->consommerRecovery($enrollment->id, (string) $data['recovery_code'])) {
            return $this->mfaEchec($challenge);
        }

        if (! $this->mfa->consommer($challenge)) {
            return response()->json(['message' => 'Code invalide.'], 401);
        }
        $this->audit->record('login', $user->id, $request);

        return $this->respond($user, $this->issueToken($user));
    }

    /**
     * POST /auth/mfa/enroll/confirm {challenge_token, code} : active
     * l'enrôlement pending, génère 10 codes de recovery (montrés une seule
     * fois, stockés hachés), émet le jeton Sanctum normal.
     */
    public function mfaEnrollConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_token' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:32'],
        ]);
        $challenge = $this->mfa->challengeValide($data['challenge_token']);
        if ($challenge === null) {
            return response()->json(['message' => 'Code invalide.'], 401);
        }
        $user = User::query()->find($challenge->user_id);
        $enrollment = $user !== null
            ? AdminMfaEnrollment::query()->where('user_id', $user->id)->first() : null;
        if ($user === null || $user->statut !== 'actif' || ! $user->isAdmin()
            || $enrollment === null || $enrollment->statut !== 'pending'
            || blank($enrollment->secret_encrypted)) {
            return $this->mfaEchec($challenge);
        }
        $step = $this->mfa->verifyTotp(
            $this->mfa->decodeBase32($this->mfa->decryptSecret($enrollment->secret_encrypted)),
            (string) $data['code'],
            now()->timestamp
        );
        if ($step === null) {
            return $this->mfaEchec($challenge);
        }

        $codes = [];
        $ok = DB::transaction(function () use ($enrollment, $step, &$codes): bool {
            $verrouille = AdminMfaEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
            if ($verrouille === null || $verrouille->statut !== 'pending'
                || ($verrouille->last_used_step !== null && $step <= (int) $verrouille->last_used_step)) {
                return false;
            }
            $verrouille->update([
                'statut' => 'active', 'confirmed_at' => now(), 'last_used_step' => $step,
            ]);
            AdminMfaRecoveryCode::query()
                ->where('enrollment_id', $verrouille->id)->whereNull('used_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $codes = $this->mfa->genererCodesRecovery();
            foreach ($codes as $code) {
                $this->mfa->insererCodeRecovery($verrouille->id, $this->mfa->normaliserRecovery($code));
            }

            return true;
        });
        if (! $ok || ! $this->mfa->consommer($challenge)) {
            return $this->mfaEchec($challenge);
        }
        $this->audit->record('login', $user->id, $request);

        return $this->respond(
            $user,
            $this->issueToken($user),
            ['recovery_codes' => $codes]
        );
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();
        $passwordOk = Hash::check(
            $request->validated('password'),
            $user?->password ?? self::DUMMY_HASH
        );
        $suspendu = $user !== null && $user->statut !== 'actif';
        if (! $user || ! $user->password || ! $passwordOk || $suspendu) {
            $meta = ['email' => $request->validated('email')];
            if ($suspendu && $passwordOk) {
                $meta['motif'] = 'compte_suspendu';
            }
            $this->audit->record('login_failed', $user?->id, $request, $meta);
            return response()->json(['message' => 'Identifiants invalides.'], 401);
        }

        if (($gate = $this->adminMfaGate($user, $request)) !== null) {
            return $gate; // admin : challenge MFA avant tout jeton (Lot 3)
        }
        $this->audit->record('login', $user->id, $request);
        return $this->respond($user, $this->issueToken($user));
    }

    public function google(GoogleTokenRequest $request): JsonResponse
    {
        $data = $this->google->verify($request->validated('id_token'));
        if (! $data) {
            return response()->json(['message' => 'id_token Google invalide.'], 401);
        }

        $user = User::where('google_id', $data['sub'])->first()
            ?? User::where('email', $data['email'])->first();

        if ($user !== null && $user->statut !== 'actif') {
            $this->audit->record('login_failed', $user->id, $request, [
                'motif' => 'compte_suspendu', 'via' => 'google',
            ]);
            return response()->json(['message' => 'Identifiants invalides.'], 401);
        }

        if (! $user) {
            $user = User::create([
                'nom' => $data['name'] ?? explode('@', $data['email'])[0],
                'email' => $data['email'], 'google_id' => $data['sub'],
                'email_verified_at' => now(), 'role' => User::ROLE_PARTICULIER,
                'plan_abonnement' => null,
            ]);
            $this->envoyerBienvenue($user);
        } elseif (! $user->google_id) {
            $user->update(['google_id' => $data['sub']]);
        }

        // Google admin : même porte MFA qu'au login mot de passe (le jeton
        // Google ne contourne jamais le second facteur) ; le refus suspendu
        // ci-dessus reste appliqué avant tout flux MFA.
        if (($gate = $this->adminMfaGate($user, $request)) !== null) {
            return $gate;
        }
        $this->audit->record('login', $user->id, $request, ['via' => 'google']);
        return $this->respond($user, $this->issueToken($user));
    }

    /**
     * B1 : le choix « pro » ne crée qu'une INTENTION de paiement.
     * Aucun rôle vendeur_pro ni plan pro n'est accordé ici : l'activation
     * n'a lieu que sur payment.succeeded vérifié (event Redis → consumer).
     */
    public function selectPlan(SelectPlanRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isAdmin()) {
            return response()->json(['message' => 'Le compte administrateur n’est pas soumis au choix d’une offre.'], 422);
        }
        if ($user->statut_livreur === 'approved' || $user->isLivreur()) {
            // Lot 2 : l'exemption V1.3 est révoquée — un livreur approuvé doit
            // payer son abonnement livreur (POST /abonnements/upgrade
            // formule=livreur), le choix gratuit/pro ci-dessous ne s'applique
            // pas. Bloquer avant tout forceFill, sinon le rôle « livreur »
            // serait réinitialisé vers « particulier ».
            return response()->json([
                'message' => $user->hasActiveLivreurPlan()
                    ? 'Votre abonnement livreur est actif.'
                    : 'Finalisez le paiement de l’abonnement livreur pour exercer.',
                'code' => 'abonnement_livreur_requis',
            ], 422);
        }
        if ($user->hasChosenPlan()) {
            return response()->json(['message' => 'Votre offre est déjà choisie.'], 422);
        }

        $plan = $request->validated('plan');

        if ($plan === User::PLAN_PRO) {
            $abonnement = Abonnement::query()
                ->where('utilisateur_id', $user->id)
                ->where('formule', Abonnement::FORMULE_PRO)
                ->where('statut', Abonnement::STATUT_PENDING)
                ->latest()->first()
                ?? Abonnement::create([
                    'utilisateur_id' => $user->id, 'formule' => Abonnement::FORMULE_PRO,
                    'montant_fcfa' => Abonnement::PRIX_PRO, 'statut' => Abonnement::STATUT_PENDING,
                    'reference' => 'DJASSA-PRO-'.strtoupper(bin2hex(random_bytes(6))),
                ]);

            // Offre formelle gratuite jusqu'au paiement confirmé.
            $user->forceFill([
                'role' => User::ROLE_PARTICULIER,
                'plan_abonnement' => User::PLAN_GRATUIT,
                'abonnement_actif_jusqu_au' => null,
            ])->save();

            return response()->json([
                'message' => 'Finalisez le paiement Pro pour activer vos outils vendeur.',
                'user' => UserResource::make($this->withBoutique($user->refresh())),
                'abonnement' => (new AbonnementResource($abonnement))->resolve(),
                'redirect_to' => '/dashboard',
            ]);
        }

        $user->forceFill([
            'role' => User::ROLE_PARTICULIER,
            'plan_abonnement' => User::PLAN_GRATUIT,
            'abonnement_actif_jusqu_au' => null,
        ])->save();

        return response()->json([
            'message' => 'Votre offre gratuite est active.',
            'user' => UserResource::make($this->withBoutique($user->refresh())),
            'redirect_to' => '/dashboard',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => UserResource::make($this->withBoutique($request->user()))]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->audit->record('logout', (string) ($request->user()?->id ?? ''), $request);
        // Lot 4ter : révocation du jti de la session JWT courante (signature vérifiée).
        $bearer = (string) ($request->bearerToken() ?: $request->cookie('djassa_token') ?? '');
        if ($bearer !== '') {
            app(\App\Services\AuthJwtService::class)->revoke($bearer);
        }
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['message' => 'Déconnecté.'])
            ->withoutCookie('djassa_token');
    }
}
