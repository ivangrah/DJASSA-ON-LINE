import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, ArrowLeftRight, CheckCircle2, ChevronLeft, ChevronRight, Clock3,
  MapPin, Minus, Navigation, Truck, Wallet,
} from 'lucide-react';
import { adminApi } from '../../lib/adminApi';
import { useToast } from '../../context/ToastContext';
import { ConfirmModal, EmptyState, Modal } from '../../components/ui';
import { PageHead, Panel, TinyBadge } from '../pro/ui';

/** Statuts métier d'une mission (constantes Livraison backend) + filtre ?statut=. */
const STATUTS_MISSION = {
  proposee: { label: 'Proposée', tone: 'amber' },
  acceptee: { label: 'Acceptée', tone: 'sky' },
  en_cours: { label: 'En cours', tone: 'dark' },
  livree: { label: 'Livrée', tone: 'green' },
  annulee: { label: 'Annulée', tone: 'gray' },
  refusee: { label: 'Refusée', tone: 'red' },
  echec: { label: 'Échec', tone: 'red' },
};

/** Marqueurs de correspondance du classement backend (panneau override). */
const CORRESPONDANCES = {
  residence: { label: 'Résidence', tone: 'green', icon: MapPin },
  zone: { label: 'Zone couverte', tone: 'amber', icon: Navigation },
  aucune: { label: 'Aucune correspondance', tone: 'gray', icon: Minus },
};

function formatZones(zones) {
  if (!Array.isArray(zones) || zones.length === 0) return '—';
  const joined = zones.map((z) => String(z).trim()).filter(Boolean).join(', ');
  return joined || '—';
}

function CorrespondanceBadge({ correspondance }) {
  const meta = CORRESPONDANCES[correspondance] ?? CORRESPONDANCES.aucune;
  const Icon = meta.icon;
  return (
    <TinyBadge tone={meta.tone}>
      <Icon size={16} aria-hidden="true" /> {meta.label}
    </TinyBadge>
  );
}

const FILTRES = [
  { id: '', label: 'Toutes' },
  ...Object.entries(STATUTS_MISSION).map(([id, meta]) => ({ id, label: meta.label })),
];

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('fr-FR');
}

/** Montant FCFA formaté fr-FR (le backend peut renvoyer chaîne décimale ou nombre). */
function formatFcfa(value) {
  if (value == null || value === '') return null;
  const amount = Number(value);
  if (Number.isNaN(amount)) return String(value);
  return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(amount)} FCFA`;
}

/** Message backend verbatim nettoyé (404 endpoint non déployé, 422, réseau…). */
function backendMessage(err, fallback) {
  const payload = err?.response?.data;
  if (payload?.errors) return Object.values(payload.errors).flat().join(' · ');
  return payload?.message ?? fallback;
}

/** Mission sans livreur = en attente d'attribution automatique (badge icône + texte). */
function StatutMissionBadge({ mission }) {
  if (!mission.livreur_id) {
    return (
      <TinyBadge tone="amber">
        <Clock3 size={16} aria-hidden="true" /> En attente d’attribution
      </TinyBadge>
    );
  }
  const meta = STATUTS_MISSION[mission.statut] ?? { label: mission.statut ?? '—', tone: 'gray' };
  return <TinyBadge tone={meta.tone}>{meta.label}</TinyBadge>;
}

function livreurLabel(mission) {
  if (!mission.livreur_id) return 'En attente d’attribution';
  return mission.livreur_prenom?.trim() || mission.prenom?.trim() || mission.livreur_nom?.trim() || 'Livreur assigné';
}

function communesLabel(mission) {
  const enl = mission.commune_enlevement?.trim();
  const dest = mission.commune_destination?.trim();
  if (enl && dest) return `${enl} → ${dest}`;
  if (dest) return `Destination : ${dest}`;
  if (enl) return `Enlèvement : ${enl}`;
  return 'Communes non renseignées';
}

export default function AdminMissionsLivreur() {
  const qc = useQueryClient();
  const toast = useToast();
  const [page, setPage] = useState(1);
  const [filtre, setFiltre] = useState('');
  const [selectedId, setSelectedId] = useState(null);
  const [overrideMission, setOverrideMission] = useState(null);
  const [ovCandidat, setOvCandidat] = useState(null);
  const [ovError, setOvError] = useState('');
  const [confirmOpen, setConfirmOpen] = useState(false);

  const { data, isLoading, isFetching, isError, error, refetch } = useQuery({
    queryKey: ['admin', 'missions-livreur', filtre, page],
    queryFn: async () => (await adminApi.livreurMissions({
      page,
      ...(filtre ? { statut: filtre } : {}),
    })).data,
    staleTime: 30_000,
  });

  // Enveloppe {data, meta} des listes admin voisines — repli tableau nu défensif.
  const body = data ?? {};
  const missions = Array.isArray(body.data) ? body.data : (Array.isArray(body) ? body : []);
  const meta = (body.meta ?? {});
  const currentPage = Number(meta.current_page ?? page);
  const lastPage = Number(meta.last_page ?? 1);
  const total = Number(meta.total ?? missions.length);

  // Override exceptionnel : classé sur la commune de destination de la mission
  // (commune_enlevement toujours null à ce jour côté backend).
  const ovDestination = overrideMission?.commune_destination?.trim() || '';
  const { data: candidatsData, isLoading: candidatsLoading, isFetching: candidatsFetching, isError: candidatsError, error: candidatsErr, refetch: refetchCandidats } = useQuery({
    queryKey: ['admin', 'livreur-candidats', ovDestination],
    queryFn: async () => (await adminApi.livreurMissionCandidats({
      ...(ovDestination ? { commune_destination: ovDestination } : {}),
    })).data,
    enabled: Boolean(overrideMission),
    staleTime: 30_000,
  });
  const candidats = Array.isArray(candidatsData?.data) ? candidatsData.data : [];

  const assignMutation = useMutation({
    mutationFn: ({ missionId, livreurId }) => adminApi.assignerMission(missionId, livreurId),
    onSuccess: async (res) => {
      const mission = res.data?.data ?? null;
      toast.success('Mission réassignée au livreur (override journalisé).');
      setConfirmOpen(false);
      setOverrideMission(null);
      setOvCandidat(null);
      if (mission?.id) setSelectedId(mission.id);
      await qc.invalidateQueries({ queryKey: ['admin', 'missions-livreur'] });
    },
    onError: (err) => {
      setOvError(backendMessage(err, 'Réassignation impossible.'));
      setConfirmOpen(false);
    },
  });

  const openOverride = (mission) => {
    setOverrideMission(mission);
    setOvCandidat(null);
    setOvError('');
    setConfirmOpen(false);
  };

  const closeOverride = () => {
    setOverrideMission(null);
    setOvCandidat(null);
    setOvError('');
    setConfirmOpen(false);
  };

  const confirmationMessage = ovCandidat && overrideMission ? [
    `Réassigner la mission « ${overrideMission.transaction_ref ?? '—'} » à ${ovCandidat.prenom?.trim() || 'ce livreur'} ?`,
    `Livreur actuel : ${livreurLabel(overrideMission)}`,
    ovDestination ? `Destination : ${ovDestination}` : '',
    ovDestination && ovCandidat.tarif_destination != null
      ? `Tarif destination figé : ${formatFcfa(ovCandidat.tarif_destination)}`
      : '',
    'Override exceptionnel journalisé — l’attribution automatique reste la règle.',
  ].filter(Boolean).join('\n') : '';

  const selected = missions.find((m) => m.id === selectedId) ?? null;
  const tarifSnapshot = selected ? formatFcfa(selected.tarif_snapshot_fcfa) : null;
  const historique = Array.isArray(selected?.historique) ? selected.historique : [];

  const detailRows = selected ? [
    { label: 'Statut', value: <StatutMissionBadge mission={selected} /> },
    { label: 'Livreur assigné', value: livreurLabel(selected) },
    { label: 'Commune d’enlèvement', value: selected.commune_enlevement?.trim() || 'Non exposée' },
    { label: 'Commune de destination', value: selected.commune_destination?.trim() || '—' },
    { label: 'Tarif snapshoté', value: tarifSnapshot || 'Non exposé par le backend' },
    { label: 'Créée le', value: formatDate(selected.created_at) },
    { label: 'Dernière mise à jour', value: formatDate(selected.updated_at) },
    ...(selected.motif_refus?.trim()
      ? [{ label: 'Motif de refus (livreur)', value: selected.motif_refus.trim() }]
      : []),
    ...(selected.motif_annulation?.trim()
      ? [{ label: 'Motif d’annulation', value: selected.motif_annulation.trim() }]
      : []),
  ] : [];

  return (
    <div className="space-y-5">
      <PageHead
        eyebrow="Administration"
        title="Missions livreur — Supervision"
        subtitle="Les missions sont attribuées automatiquement selon les zones et tarifs des livreurs. Supervision en lecture seule, avec réassignation exceptionnelle possible sur les missions proposées."
      />

      <div className="flex flex-wrap gap-2" role="group" aria-label="Filtrer par statut">
        {FILTRES.map((f) => (
          <button
            key={f.id || 'toutes'}
            type="button"
            aria-pressed={filtre === f.id}
            className={filtre === f.id ? 'pill-active' : 'pill-idle'}
            onClick={() => { setFiltre(f.id); setPage(1); setSelectedId(null); }}
          >
            {f.label}
          </button>
        ))}
      </div>

      <div className="grid gap-5 xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
        <Panel title="Missions" subtitle={`${total} mission(s)`}>
          {isLoading ? (
            <div className="space-y-3 py-4" aria-busy="true">
              <span className="sr-only">Chargement des missions…</span>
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
              icon={Truck}
              title="Impossible de charger les missions"
              hint={backendMessage(error, 'Le serveur est injoignable ou la requête a échoué. Réessayez dans un instant.')}
              action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
            />
          ) : missions.length === 0 ? (
            <EmptyState
              icon={Truck}
              title="Aucune mission"
              hint={filtre
                ? 'Aucune mission ne correspond à ce statut pour le moment.'
                : 'Aucune mission n’a encore été attribuée par le système.'}
            />
          ) : (
            <>
              <ul className="space-y-2">
                {missions.map((m) => {
                  const isSelected = m.id === selectedId;
                  const tarif = formatFcfa(m.tarif_snapshot_fcfa);
                  return (
                    <li key={m.id} className="flex items-stretch gap-2">
                      <button
                        type="button"
                        aria-pressed={isSelected}
                        onClick={() => setSelectedId(m.id)}
                        className={`flex min-h-[44px] min-w-0 flex-1 flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-[5px] px-3 py-2 text-left text-xs transition ${isSelected ? 'bg-djassa-red/10' : 'bg-djassa-cloud hover:bg-djassa-cloud/70'}`}
                      >
                        <span className="min-w-0">
                          <span className="block font-semibold [overflow-wrap:anywhere]">
                            {m.transaction_ref ?? 'Transaction —'}
                          </span>
                          <span className="block text-djassa-black/60 [overflow-wrap:anywhere]">
                            {livreurLabel(m)} · {communesLabel(m)}
                            {tarif ? ` · ${tarif}` : ''} · {formatDate(m.created_at)}
                          </span>
                        </span>
                        <StatutMissionBadge mission={m} />
                      </button>
                      {m.statut === 'proposee' && (
                        <button
                          type="button"
                          className="btn-outline btn-sm inline-flex shrink-0 items-center gap-1.5"
                          aria-label={`Réassigner la mission ${m.transaction_ref ?? ''} (override exceptionnel)`}
                          onClick={() => openOverride(m)}
                        >
                          <ArrowLeftRight size={16} aria-hidden="true" /> Réassigner
                        </button>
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
                  Page {currentPage} sur {lastPage} · {total} mission(s)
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

        <Panel
          title="Détail de la mission"
          subtitle={selected ? 'Attribution automatique par le système — override exceptionnel si proposée' : 'Sélectionnez une mission dans la liste'}
        >
          {!selected ? (
            <EmptyState
              icon={Truck}
              title="Aucune mission sélectionnée"
              hint="Choisissez une mission pour consulter son détail."
            />
          ) : (
            <div className="space-y-4">
              <dl className="grid gap-x-4 gap-y-3 sm:grid-cols-2">
                {detailRows.map((row) => (
                  <div key={row.label} className="min-w-0 rounded-[5px] bg-djassa-cloud px-3 py-2">
                    <dt className="text-xs font-bold uppercase tracking-wide text-djassa-black/50">{row.label}</dt>
                    <dd className="mt-0.5 text-sm font-semibold [overflow-wrap:anywhere]">{row.value}</dd>
                  </div>
                ))}
              </dl>

              {historique.length > 0 && (
                <div>
                  <h3 className="font-display text-base font-bold tracking-tight text-neutral-900">Historique des statuts</h3>
                  <ul className="mt-2 space-y-1.5">
                    {historique.map((h, i) => (
                      <li key={`${h.statut ?? 'statut'}-${i}`} className="flex flex-wrap items-center gap-2 text-xs text-djassa-black/70">
                        <span className="font-semibold [overflow-wrap:anywhere]">
                          {(STATUTS_MISSION[h.statut]?.label ?? h.statut ?? '—')}
                        </span>
                        <span>{formatDate(h.at ?? h.created_at)}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              {selected.statut === 'proposee' && (
                <div>
                  <button
                    type="button"
                    className="btn-outline btn-sm inline-flex items-center gap-1.5"
                    onClick={() => openOverride(selected)}
                  >
                    <ArrowLeftRight size={16} aria-hidden="true" /> Réassigner (exception)
                  </button>
                </div>
              )}

              <p className="flex items-start gap-1.5 text-xs text-djassa-black/60">
                <AlertTriangle size={16} aria-hidden="true" className="mt-0.5 shrink-0 text-djassa-red" />
                <span>
                  L’attribution est automatique selon les zones et tarifs des livreurs. La réassignation manuelle
                  (missions proposées uniquement) est un override exceptionnel et journalisé.
                </span>
              </p>
            </div>
          )}
        </Panel>
      </div>

      <Modal
        open={Boolean(overrideMission)}
        onClose={closeOverride}
        title="Réassigner la mission (override exceptionnel)"
        wide
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button
              type="button"
              onClick={closeOverride}
              className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition active:scale-[0.98]"
            >
              Fermer
            </button>
            <button
              type="button"
              disabled={!ovCandidat || assignMutation.isPending}
              onClick={() => setConfirmOpen(true)}
              className="min-h-[2.875rem] rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition disabled:opacity-60 active:scale-[0.98]"
            >
              Réassigner au candidat sélectionné
            </button>
          </div>
        )}
      >
        <div className="space-y-4">
          <p className="text-sm text-djassa-black/70">
            Mission <strong className="[overflow-wrap:anywhere]">{overrideMission?.transaction_ref}</strong>
            {ovDestination ? <> — destination <strong>{ovDestination}</strong></> : null}. Choisissez le livreur :
            le classement suit résidence, puis zones couvertes. L’override est journalisé.
          </p>

          {ovError && (
            <p role="alert" className="flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 text-xs font-semibold text-djassa-black">
              <AlertTriangle size={16} aria-hidden="true" className="mt-0.5 shrink-0 text-djassa-red" />
              <span className="[overflow-wrap:anywhere]">{ovError}</span>
            </p>
          )}

          {candidatsLoading || candidatsFetching ? (
            <div className="space-y-3 py-2" aria-busy="true">
              <span className="sr-only">Chargement des candidats…</span>
              {[0, 1].map((i) => (
                <div key={i} className="flex items-center gap-3">
                  <div className="skeleton h-11 w-11 shrink-0 rounded-[5px]" />
                  <div className="flex-1 space-y-2">
                    <div className="skeleton h-3 w-2/5" />
                    <div className="skeleton h-3 w-3/5" />
                  </div>
                </div>
              ))}
            </div>
          ) : candidatsError ? (
            <div className="space-y-2">
              <p role="alert" className="flex items-center gap-1.5 text-xs font-semibold text-djassa-black">
                <AlertTriangle size={16} aria-hidden="true" className="shrink-0 text-djassa-red" />
                {backendMessage(candidatsErr, 'Impossible de charger les candidats.')}
              </p>
              <button type="button" className="btn-outline btn-sm" onClick={() => refetchCandidats()}>Réessayer</button>
            </div>
          ) : candidats.length === 0 ? (
            <p className="text-xs text-djassa-black/60">Aucun candidat éligible pour cette destination — la mission reste attribuée automatiquement.</p>
          ) : (
            <ul className="space-y-2" aria-label="Candidats classés">
              {candidats.map((c) => {
                const sansTarif = Boolean(ovDestination) && c.tarif_destination == null;
                const estActuel = overrideMission?.livreur_id && c.livreur_id === overrideMission.livreur_id;
                const isChosen = ovCandidat?.livreur_id === c.livreur_id;
                const aideId = `ov-tarif-aide-${c.livreur_id}`;
                const disabled = sansTarif || estActuel;
                return (
                  <li key={c.livreur_id}>
                    <button
                      type="button"
                      aria-pressed={isChosen}
                      disabled={disabled}
                      aria-describedby={sansTarif ? aideId : undefined}
                      onClick={() => setOvCandidat(c)}
                      className={`flex min-h-[44px] w-full flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-[5px] px-3 py-2 text-left transition disabled:opacity-60 ${isChosen ? 'bg-djassa-red/10' : 'bg-djassa-cloud hover:bg-djassa-cloud/70'}`}
                    >
                      <span className="min-w-0">
                        <span className="flex flex-wrap items-center gap-2">
                          <span className="text-sm font-semibold [overflow-wrap:anywhere]">{c.prenom?.trim() || 'Livreur'}</span>
                          <CorrespondanceBadge correspondance={c.correspondance} />
                          {estActuel && <TinyBadge tone="outline">Livreur actuel</TinyBadge>}
                        </span>
                        <span className="mt-0.5 block text-xs text-djassa-black/60 [overflow-wrap:anywhere]">
                          Résidence : {c.commune_residence?.trim() || '—'} · Zones : {formatZones(c.zones_couvertes)}
                        </span>
                        {ovDestination && c.tarif_destination != null && (
                          <span className="mt-0.5 flex items-center gap-1.5 text-xs font-semibold text-djassa-black">
                            <Wallet size={16} aria-hidden="true" className="shrink-0" />
                            Tarif destination : {formatFcfa(c.tarif_destination)}
                          </span>
                        )}
                        {sansTarif && (
                          <span id={aideId} className="mt-0.5 flex items-center gap-1.5 text-xs font-semibold text-djassa-black">
                            <AlertTriangle size={16} aria-hidden="true" className="shrink-0 text-djassa-red" />
                            Aucun tarif actif pour cette destination — inéligible à l’override.
                          </span>
                        )}
                      </span>
                      {isChosen && <CheckCircle2 size={20} aria-hidden="true" className="shrink-0 text-djassa-red" />}
                    </button>
                  </li>
                );
              })}
            </ul>
          )}
        </div>
      </Modal>

      <ConfirmModal
        open={confirmOpen}
        title="Confirmer la réassignation"
        message={confirmationMessage}
        confirmLabel="Réassigner la mission"
        tone="default"
        loading={assignMutation.isPending}
        onConfirm={() => {
          if (overrideMission && ovCandidat) {
            assignMutation.mutate({ missionId: overrideMission.id, livreurId: ovCandidat.livreur_id });
          }
        }}
        onCancel={() => setConfirmOpen(false)}
      />
    </div>
  );
}
