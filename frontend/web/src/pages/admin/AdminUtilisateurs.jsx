import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, Users } from 'lucide-react';
import { adminApi } from '../../lib/adminApi';
import { EmptyState } from '../../components/ui';
import { PageHead, Panel } from '../pro/ui';

const ROLE_LABELS = {
  vendeur_pro: 'Vendeur Pro',
  particulier: 'Particulier',
  admin: 'Admin',
};

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('fr-FR');
}

export default function AdminUtilisateurs() {
  const [page, setPage] = useState(1);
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
              {users.map((u) => (
                <li key={u.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-[5px] bg-djassa-cloud px-3 py-2 text-xs">
                  <span className="min-w-0">
                    <span className="block font-semibold [overflow-wrap:anywhere]">{u.nom ?? 'Sans nom'}</span>
                    <span className="block text-djassa-black/60 [overflow-wrap:anywhere]">{u.email ?? '—'}</span>
                  </span>
                  <span className="font-DM-Sans text-djassa-black/60">
                    {ROLE_LABELS[u.role] ?? u.role ?? '—'} · {u.statut ?? '—'} · Plan {u.plan_abonnement ?? '—'} · {u.verifie ? 'Vérifié' : 'Non vérifié'} · Inscrit le {formatDate(u.created_at)}
                  </span>
                </li>
              ))}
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
    </div>
  );
}
