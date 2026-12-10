import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, CalendarCheck, CalendarClock, CalendarX, Check, CheckCheck, Clock, Handshake, MapPin, X,
} from 'lucide-react';
import { api } from '../lib/api';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { ConfirmModal, Spinner } from './ui';

const FONT_TITLE = "'Space Grotesk', sans-serif";

function formatRendezVous(iso) {
  if (!iso) return null;
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return null;
  return date.toLocaleString('fr-FR', {
    weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit',
  });
}

/** Message clair pour les refus du backend (409 = mauvais état, 422 = données invalides). */
function describeError(error) {
  const status = error.response?.status;
  const serverMessage = error.response?.data?.message;
  if (status === 409) return 'Action impossible dans l’état actuel : le rendez-vous ou la remise a déjà été traité.';
  if (status === 422) return serverMessage ?? 'Les informations de la transaction sont incomplètes ou invalides.';
  if (status === 403) return 'Cette action est réservée à l’acheteur ou au vendeur concerné.';
  if (status === 404) return 'Transaction introuvable.';
  if (status === 429) return 'Trop de tentatives. Patientez un instant avant de réessayer.';
  return serverMessage ?? 'Action impossible pour le moment. Réessayez.';
}

const BADGE_TONES = {
  pending: 'bg-[#EFEFEF] text-[#121212]',
  accepted: 'bg-[#121212] text-white',
  refused: 'bg-[#780000] text-white',
  done: 'bg-[#780000] text-white',
  closed: 'bg-[#EFEFEF] text-[#121212]/60',
};

const MAX_MOTIF = 500;

function Badge({ tone = 'pending', icon: Icon, children }) {
  return (
    <span className={`inline-flex items-center gap-1 rounded-[5px] px-2 py-1 text-xs font-extrabold uppercase tracking-wide ${BADGE_TONES[tone] ?? BADGE_TONES.pending}`}>
      <Icon size={16} aria-hidden="true" /> {children}
    </span>
  );
}

/**
 * Suivi du rendez-vous et de la remise en espèces (paiement à la remise, main propre).
 * Consomme le contrat gelé : GET /transactions/{id} expose point_rendez_vous, rendez_vous_at,
 * rendez_vous_accepte_at, cash_confirme_acheteur_at, cash_confirme_vendeur_at.
 */
export default function CashHandoffCard({ transactionId }) {
  const { user } = useAuth();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [refuseOpen, setRefuseOpen] = useState(false);
  const [motif, setMotif] = useState('');
  const [actionError, setActionError] = useState('');

  const { data, isLoading } = useQuery({
    queryKey: ['transaction', transactionId],
    queryFn: async () => (await api.get(`/transactions/${transactionId}`)).data,
    enabled: Boolean(transactionId),
    staleTime: 15_000,
    retry: false,
  });

  const tx = data?.data ?? data;

  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['transaction', transactionId] });
    queryClient.invalidateQueries({ queryKey: ['messages'] });
    queryClient.invalidateQueries({ queryKey: ['transactions'] });
  };

  const acceptRdv = useMutation({
    mutationFn: async () => (await api.post(`/escrow/transactions/${transactionId}/rendez-vous/accepter`)).data,
    onSuccess: () => {
      setActionError('');
      toast.success('Rendez-vous accepté.');
      refresh();
    },
    onError: (error) => setActionError(describeError(error)),
  });

  const refuseRdv = useMutation({
    mutationFn: async (motifValue) => {
      const motifNettoye = motifValue?.trim();
      return (await api.post(`/escrow/transactions/${transactionId}/rendez-vous/refuser`, {
        ...(motifNettoye ? { motif: motifNettoye } : {}),
      })).data;
    },
    onSuccess: () => {
      setRefuseOpen(false);
      setMotif('');
      setActionError('');
      toast.success('Rendez-vous refusé — l’acheteur est prévenu.');
      refresh();
    },
    onError: (error) => setActionError(describeError(error)),
  });

  const confirmCash = useMutation({
    mutationFn: async () => (await api.post(`/escrow/transactions/${transactionId}/cash/confirmer`)).data,
    onSuccess: (response) => {
      setConfirmOpen(false);
      setActionError('');
      toast.success(response?.message ?? 'Remise en espèces confirmée.');
      refresh();
    },
    onError: (error) => {
      setConfirmOpen(false);
      setActionError(describeError(error));
    },
  });

  if (!transactionId) return null;

  if (isLoading) {
    return (
      <div className="rounded-[5px] bg-white p-3 shadow-card" aria-hidden="true">
        <div className="skeleton h-4 w-1/2 rounded-[5px]" />
        <div className="skeleton mt-2 h-3 w-3/4 rounded-[5px]" />
        <div className="skeleton mt-3 h-11 w-full rounded-[5px]" />
      </div>
    );
  }

  if (!tx) return null;

  const cashMode = tx.mode_paiement
    ? tx.mode_paiement === 'cod'
    : Boolean(tx.point_rendez_vous || tx.rendez_vous_at || tx.rendez_vous_accepte_at
      || tx.rendez_vous_refuse_at
      || tx.cash_confirme_acheteur_at || tx.cash_confirme_vendeur_at);
  if (!cashMode) return null;

  const role = tx.role_utilisateur;
  const isBuyer = role ? role === 'acheteur' : tx.acheteur_id === user?.id;
  const isSeller = role ? String(role).startsWith('vendeur') : tx.vendeur_id === user?.id;

  const rdvPropose = Boolean(tx.rendez_vous_at || tx.point_rendez_vous);
  const rdvAccepte = Boolean(tx.rendez_vous_accepte_at);
  const rdvRefuse = Boolean(tx.rendez_vous_refuse_at);
  const refusMotif = typeof tx.rendez_vous_refus_motif === 'string' ? tx.rendez_vous_refus_motif.trim() : '';
  const cashBuyer = Boolean(tx.cash_confirme_acheteur_at);
  const cashSeller = Boolean(tx.cash_confirme_vendeur_at);
  const clos = (cashBuyer && cashSeller) || tx.escrow_status === 'released';
  const myCashConfirmed = isBuyer ? cashBuyer : isSeller ? cashSeller : false;
  const rdvLabel = formatRendezVous(tx.rendez_vous_at);

  return (
    <div className="rounded-[5px] bg-white p-3 shadow-card">
      <div className="flex items-center gap-2">
        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] bg-[#780000]/10 text-[#780000]">
          <Handshake size={18} aria-hidden="true" />
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-xs font-extrabold uppercase tracking-[0.14em] text-[#780000]" style={{ fontFamily: FONT_TITLE }}>Remise en espèces</p>
          <p className="mt-0.5 text-xs text-[#121212]/55">Paiement à la remise, en main propre</p>
        </div>
      </div>

      <dl className="mt-2.5 space-y-1.5 text-xs">
        <div className="flex items-start gap-2">
          <dt className="mt-0.5 shrink-0 text-[#121212]/45"><MapPin size={16} aria-hidden="true" /></dt>
          <dd className="min-w-0 [overflow-wrap:anywhere] font-semibold text-[#121212]">
            {tx.point_rendez_vous || 'Lieu de rendez-vous non précisé'}
          </dd>
        </div>
        <div className="flex items-start gap-2">
          <dt className="mt-0.5 shrink-0 text-[#121212]/45"><CalendarClock size={16} aria-hidden="true" /></dt>
          <dd className="min-w-0 font-semibold text-[#121212]">
            {rdvLabel ?? 'Date de rendez-vous non précisée'}
          </dd>
        </div>
      </dl>

      <div className="mt-2.5 flex flex-wrap gap-1.5">
        {!rdvPropose && !rdvRefuse && <Badge tone="pending" icon={Clock}>Aucun rendez-vous</Badge>}
        {rdvRefuse && <Badge tone="refused" icon={CalendarX}>Rendez-vous refusé</Badge>}
        {rdvPropose && !rdvAccepte && !rdvRefuse && <Badge tone="pending" icon={Clock}>Rendez-vous proposé</Badge>}
        {rdvAccepte && !rdvRefuse && <Badge tone="accepted" icon={CheckCheck}>Rendez-vous accepté</Badge>}
        {cashBuyer && <Badge tone="done" icon={Check}>Confirmé acheteur</Badge>}
        {cashSeller && <Badge tone="done" icon={Check}>Confirmé vendeur</Badge>}
        {clos && <Badge tone="closed" icon={CheckCheck}>Clos</Badge>}
      </div>

      {isSeller && rdvPropose && !rdvAccepte && !rdvRefuse && !clos && (
        <>
          <button
            type="button"
            onClick={() => acceptRdv.mutate()}
            disabled={acceptRdv.isPending || refuseRdv.isPending}
            className="mt-3 flex min-h-[44px] w-full items-center justify-center gap-1.5 rounded-[5px] bg-[#121212] px-3 py-2 text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-[#780000] disabled:opacity-60"
          >
            {acceptRdv.isPending ? <Spinner size={16} /> : <CalendarCheck size={16} aria-hidden="true" />}
            Accepter le rendez-vous
          </button>
          <button
            type="button"
            onClick={() => { setRefuseOpen(true); setActionError(''); }}
            disabled={acceptRdv.isPending || refuseRdv.isPending}
            aria-expanded={refuseOpen}
            aria-controls={`refus-rdv-${transactionId}`}
            className="mt-2 flex min-h-[44px] w-full items-center justify-center gap-1.5 rounded-[5px] bg-white px-3 py-2 text-xs font-extrabold uppercase tracking-wide text-[#780000] ring-2 ring-[#780000]/25 transition hover:bg-[#780000]/10 disabled:opacity-60"
          >
            <CalendarX size={16} aria-hidden="true" />
            Refuser le rendez-vous
          </button>
          {refuseOpen && (
            <div id={`refus-rdv-${transactionId}`} className="mt-2 rounded-[5px] bg-[#EFEFEF] p-3">
              <p className="text-xs font-extrabold text-[#121212]" style={{ fontFamily: FONT_TITLE }}>
                Refuser ce rendez-vous ?
              </p>
              <p className="mt-1 text-xs leading-relaxed text-[#121212]/70">
                L’acheteur sera prévenu et pourra proposer un nouveau lieu et une nouvelle date depuis le fil de discussion.
              </p>
              <label htmlFor={`refus-motif-${transactionId}`} className="mt-2.5 block text-xs font-bold text-[#121212]">
                Motif du refus (optionnel)
              </label>
              <textarea
                id={`refus-motif-${transactionId}`}
                rows={3}
                maxLength={MAX_MOTIF}
                value={motif}
                onChange={(e) => setMotif(e.target.value)}
                placeholder="Ex. Je ne suis disponible qu’en fin de journée."
                aria-describedby={`refus-motif-compteur-${transactionId}`}
                className="mt-1 w-full resize-none rounded-[5px] bg-white px-3 py-2 text-sm text-[#121212] outline-none transition focus:ring-2 focus:ring-[#780000]/40"
              />
              <p id={`refus-motif-compteur-${transactionId}`} className="mt-1 text-right text-xs tabular-nums text-[#121212]/55">
                {motif.length}/{MAX_MOTIF}
              </p>
              <div className="mt-2 flex flex-col gap-2 sm:flex-row">
                <button
                  type="button"
                  onClick={() => refuseRdv.mutate(motif)}
                  disabled={refuseRdv.isPending}
                  className="flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-[5px] bg-[#780000] px-3 py-2 text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-[#121212] disabled:opacity-60"
                >
                  {refuseRdv.isPending ? <Spinner size={16} /> : <X size={16} aria-hidden="true" />}
                  Refuser
                </button>
                <button
                  type="button"
                  onClick={() => { setRefuseOpen(false); setMotif(''); setActionError(''); }}
                  disabled={refuseRdv.isPending}
                  className="flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-[5px] bg-white px-3 py-2 text-xs font-extrabold uppercase tracking-wide text-[#121212] transition hover:bg-[#F6F6F6] disabled:opacity-60"
                >
                  Annuler
                </button>
              </div>
            </div>
          )}
        </>
      )}

      {rdvRefuse && isBuyer && (
        <div className="mt-3 rounded-[5px] bg-[#EFEFEF] px-2.5 py-2 text-xs leading-relaxed text-[#121212]/75">
          <p className="flex items-start gap-1.5 font-bold text-[#121212]">
            <CalendarX size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
            <span>Le vendeur a refusé ce rendez-vous.</span>
          </p>
          {refusMotif && (
            <p className="mt-1.5 min-w-0 [overflow-wrap:anywhere]">
              <span className="font-semibold text-[#121212]">Motif du vendeur :</span> {refusMotif}
            </p>
          )}
          <p className="mt-1.5">Proposez un nouveau lieu et une nouvelle date depuis le fil de discussion.</p>
        </div>
      )}

      {rdvRefuse && isSeller && (
        <div className="mt-3 rounded-[5px] bg-[#EFEFEF] px-2.5 py-2 text-xs leading-relaxed text-[#121212]/75">
          <p className="flex items-start gap-1.5 font-bold text-[#121212]">
            <CalendarX size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
            <span>Vous avez refusé ce rendez-vous — l’acheteur peut en proposer un nouveau.</span>
          </p>
          {refusMotif && (
            <p className="mt-1.5 min-w-0 [overflow-wrap:anywhere]">
              <span className="font-semibold text-[#121212]">Votre motif :</span> {refusMotif}
            </p>
          )}
        </div>
      )}

      {!rdvAccepte && !rdvRefuse && rdvPropose && isBuyer && !clos && (
        <p className="mt-3 rounded-[5px] bg-[#EFEFEF] px-2.5 py-2 text-xs text-[#121212]/70">
          En attente de l’acceptation du rendez-vous par le vendeur.
        </p>
      )}

      {rdvAccepte && !rdvRefuse && !clos && (isBuyer || isSeller) && (
        myCashConfirmed ? (
          <p className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-[#EFEFEF] px-2.5 py-2 text-xs text-[#121212]/70">
            <Clock size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
            Vous avez confirmé la remise. En attente de la confirmation de l’autre partie.
          </p>
        ) : (
          <button
            type="button"
            onClick={() => setConfirmOpen(true)}
            disabled={confirmCash.isPending}
            className="mt-3 flex min-h-[44px] w-full items-center justify-center gap-1.5 rounded-[5px] bg-[#780000] px-3 py-2 text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-[#121212] disabled:opacity-60"
          >
            {confirmCash.isPending ? <Spinner size={16} /> : <Handshake size={16} aria-hidden="true" />}
            Confirmer la remise en espèces
          </button>
        )
      )}

      {clos && (
        <p className="mt-3 rounded-[5px] bg-[#EFEFEF] px-2.5 py-2 text-xs font-semibold text-[#121212]/70">
          Remise confirmée par les deux parties — l’article est vendu.
        </p>
      )}

      {actionError && (
        <p role="alert" className="mt-2.5 flex items-start gap-1.5 rounded-[5px] bg-[#EFEFEF] px-2.5 py-2 text-xs font-semibold text-[#121212]">
          <AlertTriangle size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
          <span>{actionError}</span>
        </p>
      )}

      <ConfirmModal
        open={confirmOpen}
        title="Confirmer la remise en espèces ?"
        message={'Vous confirmez que l’article a été remis en main propre et que le paiement en espèces a été effectué au rendez-vous.\n\nLes deux parties doivent confirmer. Ensuite, l’article est marqué vendu — aucun mouvement d’argent ne sera fait par Djassa.'}
        confirmLabel="Oui, confirmer"
        cancelLabel="Annuler"
        onConfirm={() => confirmCash.mutate()}
        onCancel={() => setConfirmOpen(false)}
        loading={confirmCash.isPending}
      />
    </div>
  );
}
