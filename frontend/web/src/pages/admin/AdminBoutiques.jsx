import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { BadgeCheck, Ban, ChevronLeft, ChevronRight, Lock, Search, Store, Trash2, Unlock, Wallet } from 'lucide-react';
import { adminApi } from '../../lib/adminApi';
import { formatFCFA } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { ConfirmModal, EmptyState } from '../../components/ui';
import { PageHead, Panel, StatCard } from '../pro/ui';

export default function AdminBoutiques() {
  const toast = useToast();
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [qInput, setQInput] = useState('');
  const [q, setQ] = useState('');
  const [verifieFilter, setVerifieFilter] = useState('');
  const [busyId, setBusyId] = useState(null);
  const [deleteTarget, setDeleteTarget] = useState(null);

  // Recherche débouncée (~300 ms) avant appel API, puis retour page 1.
  useEffect(() => {
    const t = window.setTimeout(() => { setQ(qInput.trim()); setPage(1); }, 300);
    return () => window.clearTimeout(t);
  }, [qInput]);

  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['admin', 'boutiques', 'page', page, q, verifieFilter],
    queryFn: async () => (await adminApi.boutiques({
      page,
      q: q || undefined,
      verifie: verifieFilter === '' ? undefined : verifieFilter,
    })).data,
    staleTime: 30_000,
  });

  const { data: financesData } = useQuery({
    queryKey: ['admin', 'finances'],
    queryFn: async () => (await adminApi.finances()).data,
    staleTime: 30_000,
    retry: false,
  });

  const body = data ?? {};
  const boutiques = Array.isArray(body.data) ? body.data : [];
  const meta = body.meta ?? {};
  const currentPage = Number(meta.current_page ?? page);
  const lastPage = Number(meta.last_page ?? 1);
  const total = Number(meta.total ?? boutiques.length);
  const totaux = financesData?.totaux ?? null;

  const apiError = (err, fallback) => {
    const dataErr = err?.response?.data;
    if (dataErr?.errors) {
      const first = Object.values(dataErr.errors)[0];
      if (Array.isArray(first) && first[0]) return first[0];
    }
    return dataErr?.message || fallback;
  };

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ['admin', 'boutiques'] });
    qc.invalidateQueries({ queryKey: ['admin', 'finances'] });
  };

  const toggleVerifie = async (b) => {
    setBusyId(b.id);
    try {
      await adminApi.updateBoutique(b.id, { verifie: !b.verifie });
      toast.success(b.verifie ? `Vérification retirée pour « ${b.nom_boutique} ».` : `« ${b.nom_boutique} » est désormais vérifiée.`);
      invalidate();
    } catch (err) {
      toast.error(apiError(err, 'Mise à jour de la vérification impossible.'));
    } finally {
      setBusyId(null);
    }
  };

  const toggleActive = async (b) => {
    setBusyId(b.id);
    try {
      await adminApi.updateBoutique(b.id, { is_active: !b.is_active });
      toast.success(b.is_active ? `Boutique « ${b.nom_boutique} » désactivée.` : `Boutique « ${b.nom_boutique} » réactivée.`);
      invalidate();
    } catch (err) {
      toast.error(apiError(err, 'Changement d\'état impossible.'));
    } finally {
      setBusyId(null);
    }
  };

  const confirmerSuppression = async () => {
    if (!deleteTarget) return;
    setBusyId(deleteTarget.id);
    try {
      await adminApi.deleteBoutique(deleteTarget.id);
      toast.success(`Boutique « ${deleteTarget.nom_boutique} » supprimée.`);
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
      <PageHead eyebrow="Administration" title="Boutiques & Modération" subtitle="Supervision des boutiques Pro : vérification, activation et suppression." />

      <div className="grid gap-3 sm:grid-cols-3">
        <StatCard icon={Wallet} label="CA total" value={totaux ? formatFCFA(totaux.chiffre_affaires ?? 0) : '—'} tone="red" />
        <StatCard icon={Lock} label="Fonds bloqués" value={totaux ? formatFCFA(totaux.fonds_held ?? 0) : '—'} tone="ink" />
        <StatCard icon={Unlock} label="Fonds libérés" value={totaux ? formatFCFA(totaux.fonds_released ?? 0) : '—'} tone="ink" />
      </div>

      <Panel title="Boutiques" subtitle={`${total} boutique(s)`}>
        <div className="mb-4 flex flex-wrap items-center gap-2">
          <label className="relative min-w-[220px] flex-1">
            <span className="sr-only">Rechercher une boutique par nom</span>
            <Search size={18} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-djassa-black/35" aria-hidden="true" />
            <input
              value={qInput}
              onChange={(e) => setQInput(e.target.value)}
              className="min-h-[2.875rem] w-full rounded-[5px] border-none bg-djassa-cloud py-2.5 pl-10 pr-4 text-sm font-sans"
              placeholder="Rechercher par nom…"
            />
          </label>
          <label className="inline-flex items-center gap-2 text-xs font-semibold text-neutral-700">
            Vérification
            <select
              value={verifieFilter}
              onChange={(e) => { setVerifieFilter(e.target.value); setPage(1); }}
              className="min-h-[2.875rem] rounded-[5px] border-none bg-djassa-cloud px-3 py-2.5 text-sm font-sans"
            >
              <option value="">Toutes</option>
              <option value="true">Vérifiées</option>
              <option value="false">En attente</option>
            </select>
          </label>
        </div>

        {isLoading ? (
          <div className="space-y-3 py-4" aria-busy="true">
            <span className="sr-only">Chargement des boutiques…</span>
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
            icon={Store}
            title="Impossible de charger les boutiques"
            hint="Le service catalogue a refusé la requête ou est injoignable. Réessayez dans un instant."
            action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
          />
        ) : boutiques.length === 0 ? (
          <EmptyState
            icon={Store}
            title="Aucune boutique"
            hint={q || verifieFilter ? 'Aucune boutique ne correspond à ce filtre.' : 'Les boutiques Pro apparaîtront ici dès leur création sur la plateforme.'}
          />
        ) : (
          <>
            <ul className="space-y-2">
              {boutiques.map((b) => {
                const busy = busyId === b.id;
                return (
                  <li key={b.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-[5px] bg-djassa-cloud px-3 py-3 text-xs">
                    <span className="min-w-0">
                      <span className="block font-semibold [overflow-wrap:anywhere]">{b.nom_boutique ?? b.nom ?? 'Sans nom'}</span>
                      <span className="block text-djassa-black/60">
                        {b.ville ?? '—'} · {b.verifie ? 'Vérifiée' : 'En attente'} · {b.is_active === false ? 'Inactive' : 'Active'}
                        {typeof b.total_ventes === 'number' ? ` · ${b.total_ventes} vente(s)` : ''}
                      </span>
                    </span>
                    <span className="flex flex-wrap items-center gap-2">
                      <button type="button" disabled={busy} onClick={() => toggleVerifie(b)} className={actionCls}>
                        <BadgeCheck size={16} className={b.verifie ? 'text-djassa-red' : 'text-djassa-black/50'} />
                        {b.verifie ? 'Retirer la vérification' : 'Vérifier'}
                      </button>
                      <button type="button" disabled={busy} onClick={() => toggleActive(b)} className={actionCls}>
                        <Ban size={16} className={b.is_active === false ? 'text-emerald-700' : 'text-djassa-red'} />
                        {b.is_active === false ? 'Réactiver' : 'Désactiver'}
                      </button>
                      {b.slug && (
                        <Link to={`/boutique/${b.slug}`} className={actionCls}>
                          Vitrine publique
                        </Link>
                      )}
                      <button
                        type="button"
                        disabled={busy}
                        onClick={() => setDeleteTarget(b)}
                        className="inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] px-3 py-2 font-sans text-xs font-extrabold text-djassa-red transition hover:bg-white active:scale-[0.98] disabled:opacity-60"
                      >
                        <Trash2 size={16} /> Supprimer
                      </button>
                    </span>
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
                Page {currentPage} sur {lastPage} · {total} boutique(s)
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
        title="Supprimer la boutique"
        message={deleteTarget ? `Supprimer la boutique « ${deleteTarget.nom_boutique ?? 'sélectionnée'} » ? Ses articles neufs ne seront plus vendables. Cette action est irréversible.` : ''}
        confirmLabel="Supprimer"
        loading={busyId !== null}
        onCancel={() => setDeleteTarget(null)}
        onConfirm={confirmerSuppression}
      />
    </div>
  );
}
