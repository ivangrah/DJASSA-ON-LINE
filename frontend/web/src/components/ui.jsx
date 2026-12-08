import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { AlertTriangle, X } from 'lucide-react';
import { gsap } from 'gsap';
import { playErrorThud } from '../utils/soundEffects';

/* ---------- Spinner ---------- */
export function Spinner({ size = 22, className = '' }) {
  return (
    <span
      className={`inline-block animate-spin rounded-full border-[3px]  border-t-djassa-red ${className}`}
      style={{ width: size, height: size }}
      aria-label="Chargement"
    />
  );
}

/* ---------- Skeletons ---------- */
export function ProductCardSkeleton() {
  return (
    <div className="djassa-card">
      <div className="skeleton aspect-[4/5] w-full rounded-[5px]" />
      <div className="space-y-2 p-3">
        <div className="skeleton h-4 w-4/5" />
        <div className="skeleton h-3 w-2/3" />
        <div className="skeleton h-5 w-1/2" />
      </div>
    </div>
  );
}

export function BoutiqueCardSkeleton() {
  return (
    <div className="djassa-card p-4">
      <div className="skeleton h-24 w-full rounded-[5px]" />
      <div className="mt-3 space-y-2">
        <div className="skeleton h-4 w-3/4" />
        <div className="skeleton h-3 w-1/2" />
      </div>
    </div>
  );
}

export function MessageSkeleton() {
  return (
    <div className="flex gap-3 py-3">
      <div className="skeleton h-9 w-9 shrink-0 rounded-full" />
      <div className="flex-1 space-y-2">
        <div className="skeleton h-3 w-1/3" />
        <div className="skeleton h-3 w-4/5" />
      </div>
    </div>
  );
}

export function DashboardSkeleton() {
  return (
    <div className="mx-auto w-full max-w-6xl animate-pulse px-4 py-10 sm:px-6">
      <div className="skeleton h-8 w-56 rounded-[5px]" />
      <div className="mt-6 grid gap-4 sm:grid-cols-3">
        {[0, 1, 2].map((i) => <div key={i} className="skeleton h-24 rounded-[5px]" />)}
      </div>
      <div className="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {Array.from({ length: 6 }).map((_, i) => <ProductCardSkeleton key={i} />)}
      </div>
      <span className="sr-only">Chargement…</span>
    </div>
  );
}

/* ---------- État vide (flat line-art bichrome + accent rouge) ---------- */
export function EmptyState({ title, hint, action, art = 'default', icon: Icon }) {
  const artMap = {
    default: <DefaultEmptyArt />,
    search: <SearchArt />,
    wishlist: <WishlistArt />,
    box: <BoxArt />,
    message: <MessageArt />,
  };

  return (
    <div className="flex flex-col items-center justify-center gap-3 py-14 text-center">
      <div className="flex h-36 w-48 items-center justify-center">
        {Icon ? <Icon size={56} strokeWidth={1.6} className="text-djassa-red" /> : (artMap[art] ?? artMap.default)}
      </div>
      <p className="font-spacegrotesk font-bold text-djassa-black">{title}</p>
      {hint && <p className="max-w-xs text-sm text-djassa-black/70">{hint}</p>}
      {action && <div className="mt-2">{action}</div>}
    </div>
  );
}

function DefaultEmptyArt() {
  return (
    <svg viewBox="0 0 200 160" className="h-full w-full" fill="none" aria-hidden="true">
      <circle cx="100" cy="80" r="52" stroke="#121212" strokeWidth="3" strokeDasharray="10 8" opacity="0.35" />
      <circle cx="100" cy="80" r="30" stroke="#121212" strokeWidth="3" opacity="0.55" />
      <path d="M100 62v36M100 98l-12-12M100 98l12-12" stroke="#121212" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" opacity="0.75" />
      <circle cx="148" cy="46" r="10" fill="#780000" />
      <path d="M145 46l2.2 2.2L152.5 43" stroke="#fff" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function SearchArt() {
  return (
    <svg viewBox="0 0 200 160" className="h-full w-full" fill="none" aria-hidden="true">
      <circle cx="88" cy="72" r="40" stroke="#121212" strokeWidth="6" opacity="0.75" />
      <line x1="118" y1="102" x2="152" y2="136" stroke="#121212" strokeWidth="7" strokeLinecap="round" />
      <path d="M72 66c4-10 14-16 24-15" stroke="#121212" strokeWidth="5" strokeLinecap="round" opacity="0.5" />
      <circle cx="150" cy="42" r="9" fill="#780000" />
    </svg>
  );
}

function WishlistArt() {
  return (
    <svg viewBox="0 0 200 160" className="h-full w-full" fill="none" aria-hidden="true">
      <path d="M60 30h80l-8 26H68L60 30Z" stroke="#121212" strokeWidth="5" strokeLinejoin="round" />
      <path d="M72 62h56l-6 62H78l-6-62Z" stroke="#121212" strokeWidth="5" strokeLinejoin="round" />
      <path d="M92 84h16M92 102h16" stroke="#121212" strokeWidth="4" strokeLinecap="round" opacity="0.5" />
      <circle cx="150" cy="44" r="13" fill="#780000" />
      <path d="M144.5 44l4 4 7-8.5" stroke="#fff" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function BoxArt() {
  return (
    <svg viewBox="0 0 200 160" className="h-full w-full" fill="none" aria-hidden="true">
      <path d="M100 20 L160 52 L160 110 L100 142 L40 110 L40 52 L100 20Z" stroke="#121212" strokeWidth="5" strokeLinejoin="round" />
      <path d="M100 20 L160 52 L100 84 L40 52" stroke="#121212" strokeWidth="5" strokeLinejoin="round" opacity="0.6" />
      <line x1="100" y1="84" x2="100" y2="142" stroke="#121212" strokeWidth="5" opacity="0.6" />
      <circle cx="162" cy="34" r="11" fill="#780000" />
    </svg>
  );
}

function MessageArt() {
  return (
    <svg viewBox="0 0 200 160" className="h-full w-full" fill="none" aria-hidden="true">
      <path d="M40 40h120v64H92l-26 22v-22H40V40Z" stroke="#121212" strokeWidth="5" strokeLinejoin="round" />
      <path d="M64 66h72M64 84h48" stroke="#121212" strokeWidth="4" strokeLinecap="round" opacity="0.5" />
      <circle cx="160" cy="34" r="10" fill="#780000" />
    </svg>
  );
}

/* ---------- Modal / Bottom sheet (mobile-first) ---------- */
export function Modal({ open, onClose, title, children, wide = false, footer, panelRef: panelRefProp }) {
  const panelRef = useRef(null);
  const titleId = useId();

  useEffect(() => {
    if (!open) return undefined;
    const previousFocus = document.activeElement;
    const onKey = (e) => {
      if (e.key === 'Escape') { onClose?.(); return; }
      if (e.key !== 'Tab' || !panelRef.current) return;
      // Piège de focus : cycle Tab à l'intérieur de la modale.
      const focusable = [...panelRef.current.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
      )].filter((el) => el.offsetParent !== null || el === document.activeElement);
      if (focusable.length === 0) { e.preventDefault(); return; }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    };
    window.addEventListener('keydown', onKey);
    document.body.style.overflow = 'hidden';
    // Amène le focus dans la modale sans voler un autoFocus déjà pris (ex. saisie PIN).
    if (panelRef.current && !panelRef.current.contains(document.activeElement)) {
      panelRef.current.focus({ preventScroll: true });
    }
    return () => {
      window.removeEventListener('keydown', onKey);
      document.body.style.overflow = '';
      if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus({ preventScroll: true });
    };
  }, [open, onClose]);

  if (!open) return null;

  // Portal vers body : échappe à tout ancêtre transformé (ex. MAIN.route-enter, will-change: transform)
  // qui deviendrait le bloc conteneur du position:fixed et décalerait l'overlay.
  return createPortal(
    <div className="fixed inset-0 z-[90] flex items-center justify-center p-4 sm:p-6" role="dialog" aria-modal="true" aria-labelledby={title ? titleId : undefined} aria-label={title ? undefined : 'Boîte de dialogue'}>
      <button className="absolute inset-0 bg-djassa-black/60" onClick={onClose} aria-label="Fermer" />
      <div
        ref={(node) => { panelRef.current = node; if (panelRefProp) panelRefProp.current = node; }}
        tabIndex={-1}
        className={`relative flex w-full flex-col overflow-hidden outline-none ${wide ? 'max-w-xl' : 'max-w-md'} max-h-[90dvh] rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-2xl ${panelRefProp ? '' : 'animate-[sheetIn_.28s_cubic-bezier(.22,1,.36,1)]'}`}
      >
        <div className="z-10 flex shrink-0 items-center justify-between gap-3 bg-white px-5 py-4">
          <h3 id={titleId} className="font-spacegrotesk font-extrabold text-djassa-black">{title}</h3>
          <button onClick={onClose} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-[5px] text-djassa-black/70 hover:bg-djassa-cloud" aria-label="Fermer">
            <X size={20} />
          </button>
        </div>
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 py-4">{children}</div>
        {footer && <div className="shrink-0 bg-white px-5 py-3">{footer}</div>}
      </div>
      <style>{`@keyframes sheetIn { from { transform: translateY(20px) scale(.98); opacity: 0 } to { transform: translateY(0) scale(1); opacity: 1 } }`}</style>
    </div>,
    document.body,
  );
}

/** Modale de confirmation centrée — remplace window.confirm pour un rendu cohérent. */
export function ConfirmModal({ open, title = 'Confirmation', message, confirmLabel = 'Confirmer', cancelLabel = 'Annuler', tone = 'danger', onConfirm, onCancel, loading = false }) {
  const panelRef = useRef(null);
  const iconRef = useRef(null);

  useEffect(() => {
    if (!open || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    if (panelRef.current) gsap.fromTo(panelRef.current, { opacity: 0, scale: 0.94 }, { opacity: 1, scale: 1, duration: 0.22, ease: 'power2.out', clearProps: 'transform' });
    if (iconRef.current && tone === 'danger') gsap.fromTo(iconRef.current, { rotation: -8 }, { rotation: 0, duration: 0.5, ease: 'elastic.out(1, 0.35)', transformOrigin: '50% 50%' });
  }, [open, tone]);

  return (
    <Modal
      open={open}
      onClose={onCancel}
      panelRef={panelRef}
      title={title}
      footer={(
        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" onClick={onCancel} className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black active:scale-[0.98] transition">
            {cancelLabel}
          </button>
          <button type="button" onClick={onConfirm} disabled={loading} className={`min-h-[2.875rem] rounded-[5px] px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white disabled:opacity-60 active:scale-[0.98] transition ${tone === 'danger' ? 'bg-djassa-red' : 'bg-djassa-black'}`}>
            {confirmLabel}
          </button>
        </div>
      )}
    >
      <div className="flex items-start gap-3">
        {tone === 'danger' && (
          <span ref={iconRef} className="mt-0.5 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] bg-djassa-red/10 text-[#780000]">
            <AlertTriangle size={18} strokeWidth={2.2} />
          </span>
        )}
        <p className="text-[0.9375rem] leading-relaxed text-djassa-black/75 whitespace-pre-line">{message}</p>
      </div>
    </Modal>
  );
}

/* ---------- Countdown de Vente Flash ---------- */
export function FlashCountdown({ targetIso, className = '' }) {
  const [label, setLabel] = useState('--:--:--');
  const [urgent, setUrgent] = useState(false);

  useEffect(() => {
    const tick = () => {
      const total = Math.max(0, Math.floor((new Date(targetIso).getTime() - Date.now()) / 1000));
      const h = String(Math.floor(total / 3600)).padStart(2, '0');
      const m = String(Math.floor((total % 3600) / 60)).padStart(2, '0');
      const s = String(total % 60).padStart(2, '0');
      setLabel(`${h}:${m}:${s}`);
      setUrgent(total > 0 && total < 600);
    };
    tick();
    const t = window.setInterval(tick, 1000);
    return () => window.clearInterval(t);
  }, [targetIso]);

  return <span className={`tabular-nums font-spacegrotesk font-extrabold ${urgent ? 'flash-urgent' : ''} ${className}`}>{label}</span>;
}

/* ---------- Saisie PIN à 4 chiffres (remise physique) ---------- */
export function PinInput({ onComplete, autoFocus = true, error = false }) {
  const [digits, setDigits] = useState(['', '', '', '']);
  const refs = [useRef(null), useRef(null), useRef(null), useRef(null)];
  const wrapRef = useRef(null);

  const handle = (idx, value) => {
    if (!/^\d?$/.test(value)) return;
    const next = [...digits];
    next[idx] = value;
    setDigits(next);
    if (value && idx < 3) refs[idx + 1].current?.focus();
    if (next.every((d) => d !== '')) onComplete?.(next.join(''));
  };

  const handleKey = (idx, e) => {
    if (e.key === 'Backspace' && !digits[idx] && idx > 0) refs[idx - 1].current?.focus();
  };

  useEffect(() => {
    if (autoFocus) refs[0].current?.focus();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoFocus]);

  useEffect(() => {
    if (!error) return;
    playErrorThud();
    setDigits(['', '', '', '']);
    if (wrapRef.current && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      gsap.fromTo(wrapRef.current, { x: -10 }, { x: 0, duration: 0.45, ease: 'elastic.out(1, 0.3)', clearProps: 'transform' });
    }
    refs[0].current?.focus();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [error]);

  return (
    <div ref={wrapRef} className="flex items-center justify-center gap-3">
      {digits.map((d, i) => (
        <input
          key={i}
          ref={refs[i]}
          inputMode="numeric"
          autoComplete="one-time-code"
          maxLength={1}
          value={d}
          onChange={(e) => handle(i, e.target.value)}
          onKeyDown={(e) => handleKey(i, e)}
          className={`h-16 w-14 rounded-[5px] bg-djassa-gray/15 text-center font-spacegrotesk text-2xl font-extrabold text-djassa-black outline-none transition focus:ring-2 ${error ? 'ring-2 ring-djassa-red/40' : 'focus:ring-djassa-red/25'}`}
          aria-label={`Chiffre ${i + 1}`}
        />
      ))}
    </div>
  );
}

/* ---------- Avatar initiales (fallback charte : blanc sur noir/rouge) ---------- */
export function Avatar({ name, size = 40, tone = 'black', className = '' }) {
  // Nom vide/blanc ou préfixe emoji : repli « ? » plutôt qu'une pastille vide ou un surrogate coupé.
  const words = String(name ?? '').trim().split(/\s+/).filter(Boolean);
  const initials = (words.length > 0
    ? words.slice(0, 2).map((p) => [...p][0]?.toUpperCase()).join('')
    : '?') || '?';

  const bg = tone === 'red' ? 'bg-djassa-red' : 'bg-djassa-black';

  return (
    <span
      className={`inline-flex shrink-0 items-center justify-center rounded-[5px] font-spacegrotesk font-bold text-white ${bg} ${className}`}
      style={{ width: size, height: size, fontSize: size * 0.38 }}
      aria-hidden="true"
    >
      {initials}
    </span>
  );
}
