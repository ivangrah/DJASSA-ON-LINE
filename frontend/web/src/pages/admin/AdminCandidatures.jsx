import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, CheckCircle2, ChevronLeft, ChevronRight, Download, Eye,
  FileText, IdCard, ShieldCheck, XCircle,
} from 'lucide-react';
import { adminApi } from '../../lib/adminApi';
import { useToast } from '../../context/ToastContext';
import { ConfirmModal, EmptyState, Modal } from '../../components/ui';
import { PageHead, Panel, TinyBadge } from '../pro/ui';

/** Libellés + tons des statuts métier candidature (Enum StatutCandidatureLivreur backend). */
const STATUTS = {
  pending: { label: 'En attente', tone: 'amber' },
  approved: { label: 'Approuvée', tone: 'green' },
  rejected: { label: 'Rejetée', tone: 'red' },
  suspended: { label: 'Suspendue', tone: 'gray' },
};

const FILTRES = [
  { id: '', label: 'Toutes' },
  { id: 'pending', label: 'En attente' },
  { id: 'approved', label: 'Approuvées' },
  { id: 'rejected', label: 'Rejetées' },
  { id: 'suspended', label: 'Suspendues' },
];

const DOCUMENTS = [
  { type: 'piece_recto', label: 'Pièce d’identité — recto' },
  { type: 'piece_verso', label: 'Pièce d’identité — verso' },
  { type: 'photo', label: 'Photo du candidat' },
];

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('fr-FR');
}

function formatZones(zones) {
  if (!Array.isArray(zones) || zones.length === 0) return '—';
  const joined = zones.map((z) => String(z).trim()).filter(Boolean).join(', ');
  return joined || '—';
}

/** Message backend verbatim nettoyé (les erreurs blob arrivent en Blob JSON côté axios). */
async function backendMessage(err, fallback) {
  const payload = err?.response?.data;
  if (payload instanceof Blob) {
    try {
      const parsed = JSON.parse(await payload.text());
      if (parsed?.errors) return Object.values(parsed.errors).flat().join(' · ');
      return parsed?.message ?? fallback;
    } catch {
      return fallback;
    }
  }
  if (payload?.errors) return Object.values(payload.errors).flat().join(' · ');
  return payload?.message ?? fallback;
}

function StatutBadge({ statut }) {
  const meta = STATUTS[statut] ?? { label: statut ?? '—', tone: 'gray' };
  return <TinyBadge tone={meta.tone}>{meta.label}</TinyBadge>;
}

export default function AdminCandidatures() {
  const qc = useQueryClient();
  const toast = useToast();
  const [page, setPage] = useState(1);
  const [filtre, setFiltre] = useState('');
  const [selectedId, setSelectedId] = useState(null);
  const [docs, setDocs] = useState({});
  const [approving, setApproving] = useState(false);
  const [rejectOpen, setRejectOpen] = useState(false);
  const [motif, setMotif] = useState('');
  const [motifError, setMotifError] = useState('');
  const docsRef = useRef({});
  useEffect(() => { docsRef.current = docs; }, [docs]);
  useEffect(() => () => {
    Object.values(docsRef.current).forEach((doc) => { if (doc?.url) URL.revokeObjectURL(doc.url); });
  }, []);

  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['admin', 'candidatures', filtre, page],
    queryFn: async () => (await adminApi.livreurCandidatures({ page, ...(filtre ? { statut: filtre } : {}) })).data,
    staleTime: 30_000,
  });

  const body = data ?? {};
  const candidatures = Array.isArray(body.data) ? body.data : [];
  const meta = body.meta ?? {};
  const currentPage = Number(meta.current_page ?? page);
  const lastPage = Number(meta.last_page ?? 1);
  const total = Number(meta.total ?? candidatures.length);

  const selectedFromList = candidatures.find((c) => c.id === selectedId) ?? null;
  const { data: detailData } = useQuery({
    queryKey: ['admin', 'candidature', selectedId],
    queryFn: async () => (await adminApi.livreurCandidature(selectedId)).data,
    enabled: Boolean(selectedId),
    staleTime: 30_000,
  });
  const selected = detailData?.data ?? selectedFromList;

  const { data: historiqueData } = useQuery({
    queryKey: ['admin', 'candidature-historique', selectedId],
    queryFn: async () => (await adminApi.livreurCandidatureHistorique(selectedId)).data,
    enabled: Boolean(selectedId),
    staleTime: 30_000,
  });
  const historique = Array.isArray(historiqueData?.data) ? historiqueData.data : [];

  // Les objectURL des documents consultés sont révoquées au changement de sélection.
  const selectCandidature = (id) => {
    Object.values(docsRef.current).forEach((doc) => { if (doc?.url) URL.revokeObjectURL(doc.url); });
    setDocs({});
    setRejectOpen(false);
    setMotif('');
    setMotifError('');
    setSelectedId(id);
  };

  const refresh = async () => {
    await qc.invalidateQueries({ queryKey: ['admin', 'candidatures'] });
    await qc.invalidateQueries({ queryKey: ['admin', 'candidature', selectedId] });
    await qc.invalidateQueries({ queryKey: ['admin', 'candidature-historique', selectedId] });
  };

  const approveMutation = useMutation({
    mutationFn: (id) => adminApi.approveLivreurCandidature(id),
    onSuccess: async () => {
      toast.success('Candidature approuvée.');
      setApproving(false);
      await refresh();
    },
    onError: async (err) => {
      toast.error(await backendMessage(err, 'Approbation impossible.'));
      setApproving(false);
    },
  });

  const rejectMutation = useMutation({
    mutationFn: ({ id, motifValue }) => adminApi.rejectLivreurCandidature(id, { motif: motifValue }),
    onSuccess: async () => {
      toast.success('Candidature rejetée.');
      setRejectOpen(false);
      setMotif('');
      await refresh();
    },
    onError: async (err) => {
      toast.error(await backendMessage(err, 'Rejet impossible.'));
    },
  });

  const consulterDocument = async (type) => {
    if (!selected) return;
    setDocs((prev) => ({ ...prev, [type]: { status: 'loading' } }));
    try {
      const res = await adminApi.livreurCandidatureDocument(selected.id, type);
      const blob = res.data;
      const contentType = String(res.headers?.['content-type'] ?? blob?.type ?? '').toLowerCase();
      const url = URL.createObjectURL(blob);
      setDocs((prev) => ({ ...prev, [type]: { status: 'ready', url, contentType } }));
    } catch (err) {
      const message = await backendMessage(err, 'Document introuvable ou consultation refusée.');
      setDocs((prev) => ({ ...prev, [type]: { status: 'error', message } }));
    }
  };

  const submitReject = (e) => {
    e.preventDefault();
    const value = motif.trim();
    if (!value) {
      setMotifError('Le motif de refus est obligatoire.');
      return;
    }
    if (value.length > 500) {
      setMotifError('Le motif ne peut pas dépasser 500 caractères.');
      return;
    }
    setMotifError('');
    if (selected) rejectMutation.mutate({ id: selected.id, motifValue: value });
  };

  const vehicule = [selected?.vehicule_type, selected?.vehicule_immatriculation]
    .map((v) => (typeof v === 'string' ? v.trim() : ''))
    .filter(Boolean)
    .join(' · ');

  const champRows = selected ? [
    { label: 'Statut', value: selected.statut ? <StatutBadge statut={selected.statut} /> : '—' },
    { label: 'Commune de résidence', value: selected.commune_residence?.trim() || selected.ville?.trim() || '—' },
    { label: 'Zones couvertes', value: formatZones(selected.zones_couvertes) },
    { label: 'Véhicule', value: vehicule || '—' },
    { label: 'Téléphone Mobile Money', value: selected.telephone_mobile_money?.trim() || '—' },
    { label: 'Déposée le', value: formatDate(selected.created_at) },
    ...(selected.statut === 'rejected'
      ? [{ label: 'Motif de refus', value: selected.motif_refus?.trim() || selected.motif_rejet?.trim() || '—' }]
      : []),
  ] : [];

  return (
    <div className="space-y-5">
      <PageHead
        eyebrow="Administration"
        title="Candidatures livreur"
        subtitle="Vérification KYC des candidats livreurs : identité, photo, commune de résidence et zones couvertes."
      />

      <div className="flex flex-wrap gap-2" role="group" aria-label="Filtrer par statut">
        {FILTRES.map((f) => (
          <button
            key={f.id || 'toutes'}
            type="button"
            aria-pressed={filtre === f.id}
            className={filtre === f.id ? 'pill-active' : 'pill-idle'}
            onClick={() => { setFiltre(f.id); setPage(1); }}
          >
            {f.label}
          </button>
        ))}
      </div>

      <div className="grid gap-5 xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
        <Panel title="Candidatures" subtitle={`${total} candidature(s)`}>
          {isLoading ? (
            <div className="space-y-3 py-4" aria-busy="true">
              <span className="sr-only">Chargement des candidatures…</span>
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
              icon={IdCard}
              title="Impossible de charger les candidatures"
              hint="Le serveur est injoignable ou la requête a échoué. Réessayez dans un instant."
              action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
            />
          ) : candidatures.length === 0 ? (
            <EmptyState
              icon={IdCard}
              title="Aucune candidature"
              hint={filtre ? 'Aucune candidature ne correspond à ce statut pour le moment.' : 'Aucune candidature livreur déposée pour le moment.'}
            />
          ) : (
            <>
              <ul className="space-y-2">
                {candidatures.map((c) => {
                  const isSelected = c.id === selectedId;
                  return (
                    <li key={c.id}>
                      <button
                        type="button"
                        aria-pressed={isSelected}
                        onClick={() => selectCandidature(c.id)}
                        className={`flex min-h-[44px] w-full flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-[5px] px-3 py-2 text-left text-xs transition ${isSelected ? 'bg-djassa-red/10' : 'bg-djassa-cloud hover:bg-djassa-cloud/70'}`}
                      >
                        <span className="min-w-0">
                          <span className="block font-semibold [overflow-wrap:anywhere]">
                            {c.commune_residence?.trim() || c.ville?.trim() || 'Commune non renseignée'}
                          </span>
                          <span className="block text-djassa-black/60 [overflow-wrap:anywhere]">
                            {formatZones(c.zones_couvertes)} · {formatDate(c.created_at)}
                          </span>
                        </span>
                        <StatutBadge statut={c.statut} />
                      </button>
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
                  Page {currentPage} sur {lastPage} · {total} candidature(s)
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

        <Panel title="Détail de la candidature" subtitle={selected ? 'Champs KYC déclarés par le candidat' : 'Sélectionnez une candidature dans la liste'}>
          {!selected ? (
            <EmptyState
              icon={FileText}
              title="Aucune candidature sélectionnée"
              hint="Choisissez une candidature pour vérifier ses documents et décider."
            />
          ) : (
            <div className="space-y-5">
              <dl className="grid gap-x-4 gap-y-3 sm:grid-cols-2">
                {champRows.map((row) => (
                  <div key={row.label} className="min-w-0 rounded-[5px] bg-djassa-cloud px-3 py-2">
                    <dt className="text-xs font-bold uppercase tracking-wide text-djassa-black/50">{row.label}</dt>
                    <dd className="mt-0.5 text-sm font-semibold [overflow-wrap:anywhere]">{row.value}</dd>
                  </div>
                ))}
              </dl>

              <div>
                <h3 className="font-display text-base font-bold tracking-tight text-neutral-900">Documents KYC</h3>
                <p className="mt-1 flex items-center gap-1.5 text-xs text-djassa-black/60">
                  <ShieldCheck size={16} aria-hidden="true" className="shrink-0" />
                  Consultation journalisée dans l’audit administrateur à chaque ouverture.
                </p>
                <ul className="mt-3 space-y-3">
                  {DOCUMENTS.map(({ type, label }) => {
                    const doc = docs[type];
                    const isPdf = doc?.contentType?.includes('application/pdf');
                    const isImage = doc?.contentType?.startsWith('image/');
                    return (
                      <li key={type} className="rounded-[5px] bg-djassa-cloud px-3 py-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <span className="text-sm font-semibold [overflow-wrap:anywhere]">{label}</span>
                          {doc?.status !== 'loading' && (
                            <span className="flex flex-wrap gap-2">
                              <button
                                type="button"
                                className="btn-outline btn-sm inline-flex items-center gap-1.5"
                                onClick={() => consulterDocument(type)}
                              >
                                <Eye size={16} aria-hidden="true" /> {doc?.status === 'ready' ? 'Reconsulter' : 'Voir'}
                              </button>
                              {doc?.status === 'ready' && (
                                <a
                                  href={doc.url}
                                  download={type}
                                  className="btn-outline btn-sm inline-flex items-center gap-1.5"
                                >
                                  <Download size={16} aria-hidden="true" /> Télécharger
                                </a>
                              )}
                            </span>
                          )}
                        </div>
                        {doc?.status === 'loading' && (
                          <div className="mt-3" aria-busy="true">
                            <span className="sr-only">Chargement du document…</span>
                            <div className="skeleton h-40 w-full rounded-[5px]" />
                          </div>
                        )}
                        {doc?.status === 'error' && (
                          <p role="alert" className="mt-2 flex items-center gap-1.5 text-xs font-semibold text-djassa-black">
                            <AlertTriangle size={16} aria-hidden="true" className="shrink-0 text-djassa-red" />
                            {doc.message}
                          </p>
                        )}
                        {doc?.status === 'ready' && isPdf && (
                          <div className="mt-3 space-y-2">
                            <iframe
                              src={doc.url}
                              title={`${label} (PDF)`}
                              className="h-80 w-full rounded-[5px]"
                            />
                            <a
                              href={doc.url}
                              target="_blank"
                              rel="noreferrer"
                              className="inline-flex min-h-[44px] items-center gap-1.5 text-xs font-bold text-djassa-red"
                            >
                              <Eye size={16} aria-hidden="true" /> Ouvrir le PDF dans un nouvel onglet
                            </a>
                          </div>
                        )}
                        {doc?.status === 'ready' && isImage && (
                          <img
                            src={doc.url}
                            alt={label}
                            className="mt-3 max-h-80 w-full rounded-[5px] object-contain"
                          />
                        )}
                        {doc?.status === 'ready' && !isPdf && !isImage && (
                          <p className="mt-2 text-xs text-djassa-black/60">
                            Format non prévisualisable ici — utilisez « Télécharger ».
                          </p>
                        )}
                      </li>
                    );
                  })}
                </ul>
              </div>

              {selected.statut === 'pending' && (
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    className="btn-red btn-sm inline-flex items-center gap-1.5"
                    disabled={approveMutation.isPending}
                    onClick={() => setApproving(true)}
                  >
                    <CheckCircle2 size={16} aria-hidden="true" /> Approuver
                  </button>
                  <button
                    type="button"
                    className="btn-outline btn-sm inline-flex items-center gap-1.5"
                    onClick={() => { setMotif(''); setMotifError(''); setRejectOpen(true); }}
                  >
                    <XCircle size={16} aria-hidden="true" /> Rejeter
                  </button>
                </div>
              )}

              {historique.length > 0 && (
                <div>
                  <h3 className="font-display text-base font-bold tracking-tight text-neutral-900">Historique des décisions</h3>
                  <ul className="mt-2 space-y-1.5">
                    {historique.map((h) => (
                      <li key={h.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-djassa-black/70">
                        <StatutBadge statut={h.statut_precedent} />
                        <span aria-hidden="true">→</span>
                        <StatutBadge statut={h.statut_nouveau} />
                        <span>{formatDate(h.created_at)}</span>
                        {h.motif?.trim() && <span className="[overflow-wrap:anywhere]">· {h.motif}</span>}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </div>
          )}
        </Panel>
      </div>

      <ConfirmModal
        open={approving}
        title="Approuver la candidature"
        message={selected ? `Approuver la candidature (${selected.commune_residence?.trim() || selected.ville?.trim() || 'commune non renseignée'}) ? Le candidat devient livreur éligible aux missions.` : ''}
        confirmLabel="Approuver"
        tone="default"
        loading={approveMutation.isPending}
        onConfirm={() => selected && approveMutation.mutate(selected.id)}
        onCancel={() => setApproving(false)}
      />

      <Modal
        open={rejectOpen}
        onClose={() => setRejectOpen(false)}
        title="Rejeter la candidature"
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button
              type="button"
              onClick={() => setRejectOpen(false)}
              className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition active:scale-[0.98]"
            >
              Annuler
            </button>
            <button
              type="button"
              onClick={submitReject}
              disabled={rejectMutation.isPending}
              className="min-h-[2.875rem] rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition disabled:opacity-60 active:scale-[0.98]"
            >
              {rejectMutation.isPending ? 'Rejet…' : 'Rejeter la candidature'}
            </button>
          </div>
        )}
      >
        <div>
          <label htmlFor="motif-refus" className="label">Motif de refus (obligatoire)</label>
          <textarea
            id="motif-refus"
            className="input min-h-[7rem] resize-y"
            value={motif}
            onChange={(e) => { setMotif(e.target.value); if (motifError) setMotifError(''); }}
            placeholder="Ex. : pièce d’identité illisible, merci de redéposer un document net."
            maxLength={500}
            aria-invalid={Boolean(motifError)}
            aria-describedby={motifError ? 'motif-refus-error' : 'motif-refus-aide'}
            autoFocus
          />
          <p id="motif-refus-aide" className="mt-1.5 text-xs text-djassa-black/50">
            {motif.length}/500 caractères — ce motif sera conservé dans l’historique de la candidature.
          </p>
          {motifError && (
            <p id="motif-refus-error" role="alert" className="mt-2 flex items-center gap-1.5 text-xs font-semibold text-djassa-black">
              <AlertTriangle size={16} aria-hidden="true" className="shrink-0 text-djassa-red" />
              {motifError}
            </p>
          )}
        </div>
      </Modal>
    </div>
  );
}
