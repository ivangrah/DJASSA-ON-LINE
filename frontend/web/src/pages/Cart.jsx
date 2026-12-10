import { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { usePageReveal } from '../hooks/usePageReveal';
import { useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, ArrowLeft, ArrowRight, BadgeCheck, Banknote, CalendarClock, CheckCircle2, CreditCard, Handshake, Loader2,
  MapPin, PackageOpen, ShieldCheck, Smartphone, Trash2, Wallet,
} from 'lucide-react';
import { api } from '../lib/api';
import { safeUrl } from '../lib/affichage';
import { useCart } from '../context/CartContext';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { formatFCFA } from '../lib/format';
import { animateDeleteExit } from '../utils/actionFeedback';

const REASSURANCE = [
  { icon: ShieldCheck, title: 'Paiement sécurisé', text: 'Fonds bloqués en séquestre jusqu’à la remise.' },
  { icon: Wallet, title: 'Mobile Money', text: 'Wave, Orange Money, MTN et Moov Money.' },
  { icon: BadgeCheck, title: 'Remise contrôlée', text: 'Le vendeur valide la livraison par code PIN.' },
];

// Clés `operateur` vérifiées dans le code : AdminLitiges.jsx:22-27 (mêmes ids côté
// front) et escrow-payment-service config/services.php:34-38 + InitPaymentRequest.php:42
// (Rule::in sur les clés de config('services.frais.operateurs')). Ne pas inventer d'id.
const OPERATEURS = [
  { id: 'wave', icon: Wallet, label: 'Wave' },
  { id: 'orange', icon: Smartphone, label: 'Orange Money' },
  { id: 'mtn', icon: CreditCard, label: 'MTN Money' },
  { id: 'moov', icon: ShieldCheck, label: 'Moov Money' },
];

const MAX_LIEU = 200;

/** Valeur locale `YYYY-MM-DDTHH:mm` attendue par input[type=datetime-local] (patron CheckoutModal). */
function toLocalInputValue(date) {
  const pad = (n) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export default function Cart() {
  const toast = useToast();
  const scope = useRef(null);
  usePageReveal(scope);
  const queryClient = useQueryClient();
  const { items, count, subtotal, fees, total, remove, clear } = useCart();
  const { dashboardPath, isAuthenticated } = useAuth();
  const [phase, setPhase] = useState('idle'); // idle | processing | done
  const [results, setResults] = useState([]);
  const [errors, setErrors] = useState([]);
  // Mode réel choisi au panier : séquestre en ligne ou espèces à la remise.
  // `checkoutMode` fige le mode au moment du clic pour adapter l'écran de fin.
  const [payMode, setPayMode] = useState('online'); // online | cod
  const [checkoutMode, setCheckoutMode] = useState('online');
  const [operateur, setOperateur] = useState('wave');
  const [lieu, setLieu] = useState('');
  const [rdvAt, setRdvAt] = useState('');
  const [formError, setFormError] = useState('');
  // Sessions mock DEV en attente : aucune confirmation automatique, simulation explicite seulement.
  const [testSessions, setTestSessions] = useState([]);
  const [simulatingId, setSimulatingId] = useState(null);

  const isCod = payMode === 'cod';
  const displayFees = isCod ? 0 : fees;
  const displayTotal = isCod ? subtotal : total;

  /** Mêmes validations que CheckoutModal.startCash ; retourne { point, whenIso } ou null. */
  const validateCash = () => {
    const point = lieu.trim();
    if (!point) { setFormError('Indiquez un lieu de rendez-vous.'); return null; }
    if (point.length > MAX_LIEU) { setFormError(`Le lieu de rendez-vous ne doit pas dépasser ${MAX_LIEU} caractères.`); return null; }
    if (!rdvAt) { setFormError('Choisissez une date et une heure de rendez-vous.'); return null; }
    const when = new Date(rdvAt);
    if (Number.isNaN(when.getTime())) { setFormError('Date de rendez-vous invalide.'); return null; }
    if (when.getTime() <= Date.now()) { setFormError('Le rendez-vous doit être fixé dans le futur.'); return null; }
    setFormError('');
    return { point, whenIso: when.toISOString() };
  };

  /** Patron CheckoutModal.simulateWebhook : POST webhook puis relecture de la tx. */
  const simulateMockPayment = async (entry) => {
    if (!entry?.geniuspay_ref || simulatingId) return;
    setSimulatingId(entry.id);
    try {
      await api.post('/webhooks/geniuspay', { reference: entry.geniuspay_ref, status: 'success' });
      const { data: txData } = await api.get(`/transactions/${entry.transactionId}`);
      queryClient.invalidateQueries({ queryKey: ['transactions'] });
      queryClient.invalidateQueries({ queryKey: ['products'] });
      if ((txData?.data?.escrow_status ?? txData?.escrow_status) === 'held') {
        setTestSessions((prev) => prev.filter((s) => s.id !== entry.id));
        setResults((prev) => [...prev, { ...entry, transactionId: entry.transactionId, ref: entry.geniuspay_ref }]);
        remove(entry.id);
        toast.success('Paiement confirmé — fonds bloqués en séquestre.');
      } else {
        toast.info('Webhook traité — vérifiez vos transactions.');
      }
    } catch {
      toast.error('Échec de la simulation du webhook.');
    } finally {
      setSimulatingId(null);
    }
  };

  const checkout = async () => {
    if (!items.length || phase === 'processing') return;
    // Mode espèces : valider lieu/date AVANT tout appel (mêmes règles que CheckoutModal.startCash).
    const cash = isCod ? validateCash() : null;
    if (isCod && !cash) return;

    setCheckoutMode(payMode);
    setPhase('processing');
    setErrors([]);
    setResults([]);
    setTestSessions([]);
    const ok = [];
    const failed = [];
    const paymentLinks = [];
    const mockSessions = [];

    for (const item of items) {
      try {
        const { data: session } = await api.post('/payments/geniuspay/init', isCod
          ? {
            type: 'achat',
            article_id: item.id,
            mode_paiement: 'cod',
            mode_remise: 'main_propre',
            point_rendez_vous: cash.point,
            rendez_vous_at: cash.whenIso,
          }
          : { type: 'achat', article_id: item.id, operateur });

        if (isCod) {
          // Succès sans payment_url = rendez-vous proposé au vendeur (patron CheckoutModal.startCash).
          ok.push({
            ...item,
            transactionId: session.transaction_id ?? session.transactionId ?? null,
            ref: session.geniuspay_ref ?? 'Rendez-vous proposé',
          });
        } else if (session.mock && import.meta.env.DEV) {
          // DEV mock : JAMAIS de webhook automatique. L'article attend une simulation explicite.
          mockSessions.push({
            ...item,
            transactionId: session.transaction_id,
            ref: session.geniuspay_ref,
            geniuspay_ref: session.geniuspay_ref,
          });
        } else {
          paymentLinks.push({ ...item, url: session.payment_url, ref: session.geniuspay_ref, transactionId: session.transaction_id });
        }
      } catch (err) {
        failed.push({ ...item, error: err.response?.data?.message ?? 'Impossible d’initier le paiement' });
      }
    }

    setResults(ok);
    setErrors([...failed, ...paymentLinks]);
    setTestSessions(mockSessions);
    queryClient.invalidateQueries({ queryKey: ['transactions'] });
    queryClient.invalidateQueries({ queryKey: ['products'] });

    if (ok.length) {
      ok.forEach((r) => remove(r.id));
      toast.success(isCod
        ? 'Rendez-vous proposé au vendeur.'
        : `${ok.length} article${ok.length > 1 ? 's' : ''} payé${ok.length > 1 ? 's' : ''} — fonds bloqués en séquestre.`);
    }
    setPhase('done');
  };

  if (phase === 'done') {
    // Titre honnête selon l'état réel (priorité : cod confirmé > ligne confirmée >
    // session test en attente > lien de paiement à ouvrir > rien de confirmé).
    const hasPaymentLink = errors.some((e) => Boolean(safeUrl(e.url)));
    const finalTitle = checkoutMode === 'cod' && results.length > 0
      ? 'Rendez-vous proposé !'
      : results.length > 0
        ? 'Paiement confirmé !'
        : testSessions.length > 0
          ? 'Paiement en attente — mode test local'
          : hasPaymentLink
            ? 'Finalisez votre paiement'
            : 'Aucun paiement confirmé';
    const finalMessage = checkoutMode === 'cod' && results.length > 0
      ? 'Rendez-vous proposé au vendeur — il doit l’accepter, vous serez prévenu de son acceptation ou de son refus.'
      : results.length > 0
        ? `${results.length} article${results.length > 1 ? 's' : ''} payé${results.length > 1 ? 's' : ''}. Les fonds sont bloqués en séquestre — le vendeur recevra un code PIN par e-mail pour finaliser la remise.`
        : testSessions.length > 0
          ? 'Aucun paiement n’a été confirmé : session de démonstration sans clés GeniusPay. Simulez la réussite pour vérifier le flux, ou retournez au panier.'
          : hasPaymentLink
            ? 'Ouvrez le lien de paiement ci-dessous pour finaliser votre achat. Aucun paiement n’a été confirmé tant que vous n’avez pas terminé sur le site de paiement.'
            : 'Aucun paiement n’a été confirmé pour le moment. Vérifiez les articles ci-dessous ou retournez au panier.';
    return (
      <div className="mx-auto max-w-2xl px-4 py-10">
        <div className="rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] p-6 text-center shadow-card sm:p-10">
          <div className={`mx-auto flex h-16 w-16 items-center justify-center rounded-[5px] ${results.length > 0 ? 'bg-emerald-50' : 'bg-amber-50'}`}>
            {results.length > 0
              ? <CheckCircle2 size={34} className="text-emerald-600" strokeWidth={2.2} aria-hidden="true" />
              : <AlertTriangle size={34} className="text-amber-600" strokeWidth={2.2} aria-hidden="true" />}
          </div>
          <h1 className="mt-4 font-spacegrotesk text-2xl font-extrabold text-djassa-black">
            {finalTitle}
          </h1>
          <p className="mx-auto mt-2 max-w-md font-DM-Sans text-sm leading-relaxed text-djassa-black/70">
            {finalMessage}
          </p>

          {results.length > 0 && (
            <div className="mt-5 space-y-2 text-left">
              {results.map((r) => (
                <div key={r.id} className="flex items-center gap-3 rounded-[5px] bg-djassa-cream px-3 py-2.5">
                  <CheckCircle2 size={16} className="shrink-0 text-emerald-600" />
                  <span className="min-w-0 flex-1 truncate font-DM-Sans text-xs font-semibold text-djassa-black">{r.titre}</span>
                  <span className="font-DM-Sans text-xs text-djassa-black/70">{r.ref}</span>
                </div>
              ))}
            </div>
          )}

          {testSessions.length > 0 && (
            <div className="mt-4 rounded-[5px] bg-amber-50 p-3 text-left">
              <p className="font-spacegrotesk text-xs font-extrabold text-amber-800">Mode test local</p>
              <p className="mt-1 font-DM-Sans text-xs leading-relaxed text-amber-900">
                Session de démonstration (sans clés GeniusPay) : aucun paiement n’a été confirmé automatiquement. Simulez la réussite pour vérifier le flux.
              </p>
              {testSessions.map((s) => (
                <div key={s.id} className="mt-2 flex flex-wrap items-center gap-2 rounded-[5px] bg-white px-3 py-2">
                  <span className="min-w-0 flex-1 truncate font-DM-Sans text-xs font-semibold text-djassa-black" title={s.titre}>{s.titre}</span>
                  <span className="font-DM-Sans text-xs text-djassa-black/70">{s.ref}</span>
                  <button
                    type="button"
                    onClick={() => simulateMockPayment(s)}
                    disabled={simulatingId !== null}
                    className="inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] bg-[#780000] px-3 py-2 font-DM-Sans text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-[#121212] disabled:opacity-60"
                  >
                    {simulatingId === s.id ? <Loader2 size={16} className="animate-spin" /> : <ShieldCheck size={16} aria-hidden="true" />}
                    Simuler la réussite (test local)
                  </button>
                </div>
              ))}
            </div>
          )}

          {errors.length > 0 && (
            <div className="mt-4 rounded-[5px] bg-amber-50 p-3 text-left">
              <p className="font-spacegrotesk text-xs font-extrabold text-amber-800">À traiter :</p>
              {errors.map((e) => {
                // e.url vient du serveur : jamais de javascript:/data:/protocol-relative.
                const paymentUrl = safeUrl(e.url);
                return (
                  <p key={e.id} className="mt-1 font-DM-Sans text-xs text-amber-900">
                    • {e.titre} — {paymentUrl ? <a href={paymentUrl} target="_blank" rel="noreferrer" className="underline">ouvrir le paiement</a> : (e.error ?? 'Lien de paiement indisponible')}
                  </p>
                );
              })}
            </div>
          )}

          <div className="mt-6 flex flex-wrap justify-center gap-2">
            <Link
              to={dashboardPath === '/dashboard-pro' ? '/dashboard-pro/achats' : '/dashboard?onglet=achats'}
              className="btn-red btn-sm"
            >
              Voir mes achats <ArrowRight size={16} />
            </Link>
            <button onClick={() => { setPhase('idle'); setResults([]); setErrors([]); setTestSessions([]); setSimulatingId(null); }} className="btn-outline btn-sm">Retour au panier</button>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div ref={scope} data-reveal className="mx-auto max-w-6xl px-3 py-4 sm:px-6 sm:py-6 md:py-8">
      <div className="rounded-[5px] p-4 text-white shadow-card sm:p-6 md:p-8" style={{ background: 'linear-gradient(135deg, #780000 0%, #4A0000 60%, #140505 100%)' }}>
        <nav className="font-DM-Sans text-xs text-white/55" aria-label="Fil d’Ariane">
          <Link to="/" className="hover:text-white">Accueil</Link> <span className="px-1">/</span>
          <span className="font-semibold text-white">Panier</span>
        </nav>

        <div className="mt-2 flex items-center justify-between gap-4">
          <div className="min-w-0">
            <h1 className="font-spacegrotesk text-[34px] font-extrabold uppercase leading-none tracking-[0.16em] text-white sm:text-[46px]">
              Panier<span className="text-white/55">.</span>
            </h1>
            <p className="mt-2 font-DM-Sans text-xs text-white/70">
              Révision de {count} article{count > 1 ? 's' : ''} · {formatFCFA(displayTotal)}
            </p>
          </div>
          <img
            src="/images/illustrations/shopper-phone.webp"
            alt=""
            aria-hidden="true"
            className="art-warm pointer-events-none h-24 w-auto shrink-0 select-none object-contain drop-shadow-[0_12px_24px_rgba(0,0,0,0.25)] sm:h-32 lg:h-40"
           loading="lazy" decoding="async" />
        </div>

      {/* Réassurance — infos réelles du produit */}
      <div className="mt-5 grid gap-3 sm:grid-cols-3">
        {REASSURANCE.map(({ icon: Icon, title, text }) => (
          <div key={title} className="flex items-start gap-2.5 rounded-[5px] bg-white/10 p-3">
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] bg-white/15 text-white">
              <Icon size={18} />
            </span>
            <div className="min-w-0">
              <p className="font-spacegrotesk text-xs font-extrabold text-white">{title}</p>
              <p className="mt-0.5 font-DM-Sans text-xs leading-relaxed text-white/65">{text}</p>
            </div>
          </div>
        ))}
      </div>

      {items.length === 0 ? (
        <section className="mt-5 overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card">
          <div className="flex flex-col items-center px-4 py-10 text-center sm:flex-row sm:gap-8 sm:px-10 sm:py-12 sm:text-left">
            <img
              src="/images/cart-basket-receipt.webp"
              alt=""
              aria-hidden="true"
              className="art-warm h-44 w-auto shrink-0 select-none object-contain sm:h-56"
             loading="lazy" decoding="async" />
            <div className="mt-5 sm:mt-0">
              <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-djassa-red/10 px-2.5 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-djassa-red">
                <PackageOpen size={16} /> Panier vide
              </span>
              <h2 className="mt-3 font-spacegrotesk text-[22px] font-extrabold leading-tight text-djassa-black sm:text-[28px]">
                Votre panier attend<br />son premier article<span className="text-djassa-red">.</span>
              </h2>
              <p className="mt-2 max-w-md font-DM-Sans text-[12px] leading-relaxed text-djassa-black/60">
                Explorez le marché, trouvez un coup de cœur en occasion, neuf ou troc, et ajoutez-le ici pour payer en toute sécurité.
              </p>
              <Link to="/#feed" className="btn-red mt-5 inline-flex">
                Explorer le marché <ArrowRight size={16} />
              </Link>
            </div>
          </div>
        </section>
      ) : (
        <div className="mt-5 grid gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
          {/* Liste des articles */}
          <section className="rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card">
            <div className="flex items-center justify-between gap-3 p-4 sm:p-5">
              <h2 className="font-spacegrotesk text-[12px] font-extrabold uppercase tracking-[0.16em] text-djassa-black/60">
                Vos articles
              </h2>
              <span className="font-spacegrotesk text-xs font-extrabold tabular-nums text-djassa-red">
                {count} article{count > 1 ? 's' : ''}
              </span>
            </div>

            <div className="space-y-3 p-4 pt-0 sm:p-5 sm:pt-0">
              {items.map((item, index) => (
                <article key={item.id} data-cart-item={item.id} className="flex flex-wrap items-center gap-3 rounded-[5px] bg-djassa-cream p-3 transition-colors">
                  <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-[5px] bg-white font-spacegrotesk text-xs font-extrabold tabular-nums text-djassa-red">
                    {String(index + 1).padStart(2, '0')}
                  </span>
                  <Link to={`/article/${item.id}`} className="h-20 w-20 shrink-0 overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] sm:h-24 sm:w-24">
                    {item.image ? (
                      <img src={item.image} alt={item.titre} className="h-full w-full object-cover"  loading="lazy" decoding="async" />
                    ) : (
                      <div className="flex h-full w-full items-center justify-center font-spacegrotesk text-sm font-extrabold text-djassa-black/15">Djassa</div>
                    )}
                  </Link>
                  <div className="min-w-0 flex-1">
                    <Link to={`/article/${item.id}`} className="line-clamp-2 font-spacegrotesk text-[12.5px] font-bold leading-snug text-djassa-black transition hover:text-djassa-red">
                      {item.titre}
                    </Link>
                    <p className="mt-0.5 truncate font-DM-Sans text-xs text-djassa-black/55">
                      {item.boutique ?? 'Particulier'}{item.quartier ? ` · ${item.quartier}` : item.ville ? ` · ${item.ville}` : ''}
                    </p>
                    <p className="mt-1 font-DM-Sans text-xs tabular-nums text-djassa-black/60">
                      {formatFCFA(item.prix)} <span className="text-djassa-black/40">/ unité</span>
                    </p>
                  </div>
                  <div className="flex items-center gap-3 sm:gap-5">
                    <span className="font-spacegrotesk text-[14px] font-extrabold tabular-nums text-[#780000]">
                      {formatFCFA(item.prix)}
                    </span>
                    <button
                      type="button"
                      onClick={async () => {
                        const el = document.querySelector(`[data-cart-item="${CSS.escape(String(item.id))}"]`);
                        await animateDeleteExit(el);
                        remove(item.id);
                      }}
                      aria-label={`Retirer ${item.titre}`}
                      className="flex h-11 w-11 items-center justify-center rounded-[5px] text-djassa-black/45 transition hover:bg-white hover:text-djassa-red active:scale-[0.98]"
                    >
                      <Trash2 size={20} />
                    </button>
                  </div>
                </article>
              ))}
            </div>

            <div className="flex items-center justify-between gap-3 p-4 sm:p-5">
              <Link to="/" className="inline-flex min-h-[44px] items-center gap-1.5 px-2 font-DM-Sans text-xs font-semibold text-djassa-black/60 transition hover:text-djassa-red">
                <ArrowLeft size={16} /> Retour à la boutique
              </Link>
              <img src="/images/cart-floating-products.webp" alt="" aria-hidden="true" className="art-warm h-14 w-auto select-none object-contain"  loading="lazy" decoding="async" />
            </div>
          </section>

          {/* Paiement + récapitulatif */}
          <aside className="space-y-4">
            <div className="rounded-[5px] bg-[#0A0A0A] p-5 text-white shadow-card">
              <h2 className="font-spacegrotesk text-[12px] font-extrabold uppercase tracking-[0.16em]">Détails du paiement</h2>
              <fieldset className="mt-3">
                <legend className="font-DM-Sans text-xs font-bold text-white/70">Mode de remise et de paiement</legend>
                <div className="mt-2 grid gap-2">
                  <label className="block cursor-pointer">
                    <input
                      type="radio"
                      name="cart-mode-remise"
                      value="online"
                      className="peer sr-only"
                      checked={payMode === 'online'}
                      onChange={() => { setPayMode('online'); setFormError(''); }}
                    />
                    <span className={`flex min-h-[44px] items-start gap-2.5 rounded-[5px] p-3 transition peer-focus-visible:ring-2 peer-focus-visible:ring-white ${payMode === 'online' ? 'bg-white text-[#121212]' : 'bg-white/10 text-white hover:bg-white/15'}`}>
                      <span className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] ${payMode === 'online' ? 'bg-[#780000] text-white' : 'bg-white/15 text-white'}`}>
                        <ShieldCheck size={18} aria-hidden="true" />
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block font-DM-Sans text-xs font-extrabold">Paiement en ligne sécurisé</span>
                        <span className={`mt-0.5 block font-DM-Sans text-xs leading-relaxed ${payMode === 'online' ? 'text-[#121212]/65' : 'text-white/65'}`}>
                          Séquestre Mobile Money, remise en main propre validée par code PIN.
                        </span>
                      </span>
                    </span>
                  </label>

                  <label className="block cursor-pointer">
                    <input
                      type="radio"
                      name="cart-mode-remise"
                      value="cod"
                      className="peer sr-only"
                      checked={payMode === 'cod'}
                      onChange={() => { setPayMode('cod'); setFormError(''); }}
                    />
                    <span className={`flex min-h-[44px] items-start gap-2.5 rounded-[5px] p-3 transition peer-focus-visible:ring-2 peer-focus-visible:ring-white ${payMode === 'cod' ? 'bg-white text-[#121212]' : 'bg-white/10 text-white hover:bg-white/15'}`}>
                      <span className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] ${payMode === 'cod' ? 'bg-[#780000] text-white' : 'bg-white/15 text-white'}`}>
                        <Banknote size={18} aria-hidden="true" />
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block font-DM-Sans text-xs font-extrabold">Espèces à la remise</span>
                        <span className={`mt-0.5 block font-DM-Sans text-xs leading-relaxed ${payMode === 'cod' ? 'text-[#121212]/65' : 'text-white/65'}`}>
                          Vous payez directement le vendeur au rendez-vous, en main propre.
                        </span>
                      </span>
                    </span>
                  </label>
                </div>
              </fieldset>

              {payMode === 'online' ? (
                <fieldset className="mt-4">
                  <legend className="font-DM-Sans text-xs font-bold text-white/70">Opérateur Mobile Money</legend>
                  <div className="mt-2 grid grid-cols-2 gap-2">
                    {OPERATEURS.map(({ id, icon: Icon, label }) => (
                      <label key={id} className="block cursor-pointer">
                        <input
                          type="radio"
                          name="cart-operateur"
                          value={id}
                          className="peer sr-only"
                          checked={operateur === id}
                          onChange={() => setOperateur(id)}
                        />
                        <span className={`flex min-h-[44px] items-center gap-2 rounded-[5px] px-2.5 py-2 font-DM-Sans text-xs font-semibold transition peer-focus-visible:ring-2 peer-focus-visible:ring-white ${operateur === id ? 'bg-white text-[#121212]' : 'bg-white/10 text-white/85 hover:bg-white/15'}`}>
                          <Icon size={16} aria-hidden="true" className={operateur === id ? 'text-[#780000]' : 'text-white'} /> {label}
                        </span>
                      </label>
                    ))}
                  </div>
                </fieldset>
              ) : (
                <div className="mt-4 space-y-3">
                  <div>
                    <label htmlFor="cart-rdv-lieu" className="flex items-center gap-1.5 font-DM-Sans text-xs font-bold text-white">
                      <MapPin size={16} aria-hidden="true" /> Lieu du rendez-vous
                    </label>
                    <textarea
                      id="cart-rdv-lieu"
                      rows={2}
                      maxLength={MAX_LIEU}
                      value={lieu}
                      onChange={(e) => { setLieu(e.target.value); if (formError) setFormError(''); }}
                      placeholder="Ex. Cocody, devant la station Total"
                      aria-describedby="cart-rdv-lieu-compteur"
                      className="mt-1 w-full resize-none rounded-[5px] bg-white px-3 py-2 font-DM-Sans text-sm text-[#121212] outline-none transition placeholder:text-[#121212]/45 focus:ring-2 focus:ring-white"
                    />
                    <p id="cart-rdv-lieu-compteur" className="mt-1 text-right font-DM-Sans text-xs tabular-nums text-white/60">{lieu.length}/{MAX_LIEU}</p>
                  </div>
                  <div>
                    <label htmlFor="cart-rdv-date" className="flex items-center gap-1.5 font-DM-Sans text-xs font-bold text-white">
                      <CalendarClock size={16} aria-hidden="true" /> Date et heure
                    </label>
                    <input
                      id="cart-rdv-date"
                      type="datetime-local"
                      value={rdvAt}
                      onFocus={(e) => { if (!e.currentTarget.min) e.currentTarget.min = toLocalInputValue(new Date()); }}
                      onChange={(e) => { setRdvAt(e.target.value); if (formError) setFormError(''); }}
                      aria-describedby="cart-rdv-date-aide"
                      className="mt-1 min-h-[44px] w-full rounded-[5px] bg-white px-3 py-2 font-DM-Sans text-sm text-[#121212] outline-none transition focus:ring-2 focus:ring-white"
                    />
                    <p id="cart-rdv-date-aide" className="mt-1 font-DM-Sans text-xs text-white/55">Choisissez une date future.</p>
                  </div>
                </div>
              )}

              {formError && (
                <p role="alert" className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-white px-3 py-2.5 font-DM-Sans text-xs font-semibold text-[#121212]">
                  <AlertTriangle size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
                  <span>{formError}</span>
                </p>
              )}

              <div className="mt-4 flex items-center gap-3">
                <img src="/images/cart-basket-receipt.webp" alt="" aria-hidden="true" className="art-warm h-16 w-16 shrink-0 select-none object-contain"  loading="lazy" decoding="async" />
                <p className="font-DM-Sans text-xs leading-relaxed text-white/55">
                  {isCod
                    ? 'Paiement en espèces directement au vendeur lors du rendez-vous — le vendeur doit d’abord accepter le lieu et la date proposés.'
                    : 'Les fonds sont séquestrés jusqu’à la remise de l’article et la validation du code PIN par le vendeur.'}
                </p>
              </div>
            </div>

            <div className="rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] p-5 shadow-card">
              <h2 className="font-spacegrotesk text-[12px] font-extrabold uppercase tracking-[0.16em] text-djassa-black/60">Récapitulatif</h2>
              <dl className="mt-4 space-y-3 font-DM-Sans text-[12px]">
                <div className="flex justify-between text-djassa-black/65">
                  <dt>Sous-total ({count} article{count > 1 ? 's' : ''})</dt>
                  <dd className="font-semibold tabular-nums text-djassa-black">{formatFCFA(subtotal)}</dd>
                </div>
                {isCod ? (
                  <div className="flex justify-between gap-3 text-djassa-black/65">
                    <dt className="min-w-0 [overflow-wrap:anywhere]">Paiement en espèces — directement au vendeur</dt>
                    <dd className="shrink-0 font-semibold tabular-nums text-djassa-black">{formatFCFA(displayFees)}</dd>
                  </div>
                ) : (
                  <div className="flex justify-between text-djassa-black/65">
                    <dt>Frais de séquestre (3%)</dt>
                    <dd className="font-semibold tabular-nums text-djassa-black">{formatFCFA(displayFees)}</dd>
                  </div>
                )}
                <div className="flex items-baseline justify-between pt-2">
                  <dt className="font-spacegrotesk text-sm font-extrabold text-djassa-black">Total</dt>
                  <dd className="font-spacegrotesk text-[22px] font-extrabold tabular-nums tracking-tight text-[#780000]">{formatFCFA(displayTotal)}</dd>
                </div>
              </dl>

              {!isAuthenticated ? (
                <Link to="/login" state={{ from: '/panier' }} className="btn-red mt-5 w-full">
                  <Wallet size={16} /> Se connecter pour payer
                </Link>
              ) : phase === 'processing' ? (
                <button disabled className="btn mt-5 w-full !bg-[#0A0A0A] !text-white">
                  <Loader2 size={16} className="animate-spin" /> Traitement en cours…
                </button>
              ) : (
                <button onClick={checkout} className="btn-red mt-5 w-full">
                  {isCod ? <Handshake size={16} aria-hidden="true" /> : <Wallet size={16} aria-hidden="true" />}
                  {isCod ? `Proposer le rendez-vous · ${formatFCFA(displayTotal)} en espèces` : `Payer ${formatFCFA(displayTotal)}`}
                </button>
              )}
              {!isAuthenticated && (
                <p className="mt-2 font-DM-Sans text-xs text-djassa-black/55">
                  Votre panier est conservé sur cet appareil.
                </p>
              )}
              <button onClick={clear} className="mt-3 flex min-h-[44px] w-full items-center justify-center font-DM-Sans text-xs font-semibold text-djassa-black/55 transition hover:text-djassa-red">
                Vider le panier
              </button>
            </div>
          </aside>
        </div>
      )}
      </div>
    </div>
  );
}
