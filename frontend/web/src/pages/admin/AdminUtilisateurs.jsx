import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Ban, CheckCircle2, ChevronLeft, ChevronRight, RotateCcw, Sparkles, Trash2, Users } from 'lucide-react';
import { adminApi } from '../../lib/adminApi';
import { useToast } from '../../context/ToastContext';
import { useAuth } from '../../context/AuthContext';
import { ConfirmModal, EmptyState } from '../../components/ui';
import { PageHead, Panel } from '../pro/ui';

const ROLE_LABELS = {
  vendeur_pro: 'Vendeur Pro',
  particulier: 'Particulier',
  admin: 'Admin',
  livreur: 'Livreur',
};

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('fr-FR');
}

export default function AdminUtilisateurs() {
  const toast = useToast();
  const qc = useQueryClient();
  const { user: me } = useAuth();
  const [page, setPage] = useState(1);
  const [busyId, setBusyId] = useState(null);
  const [grantFormules, setGrantFormules] = useState({});
  const [deleteTarget, setDeleteTarget] = useState(null);
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['admin', 'users', 'page', page],
    queryFn: async () => (await adminApi.users({ page })).data,
    staleTime: 30_000,
  });

  const body = data ?? {};
  const users = Array.isArray(body.data) ? body.data : [];
  const meta = body.meta ?? {};
  const currentPage = Number(meta.current_page ?? page);
  const lastPage = Number(meta.last_page ?? 1);
  const total = Number(meta.total ?? users.length);

  const apiError = (err, fallback) => {
    const dataErr = err?.response?.data;
    if (dataErr?.errors) {
      const first = Object.values(dataErr.errors)[0];
      if (Array.isArray(first) && first[0]) return first[0];
    }
    return dataErr?.message || fallback;
  };

  const invalidate = () => qc.invalidateQueries({ queryKey: ['admin', 'users'] });

  // Suspendre révoque immédiatement les jetons de l'utilisateur côté backend.
  const toggleStatut = async (u) => {
    const prochain = u.statut === 'actif' ? 'suspendu' : 'actif';
    setBusyId(u.id);
    try {
      await adminApi.updateUser(u.id, { statut: prochain });
      toast.success(prochain === 'suspendu' ? `Compte de « ${u.nom ?? 'cet utilisateur'} » suspendu.` : `Compte de « ${u.nom ?? 'cet utilisateur'} » réactivé.`);
      invalidate();
    } catch (err) {
      toast.error(apiError(err, 'Changement de statut impossible.'));
    } finally {
      setBusyId(null);
    }
  };

  const resetPwd = async (u) => {
    setBusyId(u.id);
    try {
      const res = await adminApi.resetPassword(u.id);
      toast.success('Mot de passe réinitialisé.', { description: `Temporaire : ${res.data.temporary_password}` });
    } catch (err) {
      toast.error(apiError(err, 'Réinitialisation impossible.'));
    } finally {
      setBusyId(null);
    }
  };

  const grantPlan = async (u) => {
    const formule = grantFormules[u.id] ?? 'pro';
    setBusyId(u.id);
    try {
      await adminApi.grantAbonnement(u.id, { formule });
      toast.success(`Forfait ${formule === 'livreur' ? 'Livreur' : 'Pro'} octroyé à « ${u.nom ?? 'cet utilisateur'} ».`);
      invalidate();
    } catch (err) {
      toast.error(apiError(err, 'Octroi du forfait impossible.'));
    } finally {
      setBusyId(null);
    }
  };

  const confirmerSuppression = async () => {
    if (!deleteTarget) return;
    setBusyId(deleteTarget.id);
    try {
      await adminApi.deleteUser(deleteTarget.id);
      toast.success(`Utilisateur « ${deleteTarget.nom ?? 'sélectionné'} » supprimé.`);
      setDeleteTarget(null);
      invalidate();
    } catch (err) {
      toast.error(apiError(err, 'Suppression impossible.'));
    } finally {
      setBusyId(null);
    }
  };

  const actionCls = 'inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] bg-white px-3 py-2 font-sans text-xs font-extrabold text-djassa-black transition hover:bg-djassa-cloud active:scale-[0.98] disabled:opacity-60';

  return (
    <div className="space-y-5">
      <PageHead eyebrow="Administration" title="Utilisateurs" subtitle="Comptes de la plateforme (liste paginée, source backend)." />
      <Panel title="Utilisateurs" subtitle={`${total} compte(s) au total`}>
        {isLoading ? (
          <div className="space-y-3 py-4" aria-busy="true">
            <span className="sr-only">Chargement des utilisateurs…</span>
            {[0, 1, 2, 3].map((i) => (
              <div key={i} className="flex items-center gap-3">
                <div className="skeleton h-11 w-11 shrink-0 rounded-[5px]" />
                <div className="flex-1 space-y-2">
                  <div className="skeleton h-3 w-2/5" />
                  <div className="skeleton h-3 w-3/5" />
                </div>
              </div>
            ))}
          </div>
        ) : isError ? (
          <EmptyState
            icon={Users}
            title="Impossible de charger les utilisateurs"
            hint="Le serveur est injoignable ou la requête a échoué. Réessayez dans un instant."
            action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
          />
        ) : users.length === 0 ? (
          <EmptyState
            icon={Users}
            title="Aucun utilisateur"
            hint="Aucun compte ne correspond à cette page pour le moment."
          />
        ) : (
          <>
            <ul className="space-y-2">
              {users.map((u) => {
                const busy = busyId === u.id;
                // Garde UI : jamais d'action sur son propre compte ni sur un
                // compte admin (le backend refuse aussi la suppression, 422).
                const actionnable = u.id !== me?.id && u.role !== 'admin';
                return (
                  <li key={u.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-[5px] bg-djassa-cloud px-3 py-3 text-xs">
                    <span className="min-w-0">
                      <span className="block font-semibold [overflow-wrap:anywhere]">{u.nom ?? 'Sans nom'}</span>
                      <span className="block text-djassa-black/60 [overflow-wrap:anywhere]">{u.email ?? '—'}</span>
                      <span className="block font-DM-Sans text-djassa-black/60">
                        {ROLE_LABELS[u.role] ?? u.role ?? '—'} · {u.statut ?? '—'} · Plan {u.plan_abonnement ?? '—'} · {u.verifie ? 'Vérifié' : 'Non vérifié'} · Inscrit le {formatDate(u.created_at)}
                      </span>
                    </span>
                    {actionnable ? (
                      <span className="flex flex-wrap items-center gap-2">
                        <button type="button" disabled={busy} onClick={() => toggleStatut(u)} className={actionCls}>
                          {u.statut === 'actif'
                            ? <><Ban size={16} className="text-djassa-red" /> Suspendre</>
                            : <><CheckCircle2 size={16} className="text-emerald-700" /> Réactiver</>}
                        </button>
                        <button type="button" disabled={busy} onClick={() => resetPwd(u)} className={actionCls}>
                          <RotateCcw size={16} /> Reset mot de passe
                        </button>
                        <select
                          aria-label={`Formule à octroyer à ${u.nom ?? 'cet utilisateur'}`}
                          value={grantFormules[u.id] ?? 'pro'}
                          onChange={(e) => setGrantFormules((g) => ({ ...g, [u.id]: e.target.value }))}
                          className="min-h-[44px] rounded-[5px] border-none bg-white px-2.5 py-2 text-xs font-sans"
                        >
                          <option value="pro">Pro</option>
                          <option value="livreur">Livreur</option>
                        </select>
                        <button type="button" disabled={busy} onClick={() => grantPlan(u)} className={actionCls}>
                          <Sparkles size={16} className="text-djassa-red" /> Octroyer
                        </button>
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() => setDeleteTarget(u)}
                          className="inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] px-3 py-2 font-sans text-xs font-extrabold text-djassa-red transition hover:bg-white active:scale-[0.98] disabled:opacity-60"
                        >
                          <Trash2 size={16} /> Supprimer
                        </button>
                      </span>
                    ) : (
                      <span className="text-djassa-black/50">{u.id === me?.id ? 'Votre compte' : 'Compte admin protégé'}</span>
                    )}
                  </li>
                );
              })}
            </ul>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <button
                type="button"
                className="btn-outline btn-sm inline-flex items-center gap-1"
                disabled={currentPage <= 1 || isFetching}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
              >
                <ChevronLeft size={16} /> Précédent
              </button>
              <span className="text-xs text-djassa-black/60" aria-live="polite">
                Page {currentPage} sur {lastPage} · {total} utilisateur(s)
              </span>
              <button
                type="button"
                className="btn-outline btn-sm inline-flex items-center gap-1"
                disabled={currentPage >= lastPage || isFetching}
                onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
              >
                Suivant <ChevronRight size={16} />
              </button>
            </div>
          </>
        )}
      </Panel>

      <ConfirmModal
        open={deleteTarget !== null}
        title="Supprimer l'utilisateur"
        message={deleteTarget ? `Supprimer l'utilisateur « ${deleteTarget.nom ?? deleteTarget.email ?? 'sélectionné'} » ? Cette action est irréversible.` : ''}
        confirmLabel="Supprimer"
        loading={busyId !== null}
        onCancel={() => setDeleteTarget(null)}
        onConfirm={confirmerSuppression}
      />
    </div>
  );
}
