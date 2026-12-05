import { useEffect, useMemo, useRef } from 'react';
import { gsap } from 'gsap';
import { Zap, Clock } from 'lucide-react';
import { formatFCFA } from '../lib/format';
import { FlashCountdown } from './ui';
import { Link } from 'react-router-dom';

/**
 * Bannière Ventes Flash (boutiques pro) — dégradé rouge, compte à rebours temps réel.
 */
export default function FlashBanner({ articles }) {
  const shimmerRef = useRef(null);

  // Le flash le plus imminent — dérivé pendant le rendu
  const nearest = useMemo(() => {
    if (!articles?.length) return null;
    return [...articles].sort((a, b) => new Date(a.flash_fin_at) - new Date(b.flash_fin_at))[0];
  }, [articles]);

  useEffect(() => {
    const node = shimmerRef.current;
    if (!node || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return undefined;
    const tween = gsap.fromTo(node, { x: '-100%' }, { x: '240%', duration: 2.4, repeat: -1, ease: 'power2.inOut' });
    return () => tween.kill();
  }, []);

  if (!nearest) return null;

  return (
    <section className="relative overflow-hidden rounded-[5px] bg-gradient-to-r from-djassa-red via-djassa-red-strong to-[#780000] p-[1px] shadow-pop" aria-label="Vente flash en cours">
      {/* Shimmer balayant */}
      <div ref={shimmerRef} aria-hidden="true" className="pointer-events-none absolute inset-y-0 w-1/4 bg-white/15" />
      <img src="/images/illustrations/cart-rose-3d.webp" alt="" aria-hidden="true" className="art-warm pointer-events-none absolute -right-2 bottom-0 hidden h-24 w-auto select-none object-contain opacity-40 sm:block"  loading="lazy" decoding="async" />

      <div className="relative flex items-center gap-3 rounded-[5px] bg-gradient-to-r from-djassa-red via-djassa-red-strong to-djassa-red px-4 py-3">
        <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-[5px] bg-white/15">
          <Zap size={22} className="fill-yellow-300 text-yellow-300" />
        </div>
        <div className="min-w-0 flex-1">
          <p className="font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-white/85">Ventes flash boutiques</p>
          <p className="truncate font-spacegrotesk text-sm font-extrabold text-white">{nearest.titre}</p>
          <p className="text-xs font-semibold text-white/80">{formatFCFA(nearest.prix_flash)} <span className="line-through opacity-70">{formatFCFA(nearest.prix)}</span></p>
        </div>
        <div className="flex shrink-0 flex-col items-end gap-1">
          <span className="flex items-center gap-1 rounded-[5px] bg-djassa-black/40 px-2.5 py-1 text-xs font-bold text-yellow-300">
            <Clock size={20} strokeWidth={3} /> <FlashCountdown targetIso={nearest.flash_fin_at} />
          </span>
          <Link to={`/article/${nearest.id}`} className="text-xs font-spacegrotesk font-bold uppercase tracking-wide text-white underline underline-offset-2 decoration-white/50 hover:decoration-white">
            J'en profite
          </Link>
        </div>
      </div>
    </section>
  );
}
