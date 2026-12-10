<?php

namespace App\Http\Controllers;

use App\Http\Resources\AbonnementResource;
use App\Models\Abonnement;
use App\Models\AuditLog;
use App\Models\User;
use App\Rules\TelephoneIvoirien;
use App\Services\AuditService;
use App\Services\MaintenanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Super Dashboard Admin — utilisateurs, audit, maintenance, profil (base auth). */
class AdminController extends Controller
{
    private const USER_COLUMNS = ['id', 'nom', 'email', 'telephone', 'role', 'statut',
        'plan_abonnement', 'abonnement_actif_jusqu_au', 'verifie', 'created_at'];

    public function __construct(
        private readonly AuditService $audit,
        private readonly MaintenanceService $maintenance,
    ) {}

    /** Liste paginée des utilisateurs (règle 14 + 20 : select explicite). */
    public function users(Request $request): JsonResponse
    {
        $q = User::query()->select(self::USER_COLUMNS);
        if ($v = $request->string('q')->toString()) {
            $q->where(fn ($x) => $x->where('nom', 'ilike', "%$v%")->orWhere('email', 'ilike', "%$v%"));
        }
        if ($v = $request->string('role')->toString()) $q->where('role', $v);
        if ($v = $request->string('statut')->toString()) $q->where('statut', $v);
        $page = $q->latest()->paginate(20);

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    public function showUser(string $id): JsonResponse
    {
        $user = User::select(self::USER_COLUMNS)->findOrFail($id);
        return response()->json(['data' => $user]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'telephone' => ['nullable', 'string', new TelephoneIvoirien()],
            'role' => ['required', 'in:particulier,vendeur_pro,admin'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);
        if (array_key_exists('telephone', $data)) {
            $data['telephone'] = $data['telephone'] !== null ? TelephoneIvoirien::normaliser($data['telephone']) : null;
        }
        $user = User::create($data + ['statut' => 'actif', 'verifie' => true]);
        $this->audit->record('admin.user_created', $this->adminId($request), $request, ['user_id' => $user->id, 'role' => $user->role]);
        return response()->json(['data' => $user], 201);
    }

    public function updateUser(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $data = $request->validate([
            'nom' => ['sometimes', 'string', 'max:150'],
            'telephone' => ['sometimes', 'nullable', 'string', new TelephoneIvoirien()],
            'role' => ['sometimes', 'in:particulier,vendeur_pro,admin'],
            'statut' => ['sometimes', 'in:actif,suspendu'],
        ]);
        if (array_key_exists('telephone', $data)) {
            $data['telephone'] = $data['telephone'] !== null ? TelephoneIvoirien::normaliser($data['telephone']) : null;
        }
        $roleChange = isset($data['role']) && $data['role'] !== $user->role;
        $suspension = ($data['statut'] ?? null) === 'suspendu' && $user->statut !== 'suspendu';
        $user->update($data);
        if ($roleChange || $suspension) {
            // Effet immédiat : les anciens jetons (même mobile) perdent l'ancien rôle/statut.
            $user->tokens()->delete();
            app(\App\Services\AuthJwtService::class)->incrementerEpoch($user); // Lot 4ter : tous les JWT antérieurs révoqués
        }
        $this->audit->record('admin.user_updated', $this->adminId($request), $request, array_merge(
            ['user_id' => $id, 'changes' => array_keys($data)],
            array_intersect_key($data, ['role' => true, 'statut' => true])
        ));
        return response()->json(['data' => $user->select(self::USER_COLUMNS)->find($id)]);
    }

    /**
     * Octroi admin d'un forfait pro ou livreur (sans paiement).
     * Chaînage général : debut = fin future d'une ligne active même formule,
     * sinon now ; fin = debut + duree_mois. Pro sur livreur/admin : ligne
     * créée sans toucher role/plan (jamais de dégradation, cf. ConsumeAuthEvents).
     * Livreur : ni role ni plan touchés ; retry missions best-effort post-commit.
     */
    public function grantAbonnement(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'formule' => ['required', 'in:'.Abonnement::FORMULE_PRO.','.Abonnement::FORMULE_LIVREUR],
            'duree_mois' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $formule = $data['formule'];
        $duree = (int) ($data['duree_mois'] ?? 1);
        $user = User::findOrFail($id);

        if ($formule === Abonnement::FORMULE_LIVREUR && $user->statut_livreur !== 'approved') {
            return response()->json([
                'message' => 'Candidature livreur non approuvée : le paiement ne peut pas précéder l’approbation admin.',
                'code' => 'livreur_non_approuve',
            ], 422);
        }

        $prefixe = $formule === Abonnement::FORMULE_LIVREUR ? 'DJASSA-LIV-' : 'DJASSA-PRO-';
        $abonnement = DB::transaction(function () use ($user, $formule, $duree, $prefixe) {
            $now = now();
            $finActive = Abonnement::query()
                ->where('utilisateur_id', $user->id)
                ->where('formule', $formule)
                ->where('statut', Abonnement::STATUT_ACTIVE)
                ->whereNotNull('fin_at')
                ->where('fin_at', '>', $now)
                ->max('fin_at');
            $debut = $finActive !== null ? \Illuminate\Support\Carbon::parse($finActive) : $now;
            if ($debut->lessThanOrEqualTo($now)) {
                $debut = $now;
            }
            $fin = $debut->copy()->addMonths($duree);

            $abonnement = Abonnement::create([
                'utilisateur_id' => $user->id,
                'formule' => $formule,
                'montant_fcfa' => Abonnement::prixPour($formule),
                'statut' => Abonnement::STATUT_ACTIVE,
                'reference' => $prefixe.strtoupper(bin2hex(random_bytes(6))),
                'debut_at' => $debut,
                'fin_at' => $fin,
                'cancelled_at' => null,
            ]);

            if ($formule === Abonnement::FORMULE_PRO
                && ! in_array($user->role, [User::ROLE_LIVREUR, User::ROLE_ADMIN], true)) {
                $user->forceFill([
                    'plan_abonnement' => User::PLAN_PRO,
                    'role' => User::ROLE_VENDEUR_PRO,
                    'abonnement_actif_jusqu_au' => $fin,
                ])->save();
            }

            return $abonnement;
        });

        if ($formule === Abonnement::FORMULE_LIVREUR) {
            try {
                app(\App\Services\MissionLivreurService::class)
                    ->retenterMissionsEnAttentePourLivreur((string) $user->id);
            } catch (\Throwable $e) {
                Log::warning('[Admin] Retry missions livreur échoué après octroi admin', [
                    'user_id' => $user->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        $this->audit->record('admin.plan_granted', $this->adminId($request), $request, [
            'user_id' => $user->id,
            'formule' => $formule,
            'duree_mois' => $duree,
            'fin_at' => $abonnement->fin_at?->toIso8601String(),
        ]);

        return response()->json(['data' => [
            'abonnement' => AbonnementResource::make($abonnement->fresh())->resolve(),
            'user' => User::select(self::USER_COLUMNS)->findOrFail($user->id),
        ]], 201);
    }

    /** Suppression sécurisée : impossible de supprimer un admin. */
    public function destroyUser(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        abort_if($user->role === 'admin', 422, 'Un compte administrateur ne peut pas être supprimé.');
        $user->tokens()->delete();
        $user->delete();
        $this->audit->record('admin.user_deleted', $this->adminId($request), $request, ['user_id' => $id]);
        return response()->json(['deleted' => true]);
    }

    /** Réinitialisation d'urgence : mot de passe temporaire bcrypt (règle : hachage fort). */
    public function resetPassword(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $temporary = Str::password(12);
        $user->update(['password' => Hash::make($temporary)]);
        $user->tokens()->delete();
        app(\App\Services\AuthJwtService::class)->incrementerEpoch($user); // Lot 4ter
        $this->audit->record('admin.password_reset', $this->adminId($request), $request, ['user_id' => $id]);
        return response()->json([
            'temporary_password' => $temporary,
            'message' => 'Mot de passe réinitialisé. Transmettez-le au utilisateur par canal sécurisé.',
        ]);
    }

    /** Profil de l'admin connecté. */
    public function profile(Request $request): JsonResponse
    {
        $user = $request->user() ?? User::where('email', 'admin@djassa.ci')->firstOrFail();
        return response()->json(['data' => $user->select(self::USER_COLUMNS)->find($user->id)]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user() ?? User::where('email', 'admin@djassa.ci')->firstOrFail();
        $data = $request->validate([
            'nom' => ['sometimes', 'string', 'max:150'],
            'email' => ['sometimes', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'telephone' => ['sometimes', 'nullable', 'string', new TelephoneIvoirien()],
            'password' => ['sometimes', 'string', 'min:8', 'max:255'],
            'current_password' => ['required_with:password', 'string', 'max:255'],
        ]);
        if (array_key_exists('telephone', $data)) {
            $data['telephone'] = $data['telephone'] !== null ? TelephoneIvoirien::normaliser($data['telephone']) : null;
        }
        if (isset($data['password'])) {
            // P1-6 : changement de mot de passe authentifié par le courant,
            // puis révocation de tous les AUTRES jetons de l'admin.
            if (! Hash::check((string) ($data['current_password'] ?? ''), $user->password)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'current_password' => 'Le mot de passe courant est incorrect.',
                ]);
            }
            $data['password'] = Hash::make($data['password']);
        }
        unset($data['current_password']);
        $changementMotDePasse = isset($data['password']);
        $user->update($data);
        if ($changementMotDePasse) {
            $jetonCourant = $request->user()?->currentAccessToken();
            $user->tokens()
                ->when($jetonCourant?->id, fn ($q) => $q->whereKeyNot($jetonCourant->id))
                ->delete();
            // Lot 4ter P1-6 : l'epoch révoque aussi le JWT courant (indistinguable
            // par session) — on réémet immédiatement un JWT de session courante.
            app(\App\Services\AuthJwtService::class)->incrementerEpoch($user);
            $nouveauToken = app(\App\Services\AuthJwtService::class)->issue($user->fresh());
        }
        $this->audit->record('admin.profile_updated', $user->id, $request, ['changes' => array_keys($data)]);
        $reponse = response()->json([
            'data' => $user->select(self::USER_COLUMNS)->find($user->id),
            ...($changementMotDePasse ? ['token' => $nouveauToken] : []),
        ]);
        if ($changementMotDePasse) {
            $reponse->cookie('djassa_token', $nouveauToken, 60 * 24 * 7, '/', null, app()->environment('production'), true, false, 'Lax');
        }

        return $reponse;
    }

    /** Bascule / mise à jour Mode Maintenance (Redis) + audit. */
    public function maintenance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'message' => ['required_if:enabled,true', 'nullable', 'string', 'max:500'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10080'],
        ]);
        $adminId = $this->adminId($request);
        $state = $data['enabled']
            ? $this->maintenance->enable((string) ($data['message'] ?? ''), $data['duration_minutes'] ?? null, $adminId)
            : $this->maintenance->disable($adminId);
        $this->audit->record('admin.maintenance_toggle', $adminId, $request, [
            'enabled' => $data['enabled'],
            'duration_minutes' => $data['duration_minutes'] ?? null,
        ]);
        return response()->json(['data' => $state, 'message' => 'Mode maintenance mis à jour.']);
    }

    public function maintenanceState(): JsonResponse
    {
        return response()->json(['data' => $this->maintenance->state()]);
    }

    /** Journal d'audit paginé. */
    public function audit(Request $request): JsonResponse
    {
        $q = AuditLog::query()->select(['id', 'user_id', 'action', 'ip', 'meta', 'created_at']);
        if ($v = $request->string('action')->toString()) $q->where('action', $v);
        if ($v = $request->string('user_id')->toString()) $q->where('user_id', $v);
        $page = $q->latest()->paginate(20);
        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    private function adminId(Request $request): ?string
    {
        // Acteur prouvé par le jeton Sanctum ; l'en-tête gateway n'est qu'un repli.
        return (string) ($request->user()?->id ?? '') ?: (string) $request->header('X-User-Id', '');
    }
}
