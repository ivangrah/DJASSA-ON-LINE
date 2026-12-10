import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, ArrowRight, Banknote, CalendarClock, ExternalLink, Handshake, Lock, MapPin,
  ShieldCheck, Smartphone, Truck, Wallet,
} from 'lucide-react';
import { api } from '../lib/api';
import { safeUrl } from '../lib/affichage';
import { formatFCFA } from '../lib/format';
import { COMMUNES } from '../lib/communes';
import { Modal, Spinner } from './ui';
import { useToast } from '../context/ToastContext';

const MAX_LIEU = 200;

/** Valeur locale `YYYY-MM-DDTHH:mm` attendue par input[type=datetime-local]. */
function toLocalInputValue(date) {
  const pad = (n) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function formatRendezVous(value) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleString('fr-FR', {
    weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit',
  });
}

/**
 * CheckoutModal — achat direct : récapitulatif → séquestre Mobile Money
 * ou paiement en espèces à la remise (rendez-vous en main propre).
 * Mode MOCK (sans clés) : bouton « Simuler le paiement réussi » pour dérouler tout le flux.
 */
export default function CheckoutModal({ open, onClose, article, onPaid }) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const [step, setStep] = useState('recap'); // recap → paying → held | cod
  const [busy, setBusy] = useState(false);
  const [session, setSession] = useState(null);
  const [payMode, setPayMode] = useState('escrow'); // escrow | cash
  const [lieu, setLieu] = useState('');
  const [rdvAt, setRdvAt] = useState('');
  const [formError, setFormError] = useState('');
  const [communeDest, setCommuneDest] = useState('');
  const [communeDebouncee, setCommuneDebouncee] = useState('');

  // Debounce 300 ms manuel du devis livreur (aucune dépendance ajoutée) :
  // la requête ne part qu’après stabilisation de la commune choisie.
  useEffect(() => {
    const timer = setTimeout(() => setCommuneDebouncee(communeDest.trim()), 300);
    return () => clearTimeout(timer);
  }, [communeDest]);

  // Calculs null-safe : les hooks ci-dessous doivent précéder le retour anticipé si article est absent.
  const prix = Number(article?.prix_actuel ?? article?.prix ?? 0);
  const frais = Math.round(prix * 0.03);
  const total = prix + frais;
  // Aucune livraison facturée (le champ viendra du catalogue) → remise en main propre possible.
  const livraisonFcfa = Number(article?.livraison_fcfa ?? article?.frais_livraison ?? 0);
  const cashAvailable = !(livraisonFcfa > 0);
  const effectivePayMode = cashAvailable ? payMode : 'escrow';
  // ProductResource expose boutique_id (l.22) et boutique.id (l.36) : livraison proposable dans les deux cas.
  const livraisonProposee = Boolean(article?.boutique_id || article?.boutique?.id) || livraisonFcfa > 0;

  // Devis livreur informatif uniquement (le backend tranchera au init) :
  // clé par commune → pas de course entre communes, l’obsolète est ignorée par react-query.
  const devisQuery = useQuery({
    queryKey: ['livreur-devis', communeDest],
    queryFn: async ({ signal }) => (await api.get('/livreur/designe-auto', {
      params: { commune_destination: communeDebouncee },
      signal,
    })).data,
    enabled: step === 'recap'
      && effectivePayMode === 'escrow'
      && livraisonProposee
      && Boolean(communeDebouncee)
      && communeDebouncee === communeDest.trim(),
    retry: false,
    staleTime: 60_000,
  });
  const devisData = devisQuery.data?.data ?? devisQuery.data ?? null;
  const livreurDisponible = devisData?.disponible === true;
  const tarifLivreurSnapshot = livreurDisponible ? (Number(devisData.tarif_snapshot_fcfa) || 0) : 0;
  // Total estimé du récap : base front existante (prix + frais 3 %) + tarif devis si disponible.
  const totalEstime = total + tarifLivreurSnapshot;
  const devisAttendu = step === 'recap'
    && effectivePayMode === 'escrow'
    && livraisonProposee
    && Boolean(communeDest.trim());
  const devisEnCours = devisAttendu
    && (communeDest.trim() !== communeDebouncee || (devisQuery.isFetching && !devisQuery.data));

  if (!article) return null;

  const startPayment = async () => {
    setBusy(true);
    try {
      const payload = { type: 'achat', article_id: article.id };
      const destination = communeDest.trim();
      if (livraisonProposee && destination) payload.commune_destination = destination;
      const { data } = await api.post('/payments/geniuspay/init', payload);
      setSession(data);
      setStep('paying');
    } catch (error) {
      toast.error(error.response?.data?.message ?? 'Impossible d’initialiser le paiement.');
      setStep('recap');
    } finally {
      setBusy(false);
    }
  };

  const startCash = async () => {
    const point = lieu.trim();
    if (!point) { setFormError('Indiquez un lieu de rendez-vous.'); return; }
    if (point.length > MAX_LIEU) { setFormError(`Le lieu de rendez-vous ne doit pas dépasser ${MAX_LIEU} caractères.`); return; }
    if (!rdvAt) { setFormError('Choisissez une date et une heure de rendez-vous.'); return; }
    const when = new Date(rdvAt);
    if (Number.isNaN(when.getTime())) { setFormError('Date de rendez-vous invalide.'); return; }
    if (when.getTime() <= Date.now()) { setFormError('Le rendez-vous doit être fixé dans le futur.'); return; }

    setFormError('');
    setBusy(true);
    try {
      // Même contrôleur checkout que /escrow/checkout (alias de transition) : paramètres optionnels du contrat.
      const { data } = await api.post('/payments/geniuspay/init', {
        type: 'achat',
        article_id: article.id,
        mode_paiement: 'cod',
        mode_remise: 'main_propre',
        point_rendez_vous: point,
        rendez_vous_at: when.toISOString(),
      });
      setSession(data ?? {});
      setStep('cod');
      queryClient.invalidateQueries({ queryKey: ['transactions'] });
      queryClient.invalidateQueries({ queryKey: ['messages'] });
      toast.success('Rendez-vous proposé au vendeur.');
      onPaid?.();
    } catch (error) {
      const status = error.response?.status;
      if (status === 422) setFormError(error.response?.data?.message ?? 'Vérifiez le lieu et la date du rendez-vous.');
      else if (status === 429) setFormError('Trop de tentatives. Patientez quelques minutes avant de réessayer.');
      else setFormError(error.response?.data?.message ?? 'Impossible d’enregistrer le rendez-vous.');
    } finally {
      setBusy(false);
    }
  };

  const simulateWebhook = async () => {
    setBusy(true);
    try {
      await api.post('/webhooks/geniuspay', { reference: session.geniuspay_ref, status: 'success' });
      // Relecture de la transaction pour confirmer le passage held
      const { data } = await api.get(`/transactions/${session.transaction_id}`);
      queryClient.invalidateQueries({ queryKey: ['transactions'] });
      queryClient.invalidateQueries({ queryKey: ['products'] });
      if ((data?.data?.escrow_status ?? data?.escrow_status) === 'held') {
        setStep('held');
        toast.success('Paiement confirmé — fonds bloqués en séquestre.');
        onPaid?.();
      } else {
        toast.info('Webhook traité — vérifiez vos transactions.');
      }
    } catch {
      toast.error('Échec de la simulation du webhook.');
    } finally {
      setBusy(false);
    }
  };

  const reset = () => {
    setStep('recap');
    setSession(null);
    setBusy(false);
    setPayMode('escrow');
    setLieu('');
    setRdvAt('');
    setFormError('');
    setCommuneDest('');
    onClose?.();
  };

  // payment_url vient du serveur : jamais de javascript:/data:/protocol-relative.
  const paymentUrl = safeUrl(session?.payment_url);

  return (
    <Modal open={open} onClose={reset} title={step === 'held' ? 'Paiement sécurisé' : step === 'cod' ? 'Paiement à la remise' : 'Récapitulatif de commande'}>
      {step === 'recap' && (
        <>
          <div className="flex items-center gap-3 rounded-[5px] bg-djassa-gray/15 p-3">
            <img src={article.image_principale} alt="" className="h-16 w-16 rounded-[5px] object-cover bg-djassa-cloud border-solid border-[0.5px] border-[rgba(18,18,18,0.08)]" onError={(e) => { e.currentTarget.style.visibility = 'hidden'; }} loading="lazy" decoding="async" />
            <div className="min-w-0 flex-1">
              <p className="clamp-2 text-xs font-bold text-djassa-black">{article.titre}</p>
              <p className="text-xs uppercase tracking-wide text-djassa-black/70">{article.boutique ? article.boutique.nom_boutique : 'Vendeur particulier'}</p>
            </div>
          </div>

          <dl className="mt-4 space-y-2 text-sm">
            <div className="flex items-center justify-between"><dt className="text-djassa-black/70">Prix article</dt><dd className="font-semibold text-djassa-black">{formatFCFA(prix)}</dd></div>
            {effectivePayMode === 'escrow' ? (
              <div className="flex items-center justify-between"><dt className="text-djassa-black/70">Frais de sécurisation Djassa (3%)</dt><dd className="font-semibold text-djassa-black">{formatFCFA(frais)}</dd></div>
            ) : (
              <div className="flex items-center justify-between"><dt className="text-djassa-black/70">Paiement en espèces</dt><dd className="font-semibold text-djassa-black">Directement au vendeur</dd></div>
            )}
            {devisAttendu && (
              <>
                {devisEnCours ? (
                  <div className="flex items-center justify-between gap-3" aria-live="polite">
                    <dt className="text-djassa-black/70">Livraison</dt>
                    <dd className="font-DM-Sans text-xs text-djassa-black/70">Estimation du tarif livreur…</dd>
                  </div>
                ) : devisQuery.isError ? (
                  <div className="flex items-center justify-between gap-3">
                    <dt className="shrink-0 text-djassa-black/70">Livraison</dt>
                    <dd className="min-w-0 font-DM-Sans text-xs text-djassa-black/70">Tarif livreur indisponible pour le moment</dd>
                  </div>
                ) : livreurDisponible ? (
                  <div className="flex items-center justify-between gap-3">
                    <dt className="flex min-w-0 items-center gap-1.5 text-djassa-black/70">
                      <Truck size={16} className="shrink-0" aria-hidden="true" />
                      <span className="min-w-0 [overflow-wrap:anywhere]">Livraison — livreur désigné automatiquement</span>
                    </dt>
                    <dd className="shrink-0 font-semibold text-djassa-black">{formatFCFA(tarifLivreurSnapshot)}</dd>
                  </div>
                ) : devisData && devisData.disponible === false ? (
                  <div className="flex items-start gap-2 rounded-[5px] bg-amber-50 px-3 py-2.5 text-xs text-amber-900" role="status">
                    <AlertTriangle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
                    <span>Aucun livreur disponible pour cette commune : laissez le champ vide pour une remise en main propre.</span>
                  </div>
                ) : null}
              </>
            )}
            <div className="my-2" />
            <div className="flex items-center justify-between">
              <dt className="font-spacegrotesk font-extrabold text-djassa-black">{effectivePayMode === 'escrow' ? 'Total' : 'Total en espèces'}</dt>
              <dd className="font-spacegrotesk text-lg font-extrabold text-djassa-red">{formatFCFA(effectivePayMode === 'escrow' ? totalEstime : prix)}</dd>
            </div>
          </dl>

          <fieldset className="mt-4">
            <legend className="font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-djassa-black">Mode de paiement</legend>
            <div className="mt-2 grid gap-2">
              <label className="block cursor-pointer">
                <input type="radio" name="mode-paiement" value="escrow" className="peer sr-only" checked={effectivePayMode === 'escrow'} onChange={() => { setPayMode('escrow'); setFormError(''); }} />
                <span className="flex items-start gap-2.5 rounded-[5px] bg-white p-3 ring-2 ring-transparent transition peer-checked:bg-djassa-cloud peer-focus-visible:ring-djassa-red/40">
                  <span className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] ${effectivePayMode === 'escrow' ? 'bg-[#780000] text-white' : 'bg-[#780000]/10 text-[#780000]'}`}>
                    <ShieldCheck size={18} aria-hidden="true" />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-1.5">
                      <span className="font-spacegrotesk text-xs font-extrabold text-djassa-black">Payer sécurisé par séquestre</span>
                      <span className="rounded-[5px] bg-[#121212] px-1.5 py-0.5 text-xs font-extrabold uppercase tracking-wide text-white">Recommandé</span>
                    </span>
                    <span className="mt-0.5 block font-DM-Sans text-xs leading-relaxed text-djassa-black/65">Votre argent est bloqué par Djassa jusqu’à la remise validée par code PIN.</span>
                  </span>
                </span>
              </label>

              <label className={`block ${cashAvailable ? 'cursor-pointer' : 'cursor-not-allowed opacity-60'}`}>
                <input type="radio" name="mode-paiement" value="cash" className="peer sr-only" checked={effectivePayMode === 'cash'} disabled={!cashAvailable} aria-describedby={!cashAvailable ? 'cash-indisponible' : undefined} onChange={() => { setPayMode('cash'); setFormError(''); }} />
                <span className={`flex items-start gap-2.5 rounded-[5px] p-3 ring-2 ring-transparent transition peer-focus-visible:ring-djassa-red/40 ${cashAvailable ? 'bg-white peer-checked:bg-djassa-cloud' : 'bg-[#EFEFEF]'}`}>
                  <span className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] ${effectivePayMode === 'cash' ? 'bg-[#780000] text-white' : 'bg-[#780000]/10 text-[#780000]'}`}>
                    <Banknote size={18} aria-hidden="true" />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-1.5">
                      <span className="font-spacegrotesk text-xs font-extrabold text-djassa-black">Payer en espèces à la remise</span>
                      <span className="inline-flex items-center gap-0.5 rounded-[5px] bg-[#EFEFEF] px-1.5 py-0.5 text-xs font-extrabold uppercase tracking-wide text-[#121212]/70">
                        <AlertTriangle size={16} aria-hidden="true" /> Moins protégé
                      </span>
                    </span>
                    <span className="mt-0.5 block font-DM-Sans text-xs leading-relaxed text-djassa-black/65">Vous payez directement le vendeur au rendez-vous, en main propre.</span>
                    {!cashAvailable && (
                      <span id="cash-indisponible" className="mt-1 flex items-start gap-1.5 font-DM-Sans text-xs font-semibold leading-relaxed text-djassa-black/70">
                        <AlertTriangle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
                        <span>Indisponible : cet article inclut des frais de livraison</span>
                      </span>
                    )}
                  </span>
                </span>
              </label>
            </div>
          </fieldset>

          {effectivePayMode === 'cash' ? (
            <>
              <div className="mt-3 space-y-3 rounded-[5px] bg-djassa-cloud/60 p-3">
                <div>
                  <label htmlFor="rdv-lieu" className="label">Lieu du rendez-vous</label>
                  <textarea
                    id="rdv-lieu"
                    rows={2}
                    maxLength={MAX_LIEU}
                    className="input-auth resize-none"
                    placeholder="Ex. Cocody, devant la station Total"
                    value={lieu}
                    onChange={(e) => { setLieu(e.target.value); if (formError) setFormError(''); }}
                    aria-describedby="rdv-lieu-compteur"
                  />
                  <p id="rdv-lieu-compteur" className="mt-1 text-right font-DM-Sans text-xs text-djassa-black/55">{lieu.length}/{MAX_LIEU}</p>
                </div>
                <div>
                  <label htmlFor="rdv-date" className="label">Date et heure</label>
                  <input
                    id="rdv-date"
                    type="datetime-local"
                    onFocus={(e) => { if (!e.currentTarget.min) e.currentTarget.min = toLocalInputValue(new Date()); }}
                    className="input-auth"
                    value={rdvAt}
                    onChange={(e) => { setRdvAt(e.target.value); if (formError) setFormError(''); }}
                    aria-describedby="rdv-date-aide"
                  />
                  <p id="rdv-date-aide" className="mt-1 font-DM-Sans text-xs text-djassa-black/55">Choisissez une date future.</p>
                </div>
              </div>

              <div className="mt-3 flex items-start gap-2 rounded-[5px] bg-djassa-cloud px-3 py-2.5 text-xs text-djassa-black/70">
                <AlertTriangle size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
                <span><strong className="text-djassa-black">Moins protégé</strong> — vous payez directement le vendeur au rendez-vous. Aucun recours Djassa en cas de litige sur ce paiement.</span>
              </div>

              {formError && (
                <p role="alert" className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 font-DM-Sans text-xs font-semibold text-djassa-black">
                  <AlertTriangle size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
                  <span>{formError}</span>
                </p>
              )}

              <button className="btn-red mt-4 w-full" onClick={startCash} disabled={busy}>
                {busy ? <Spinner size={18} /> : <Banknote size={18} aria-hidden="true" />}
                Proposer le rendez-vous
              </button>
            </>
          ) : (
            <>
              <div className="mt-3 flex items-start gap-2 rounded-[5px] bg-djassa-cloud border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] px-3 py-2.5 text-xs text-djassa-black/70">
                <Lock size={16} className="mt-0.5 shrink-0 text-djassa-black" aria-hidden="true" />
                <span><strong className="text-djassa-black">Séquestre Djassa</strong> — le vendeur ne reçoit rien tant que vous n’avez pas validé la remise avec votre code PIN à 4 chiffres.</span>
              </div>

              {livraisonProposee && (
                <div className="mt-3">
                  <label htmlFor="commune-destination" className="label">Commune de destination</label>
                  <select
                    id="commune-destination"
                    className="input-auth"
                    value={communeDest}
                    onChange={(e) => { setCommuneDest(e.target.value); if (formError) setFormError(''); }}
                    aria-describedby="commune-destination-aide"
                  >
                    <option value="">Remise en main propre (sans livreur)</option>
                    {COMMUNES.map((commune) => <option key={commune} value={commune}>{commune}</option>)}
                  </select>
                  <p id="commune-destination-aide" className="mt-1 font-DM-Sans text-xs text-djassa-black/55">
                    Laissez vide pour une remise en main propre. Si vous renseignez la commune, un livreur éligible sera désigné automatiquement et son tarif s’ajoutera au total.
                  </p>
                </div>
              )}

              <button className="btn-red mt-4 w-full" onClick={startPayment} disabled={busy}>
                {busy ? <Spinner size={18} /> : <Smartphone size={18} aria-hidden="true" />}
                Payer via Mobile Money (Wave, OM, MTN, Moov)
              </button>
              <div className="mt-2 flex items-center justify-center gap-2 opacity-70">
                <span className="text-xs font-bold uppercase tracking-widest text-djassa-black/70">Wave</span>
                <span className="text-djassa-black/20">•</span>
                <span className="text-xs font-bold uppercase tracking-widest text-djassa-black/70">Orange Money</span>
                <span className="text-djassa-black/20">•</span>
                <span className="text-xs font-bold uppercase tracking-widest text-djassa-black/70">MTN MoMo</span>
                <span className="text-djassa-black/20">•</span>
                <span className="text-xs font-bold uppercase tracking-widest text-djassa-black/70">Moov</span>
              </div>
            </>
          )}
        </>
      )}

      {step === 'paying' && session && (
        <>
          <div className="flex flex-col items-center py-2 text-center">
            <Wallet size={44} className="text-djassa-red" />
            <h4 className="mt-3 font-spacegrotesk text-base font-extrabold text-djassa-black">Session GeniusPay créée</h4>
            <p className="mt-1 text-xs text-djassa-black/70">Référence : <span className="font-mono font-semibold text-djassa-black">{session.geniuspay_ref}</span> · {formatFCFA(session.total)}</p>

            {session.mock && import.meta.env.DEV ? (
              <div className="mt-4 w-full rounded-[5px] bg-amber-50 p-3 text-left text-xs text-amber-900">
                <p className="font-spacegrotesk font-bold">Mode démonstration (sans clés GeniusPay)</p>
                <p className="mt-1">Sur un vrai appareil, vous seriez redirigé vers le widget Mobile Money. Ici, simulez la confirmation de paiement :</p>
              </div>
            ) : paymentUrl ? (
              <a href={paymentUrl} target="_blank" rel="noreferrer" className="btn-black mt-4 w-full">
                Ouvrir le widget GeniusPay <ExternalLink size={16} />
              </a>
            ) : (
              <p className="mt-4 w-full rounded-[5px] bg-amber-50 p-3 text-xs text-amber-900">
                Lien de paiement indisponible. Fermez cette fenêtre et réessayez.
              </p>
            )}
          </div>

          {session.mock && import.meta.env.DEV && (
            <button className="btn-red mt-4 w-full" onClick={simulateWebhook} disabled={busy}>
              {busy ? <Spinner size={18} /> : <ShieldCheck size={18} />}
              Simuler le paiement réussi (dev)
            </button>
          )}

          <button
            type="button"
            className="btn-outline mt-3 w-full"
            onClick={() => { setStep('recap'); setSession(null); setBusy(false); setFormError(''); }}
            disabled={busy}
          >
            Changer de mode
          </button>
        </>
      )}

      {step === 'held' && (
        <div className="flex flex-col items-center py-2 text-center">
          <span className="flex h-20 w-20 items-center justify-center rounded-[5px] bg-emerald-50">
            <ShieldCheck size={42} className="text-emerald-600" />
          </span>
          <h4 className="mt-4 font-spacegrotesk text-lg font-extrabold text-djassa-black">Fonds bloqués en séquestre</h4>
          <p className="mt-1 max-w-xs text-sm text-djassa-black/70">Votre code PIN à 4 chiffres vous a été envoyé par e-mail. Au moment de la remise physique, communiquez-le au vendeur — c'est lui qui le saisit pour libérer les fonds.</p>
          {import.meta.env.DEV && (
            <a href="http://127.0.0.1:8025" target="_blank" rel="noreferrer" className="btn-outline btn-sm mt-4">
              Voir l'e-mail dans Mailpit (dev) <ExternalLink size={16} />
            </a>
          )}
          <button className="btn-black mt-2 w-full" onClick={reset}>C'est compris <ArrowRight size={16} /></button>
        </div>
      )}

      {step === 'cod' && (
        <div className="flex flex-col items-center py-2 text-center">
          <span className="flex h-20 w-20 items-center justify-center rounded-[5px] bg-djassa-cloud">
            <Handshake size={42} className="text-[#780000]" aria-hidden="true" />
          </span>
          <h4 className="mt-4 font-spacegrotesk text-lg font-extrabold text-djassa-black">Rendez-vous proposé</h4>
          <p className="mt-1 max-w-xs text-sm text-djassa-black/70">Le vendeur doit accepter le rendez-vous dans la messagerie. Le paiement se fera en espèces sur place, à la remise de l’article.</p>
          <dl className="mt-4 w-full space-y-2 rounded-[5px] bg-djassa-cloud p-3 text-left text-xs">
            <div className="flex items-start gap-2">
              <dt className="mt-0.5 shrink-0 text-djassa-black/50"><MapPin size={16} aria-hidden="true" /></dt>
              <dd className="min-w-0 font-semibold text-djassa-black [overflow-wrap:anywhere]">{lieu.trim()}</dd>
            </div>
            <div className="flex items-start gap-2">
              <dt className="mt-0.5 shrink-0 text-djassa-black/50"><CalendarClock size={16} aria-hidden="true" /></dt>
              <dd className="min-w-0 font-semibold text-djassa-black">{formatRendezVous(rdvAt)}</dd>
            </div>
          </dl>
          <button className="btn-black mt-4 w-full" onClick={reset}>C’est compris <ArrowRight size={16} /></button>
        </div>
      )}
    </Modal>
  );
}
