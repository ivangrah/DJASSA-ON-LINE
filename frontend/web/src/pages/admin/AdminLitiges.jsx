import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, Gavel, ShieldAlert, ShieldCheck, Undo2, Wallet } from 'lucide-react';
import { api } from '../../lib/api';
import { formatFCFA } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { EmptyState, Modal } from '../../components/ui';
import { PageHead, Panel } from '../pro/ui';

const TABS = [
  { id: 'disputed', label: 'En litige' },
  { id: 'held', label: 'En séquestre' },
  { id: 'released', label: 'Libérées — versements' },
];

const STATUS_LABELS = {
  disputed: 'Litige ouvert',
  held: 'Séquestre actif',
  released: 'Fonds libérés',
};

const OPERATEURS = [
  { id: 'wave', label: 'Wave' },
  { id: 'orange', label: 'Orange Money' },
  { id: 'mtn', label: 'MTN Money' },
  { id: 'moov', label: 'Moov Money' },
];

/** Même normalisation que la règle backend MobileMoneyIvoirien (10 chiffres 0[157]…). */
function normaliserNumeroCI(value) {
  let chiffres = String(value ?? '').replace(/\D/g, '');
  if (chiffres.startsWith('00225')) chiffres = chiffres.slice(5);
  else if (chiffres.startsWith('225') && chiffres.length === 13) chiffres = chiffres.slice(3);
  return chiffres;
}

function numeroValide(value) {
  return /^0[157][0-9]{8}$/.test(normaliserNumeroCI(value));
}

function nouvelleCleIdempotence() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  return `admin-litige-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('fr-FR');
}

const champCls = 'mt-1.5 w-full rounded-[5px] border-none bg-djassa-cloud min-h-[2.875rem] px-4 py-2.5 text-sm font-sans';

export default function AdminLitiges() {
  const toast = useToast();
  const qc = useQueryClient();
  const [tab, setTab] = useState('disputed');
  const [page, setPage] = useState(1);

  // Modales d'arbitrage : la clé d'idempotence est générée à l'ouverture et
  // CONSERVÉE en cas d'échec réseau (un retry rejoue la même clé, le backend
  // ne rembourse/verse jamais deux fois). Nouvelle clé seulement à la
  // réouverture après succès ou annulation.
  const [refundTx, setRefundTx] = useState(null);
  const [refundForm, setRefundForm] = useState({ montant: '', motif: '', imputabilite: '' });
  const [refundKey, setRefundKey] = useState('');
  const [refundBusy, setRefundBusy] = useState(false);

  const [payoutTx, setPayoutTx] = useState(null);
  const [payoutForm, setPayoutForm] = useState({
    vendeur: { operateur: 'wave', numero: '', titulaire: '' },
    livreur: { operateur: 'wave', numero: '', titulaire: '' },
  });
  const [payoutKey, setPayoutKey] = useState('');
  const [payoutBusy, setPayoutBusy] = useState(false);

  // Arbitrage : libération forcée d'un séquestre disputé au vendeur
  // (force-release). Même patron d'idempotence que remboursement/versement :
  // clé générée à l'ouverture, conservée sur échec, régénérée à la réouverture.
  const [forceTx, setForceTx] = useState(null);
  const [forceForm, setForceForm] = useState({ motif: '' });
  const [forceKey, setForceKey] = useState('');
  const [forceBusy, setForceBusy] = useState(false);

  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['admin', 'litiges', tab, page],
    queryFn: async () => (await api.get('/transactions', { params: { escrow_status: tab, page, per_page: 20 } })).data,
    staleTime: 30_000,
  });

  const body = data ?? {};
  const rows = Array.isArray(body.data) ? body.data : [];
  const meta = body.meta ?? {};
  const currentPage = Number(meta.current_page ?? page);
  const lastPage = Number(meta.last_page ?? 1);
  const total = Number(meta.total ?? rows.length);

  const apiError = (err, fallback) => {
    const dataErr = err?.response?.data;
    if (dataErr?.errors) {
      const first = Object.values(dataErr.errors)[0];
      if (Array.isArray(first) && first[0]) return first[0];
    }
    return dataErr?.message || fallback;
  };

  const ouvrirRemboursement = (tx) => {
    setRefundTx(tx);
    setRefundForm({ montant: String(tx.montant_fcfa ?? ''), motif: '', imputabilite: '' });
    setRefundKey(nouvelleCleIdempotence());
  };

  const soumettreRemboursement = async () => {
    if (!refundTx) return;
    const montantNum = Number(refundForm.montant);
    const max = Number(refundTx.montant_fcfa ?? 0);
    if (!Number.isFinite(montantNum) || montantNum <= 0) {
      toast.error('Le montant du remboursement doit être strictement positif.');
      return;
    }
    if (Number.isFinite(max) && max > 0 && montantNum > max) {
      toast.error(`Le remboursement ne peut pas dépasser ${formatFCFA(max)} (montant de la transaction).`);
      return;
    }
    if (!refundForm.motif.trim()) {
      toast.error('Le motif du remboursement est obligatoire.');
      return;
    }
    setRefundBusy(true);
    try {
      await api.post(`/escrow/admin/transactions/${refundTx.id}/refund`, {
        montant: montantNum.toFixed(2),
        motif: refundForm.motif.trim().slice(0, 255),
        imputabilite: refundForm.imputabilite || undefined,
        idempotency_key: refundKey,
      });
      toast.success(`Remboursement de ${formatFCFA(montantNum)} enregistré pour la transaction ${refundTx.geniuspay_ref ?? 'sélectionnée'}.`);
      setRefundTx(null);
      qc.invalidateQueries({ queryKey: ['admin', 'litiges'] });
      qc.invalidateQueries({ queryKey: ['admin', 'boutiques'] });
      qc.invalidateQueries({ queryKey: ['admin', 'finances'] });
    } catch (err) {
      // La modale reste ouverte : un nouvel envoi réutilise la MÊME clé
      // d'idempotence (aucun double remboursement si la réponse s'est perdue).
      toast.error(apiError(err, 'Remboursement impossible.'));
    } finally {
      setRefundBusy(false);
    }
  };

  const ouvrirVersement = (tx) => {
    setPayoutTx(tx);
    setPayoutForm({
      vendeur: { operateur: 'wave', numero: '', titulaire: '' },
      livreur: { operateur: 'wave', numero: '', titulaire: '' },
    });
    setPayoutKey(nouvelleCleIdempotence());
  };

  const soumettreVersement = async () => {
    if (!payoutTx) return;
    const beneficiaires = [];
    const blocs = [['vendeur', payoutForm.vendeur]];
    if (payoutTx.livreur_id) blocs.push(['livreur', payoutForm.livreur]);
    for (const [role, bloc] of blocs) {
      if (!numeroValide(bloc.numero)) {
        toast.error(`Numéro Mobile Money ${role} invalide : 10 chiffres commençant par 0 (préfixes 01, 05 ou 07).`);
        return;
      }
      beneficiaires.push({
        role,
        operateur: bloc.operateur,
        numero: normaliserNumeroCI(bloc.numero),
        titulaire: bloc.titulaire.trim() || undefined,
      });
    }
    setPayoutBusy(true);
    try {
      const res = await api.post(`/escrow/admin/transactions/${payoutTx.id}/payout`, {
        beneficiaires,
        idempotency_key: payoutKey,
      });
      const idempotent = res.data?.idempotent;
      toast.success(idempotent ? 'Versement déjà enregistré (rejouer sans doublon).' : 'Versement Mobile Money enregistré.');
      setPayoutTx(null);
      qc.invalidateQueries({ queryKey: ['admin', 'litiges'] });
      qc.invalidateQueries({ queryKey: ['admin', 'finances'] });
    } catch (err) {
      toast.error(apiError(err, 'Versement impossible.'));
    } finally {
      setPayoutBusy(false);
    }
  };

  const ouvrirLiberation = (tx) => {
    setForceTx(tx);
    setForceForm({ motif: '' });
    setForceKey(nouvelleCleIdempotence());
  };

  const soumettreLiberation = async () => {
    if (!forceTx) return;
    const motif = forceForm.motif.trim();
    if (motif.length < 3) {
      toast.error('Le motif de la libération est obligatoire (3 caractères minimum).');
      return;
    }
    setForceBusy(true);
    try {
      const res = await api.post(`/escrow/admin/transactions/${forceTx.id}/force-release`, {
        motif: motif.slice(0, 255),
        idempotency_key: forceKey,
      });
      const idempotent = res.data?.idempotent;
      toast.success(
        idempotent
          ? 'Séquestre déjà libéré au vendeur (rejouer sans doublon). Le versement se fera ensuite depuis l\'onglet Libérés.'
          : `Séquestre libéré au vendeur pour la transaction ${forceTx.geniuspay_ref ?? 'sélectionnée'}. Le versement se fera ensuite depuis l'onglet Libérés.`,
      );
      setForceTx(null);
      qc.invalidateQueries({ queryKey: ['admin', 'litiges'] });
      qc.invalidateQueries({ queryKey: ['admin', 'boutiques'] });
      qc.invalidateQueries({ queryKey: ['admin', 'finances'] });
    } catch (err) {
      // La modale reste ouverte. La clé est conservée entre deux tentatives pour
      // le rejeu UI ; côté serveur, l'idempotence repose sur l'état de la
      // transaction (déjà libérée = succès idempotent sans second appel
      // GeniusPay) et sur les clés wallet déterministes. La clé client n'est
      // pas persistée par le service (réserve audit tracée, lot pré-prod séparé).
      toast.error(apiError(err, 'Libération impossible.'));
    } finally {
      setForceBusy(false);
    }
  };

  const blocVersement = (role, label) => (
    <fieldset className="space-y-3 rounded-[5px] bg-djassa-cloud p-4">
      <legend className="px-1 text-xs font-extrabold uppercase tracking-[0.14em] text-djassa-black/60">{label}</legend>
      <label className="block text-xs font-semibold text-neutral-700">Opérateur
        <select
          value={payoutForm[role].operateur}
          onChange={(e) => setPayoutForm((f) => ({ ...f, [role]: { ...f[role], operateur: e.target.value } }))}
          className={champCls}
        >
          {OPERATEURS.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
        </select>
      </label>
      <label className="block text-xs font-semibold text-neutral-700">Numéro Mobile Money
        <input
          inputMode="tel"
          autoComplete="off"
          value={payoutForm[role].numero}
          onChange={(e) => setPayoutForm((f) => ({ ...f, [role]: { ...f[role], numero: e.target.value } }))}
          className={champCls}
          placeholder="07 00 00 00 00"
        />
      </label>
      <label className="block text-xs font-semibold text-neutral-700">Titulaire (optionnel)
        <input
          autoComplete="name"
          value={payoutForm[role].titulaire}
          onChange={(e) => setPayoutForm((f) => ({ ...f, [role]: { ...f[role], titulaire: e.target.value } }))}
          className={champCls}
          placeholder="Nom du titulaire du compte"
        />
      </label>
    </fieldset>
  );

  return (
    <div className="space-y-5">
      <PageHead eyebrow="Administration" title="Litiges & Escrow" subtitle="Transactions en séquestre ou en litige : remboursez l'acheteur, ou versez au vendeur après libération des fonds." />
      <p className="max-w-3xl text-xs leading-relaxed text-neutral-500">
        Arbitrage : le remboursement part du séquestre (statuts « en litige » et « en séquestre »). Libération par arbitrage
        via le bouton dédié ; versement ensuite sur l'onglet Libérés. Le versement Mobile Money n'est possible qu'après libération.
      </p>

      <Panel title="Transactions à traiter" subtitle={`${total} transaction(s)`}>
        <div className="mb-4 flex flex-wrap gap-1.5" role="tablist" aria-label="Filtrer par statut escrow">
          {TABS.map((t) => (
            <button
              key={t.id}
              type="button"
              role="tab"
              aria-selected={tab === t.id}
              onClick={() => { setTab(t.id); setPage(1); }}
              className={`inline-flex min-h-[2.875rem] items-center rounded-[5px] px-4 py-2.5 font-sans text-xs font-extrabold transition ${tab === t.id ? 'bg-djassa-red text-white shadow-pop' : 'bg-djassa-cloud text-djassa-black/60 hover:text-djassa-black'}`}
            >
              {t.label}
            </button>
          ))}
        </div>

        {isLoading ? (
          <div className="space-y-3 py-4" aria-busy="true">
            <span className="sr-only">Chargement des transactions…</span>
            {[0, 1, 2].map((i) => (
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
            icon={ShieldAlert}
            title="Impossible de charger les transactions"
            hint="Le service escrow a refusé la requête ou est injoignable. Réessayez dans un instant."
            action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
          />
        ) : rows.length === 0 ? (
          <EmptyState
            icon={ShieldCheck}
            title="Aucune transaction ici"
            hint={tab === 'disputed' ? 'Aucun litige ouvert : toutes les transactions sont sous contrôle.' : 'Aucune transaction dans ce statut pour le moment.'}
          />
        ) : (
          <>
            <ul className="space-y-2">
              {rows.map((t) => {
                const montant = Number(t.montant_fcfa ?? t.montant ?? 0);
                return (
                  <li key={t.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-[5px] bg-djassa-cloud px-3 py-3 text-xs">
                    <span className="min-w-0">
                      <span className="block font-semibold [overflow-wrap:anywhere]">{t.geniuspay_ref ?? t.reference ?? t.id?.slice(0, 8)}</span>
                      <span className="block text-djassa-black/60">
                        {formatFCFA(montant)} · {STATUS_LABELS[t.escrow_status] ?? t.escrow_status ?? '—'}
                        {' · '}Acheteur {(t.acheteur_id ?? '—').slice(0, 8)} · Vendeur {(t.vendeur_id ?? '—').slice(0, 8)}
                      </span>
                      <span className="block text-djassa-black/50">
                        {tab === 'disputed' ? `Litige ouvert le ${formatDate(t.disputed_at)}` : tab === 'held' ? `Séquestré le ${formatDate(t.held_at)}` : `Libéré le ${formatDate(t.released_at)}`}
                        {t.pin_attempts > 0 ? ` · Tentatives PIN ${t.pin_attempts}/5` : ''}
                        {t.mode_paiement ? ` · ${t.mode_paiement}` : ''}
                      </span>
                      {t.motif_litige && (
                        <span className="mt-1 block font-semibold text-djassa-red">Motif du litige : {t.motif_litige}</span>
                      )}
                    </span>
                    <span className="flex flex-wrap items-center gap-2">
                      {(tab === 'disputed' || tab === 'held') && (
                        <button
                          type="button"
                          onClick={() => ouvrirRemboursement(t)}
                          className="inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] bg-djassa-red px-3.5 py-2 font-sans text-xs font-extrabold text-white transition hover:bg-djassa-red-dark active:scale-[0.98]"
                        >
                          <Undo2 size={16} /> Rembourser l'acheteur
                        </button>
                      )}
                      {tab === 'disputed' && t.escrow_status === 'disputed' && (
                        <button
                          type="button"
                          onClick={() => ouvrirLiberation(t)}
                          className="inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] bg-djassa-black px-3.5 py-2 font-sans text-xs font-extrabold text-white transition active:scale-[0.98]"
                        >
                          <Gavel size={16} /> Libérer au vendeur
                        </button>
                      )}
                      {tab === 'released' && (
                        <button
                          type="button"
                          onClick={() => ouvrirVersement(t)}
                          className="inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] bg-djassa-black px-3.5 py-2 font-sans text-xs font-extrabold text-white transition active:scale-[0.98]"
                        >
                          <Wallet size={16} /> Verser (Mobile Money)
                        </button>
                      )}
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
                Page {currentPage} sur {lastPage} · {total} transaction(s)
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

      <Modal
        open={refundTx !== null}
        onClose={() => { if (!refundBusy) setRefundTx(null); }}
        title="Rembourser l'acheteur"
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" disabled={refundBusy} onClick={() => setRefundTx(null)} className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition disabled:opacity-60">
              Annuler
            </button>
            <button type="button" disabled={refundBusy} onClick={soumettreRemboursement} className="min-h-[2.875rem] rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition disabled:opacity-60 active:scale-[0.98]">
              {refundBusy ? 'Remboursement…' : 'Confirmer le remboursement'}
            </button>
          </div>
        )}
      >
        {refundTx && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Transaction <strong>{refundTx.geniuspay_ref ?? refundTx.id?.slice(0, 8)}</strong> — {formatFCFA(Number(refundTx.montant_fcfa ?? 0))} en séquestre.
              Un remboursement partiel laisse la commande se poursuivre ; le remboursement total clôt la transaction en « remboursée ».
            </p>
            <label className="block text-xs font-semibold text-neutral-700">Montant à rembourser (FCFA)
              <input
                type="number" min="0.01" step="0.01" inputMode="decimal"
                value={refundForm.montant}
                onChange={(e) => setRefundForm((f) => ({ ...f, montant: e.target.value }))}
                className={champCls}
              />
            </label>
            <label className="block text-xs font-semibold text-neutral-700">Motif (obligatoire, journalisé)
              <input
                value={refundForm.motif}
                onChange={(e) => setRefundForm((f) => ({ ...f, motif: e.target.value }))}
                className={champCls}
                maxLength={255}
                placeholder="Ex. : litige tranché — article non conforme"
              />
            </label>
            <label className="block text-xs font-semibold text-neutral-700">Imputabilité (optionnel)
              <select
                value={refundForm.imputabilite}
                onChange={(e) => setRefundForm((f) => ({ ...f, imputabilite: e.target.value }))}
                className={champCls}
              >
                <option value="">Non précisée</option>
                <option value="vendeur">À la charge du vendeur</option>
                <option value="acheteur">À la charge de l'acheteur</option>
              </select>
            </label>
          </div>
        )}
      </Modal>

      <Modal
        open={payoutTx !== null}
        onClose={() => { if (!payoutBusy) setPayoutTx(null); }}
        title="Verser au vendeur (Mobile Money)"
        wide
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" disabled={payoutBusy} onClick={() => setPayoutTx(null)} className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition disabled:opacity-60">
              Annuler
            </button>
            <button type="button" disabled={payoutBusy} onClick={soumettreVersement} className="min-h-[2.875rem] rounded-[5px] bg-djassa-black px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition disabled:opacity-60 active:scale-[0.98]">
              {payoutBusy ? 'Versement…' : 'Confirmer le versement'}
            </button>
          </div>
        )}
      >
        {payoutTx && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Transaction <strong>{payoutTx.geniuspay_ref ?? payoutTx.id?.slice(0, 8)}</strong> libérée — {formatFCFA(Number(payoutTx.montant_fcfa ?? 0))}.
              Le montant versé est calculé par le service (part vendeur{ payoutTx.livreur_id ? ' et part livreur' : ''}, hors commission) : il n'est jamais saisi ici.
              {payoutTx.livreur_id ? ' Les coordonnées du livreur sont requises : sans elles, le versement vendeur est refusé.' : ''}
            </p>
            {blocVersement('vendeur', 'Vendeur')}
            {payoutTx.livreur_id && blocVersement('livreur', 'Livreur')}
          </div>
        )}
      </Modal>

      <Modal
        open={forceTx !== null}
        onClose={() => { if (!forceBusy) setForceTx(null); }}
        title="Libérer au vendeur (arbitrage)"
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" disabled={forceBusy} onClick={() => setForceTx(null)} className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition disabled:opacity-60">
              Annuler
            </button>
            <button type="button" disabled={forceBusy} onClick={soumettreLiberation} className="min-h-[2.875rem] rounded-[5px] bg-djassa-black px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition disabled:opacity-60 active:scale-[0.98]">
              {forceBusy ? 'Libération…' : 'Confirmer la libération'}
            </button>
          </div>
        )}
      >
        {forceTx && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Transaction <strong>{forceTx.geniuspay_ref ?? forceTx.id?.slice(0, 8)}</strong> — {formatFCFA(Number(forceTx.montant_fcfa ?? 0))} bloqués en séquestre.
              Vous libérez le séquestre disputé au vendeur. Le versement Mobile Money se fera ensuite depuis l'onglet Libérés.
            </p>
            <label className="block text-xs font-semibold text-neutral-700">Motif (obligatoire, journalisé — 3 caractères minimum)
              <textarea
                rows={3}
                value={forceForm.motif}
                onChange={(e) => setForceForm((f) => ({ ...f, motif: e.target.value }))}
                className={champCls}
                maxLength={255}
                placeholder="Ex. : litige tranché — remise confirmée par le livreur"
              />
              <span className="mt-1 block text-xs text-neutral-500">
                {forceForm.motif.trim().length} / 255 caractères (minimum 3)
              </span>
            </label>
          </div>
        )}
      </Modal>
    </div>
  );
}
