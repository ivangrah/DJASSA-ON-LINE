<?php

namespace App\Services;

use App\Enums\StatutCandidatureLivreur as Statut;
use App\Models\CandidatureLivreur;
use App\Models\CandidatureLivreurHistorique;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Candidatures livreur : création idempotente, transitions strictly contrôlées,
 * historique conservé et audit. `users.statut` (actif|suspendu) n'est jamais modifié.
 */
class CandidatureLivreurService
{
    private const COLUMNS = ['id', 'user_id', 'statut', 'ville', 'zone', 'photo', 'motif_rejet',
        'reviewed_at', 'reviewed_by', 'statut_precedent', 'motif_annulation', 'created_at', 'updated_at'];

    private const TRANSITIONS = [
        Statut::PENDING => [Statut::APPROVED, Statut::REJECTED, Statut::SUSPENDED],
        Statut::APPROVED => [Statut::SUSPENDED],
        Statut::SUSPENDED => [Statut::APPROVED],
        Statut::REJECTED => [],
    ];

    public function __construct(private readonly AuditService $audit, private readonly MissionLivreurService $missions) {}

    public function forUser(string $userId): ?CandidatureLivreur
    {
        return CandidatureLivreur::select(self::COLUMNS)->where('user_id', $userId)->latest()->first();
    }

    /** Création idempotente : une seule candidature active par utilisateur. */
    public function create(string $userId, array $data): CandidatureLivreur
    {
        return DB::transaction(function () use ($userId, $data): CandidatureLivreur {
            $user = User::select(['id', 'role', 'statut_livreur'])->findOrFail($userId);
            if ($user->role === User::ROLE_LIVREUR) {
                throw ValidationException::withMessages(['candidature' => 'Ce compte est déjà livreur.']);
            }

            $active = CandidatureLivreur::where('user_id', $userId)
                ->whereIn('statut', Statut::ACTIFS)->lockForUpdate()->first();
            if ($active !== null) {
                return $active;
            }

            $candidature = CandidatureLivreur::create([
                'user_id' => $userId,
                'statut' => Statut::PENDING,
                'ville' => $data['ville'] ?? 'Abidjan',
                'zone' => $data['zone'],
                'photo' => $data['photo'] ?? null,
            ]);
            $user->forceFill(['statut_livreur' => Statut::PENDING])->save();
            $this->history($candidature, null, Statut::PENDING, null, null, null);

            return $candidature;
        });
    }

    /** Transition administrative : approuver/refuser/suspendre/réactiver. */
    public function transition(
        CandidatureLivreur $candidature,
        string $target,
        ?string $motif,
        ?string $adminId,
        ?Request $request = null
    ): CandidatureLivreur {
        return DB::transaction(function () use ($candidature, $target, $motif, $adminId, $request): CandidatureLivreur {
            /** @var CandidatureLivreur $candidature */
            $candidature = CandidatureLivreur::where('id', $candidature->id)->lockForUpdate()->firstOrFail();
            if ($candidature->statut === $target) {
                return $candidature; // idempotence de l'action admin
            }

            $from = $candidature->statut;
            if (! in_array($target, self::TRANSITIONS[$from] ?? [], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Transition « $from → $target » interdite (statut terminal ou non autorisé).",
                ]);
            }
            if (in_array($target, [Statut::REJECTED, Statut::SUSPENDED], true) && blank($motif)) {
                throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour ce changement de statut.']);
            }

            $update = [
                'statut' => $target,
                'statut_precedent' => $from,
                'reviewed_at' => now(),
                'reviewed_by' => $adminId,
                'motif_rejet' => $target === Statut::REJECTED ? $motif : null,
                'motif_annulation' => $target === Statut::SUSPENDED ? $motif : null,
            ];
            $candidature->update($update);

            $user = User::select(['id', 'role', 'statut', 'statut_livreur'])->findOrFail($candidature->user_id);
            $user->forceFill(['statut_livreur' => $target]);
            if ($target === Statut::APPROVED) {
                $user->forceFill(['role' => User::ROLE_LIVREUR]); // promotion après validation admin
            } elseif ($target === Statut::REJECTED && $user->role === User::ROLE_LIVREUR) {
                $user->forceFill(['role' => User::ROLE_PARTICULIER]);
            }
            $user->save(); // users.statut volontairement intact

            if ($target === Statut::SUSPENDED) {
                $this->missions->annulerMissions((string) $candidature->user_id, (string) $motif);
            }

            $this->history($candidature, $from, $target, $motif, $target === Statut::SUSPENDED ? $motif : null, $adminId);
            $this->audit->record('admin.livreur.'.$target, $adminId, $request, [
                'candidature_id' => $candidature->id,
                'user_id' => $candidature->user_id,
                'statut_precedent' => $from,
                'motif' => $motif,
            ]);

            return $candidature->refresh();
        });
    }

    private function history(
        CandidatureLivreur $candidature,
        ?string $from,
        string $to,
        ?string $motif,
        ?string $motifAnnulation,
        ?string $adminId
    ): void {
        CandidatureLivreurHistorique::create([
            'candidature_id' => $candidature->id,
            'statut_precedent' => $from,
            'statut_nouveau' => $to,
            'motif' => $motif,
            'motif_annulation' => $motifAnnulation,
            'admin_id' => $adminId,
            'created_at' => now(),
        ]);
    }

}
