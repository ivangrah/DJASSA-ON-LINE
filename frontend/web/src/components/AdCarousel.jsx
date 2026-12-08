import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { ArrowRight, ChevronLeft, ChevronRight, Megaphone, Pause, Play, Tag } from 'lucide-react';
import { api } from '../lib/api';
import { isExternalUrl, publicitesFromResponse, safeUrl, sortPublicites } from '../lib/affichage';
import { CONDITION_LABELS, formatFCFA } from '../lib/format';

// Publicités de secours quand le catalogue n'a pas encore chargé assez d'annonces
const FALLBACKS = [
  {
    image: '/images/hero-shopping-bags.webp',
    kicker: 'Occasion & Troc',
    title: "L'occasion n'attend pas.",
    sub: 'Des milliers d’annonces à Abidjan, remises en main propre.',
    price: null,
  },
  {
    image: '/images/hero-bags-burst.webp',
    kicker: 'Boutiques Pro',
    title: 'Les boutiques vérifiées.',
    sub: 'Neuf garanti, vendeurs contrôlés, paiement séquestré.',
    price: null,
  },
  {
    image: '/images/illustrations/hero-cart-3d.webp',
    kicker: 'Livraison Abidjan',
    title: 'Livré en confiance.',
    sub: 'Séquestre Mobile Money + PIN à la remise.',
    price: null,
  },
];

/**
 * Carrousel publicitaire plein écran : les publicités actives administrées en tête
 * (GET /publicites?type=pub), sinon les vraies annonces du catalogue complétées par
 * des accroches maison. Défilement automatique pausable (bouton, survol, focus, reduced-motion), texte à gauche
 * sur fond plein et visuel à droite dans son propre cadre.
 */
export default function AdCarousel({ products = [], onBrowse }) {
  const { data: publicitesData } = useQuery({
    queryKey: ['publicites', 'pub'],
    queryFn: async () => (await api.get('/publicites', { params: { type: 'pub' } })).data,
    retry: false,
    staleTime: 60_000,
  });

  const ads = useMemo(() => {
    const publicites = sortPublicites(publicitesFromResponse(publicitesData));
    if (publicites.length > 0) {
      return publicites.map((p) => ({
        image: p.image_url || null,
        kicker: 'Publicité',
        title: p.titre ?? 'Djassa Online',
        sub: p.sous_titre ?? '',
        price: null,
        ctaLabel: p.cta_label || 'Découvrir',
        ctaUrl: p.cta_url || '#feed',
      }));
    }

    const real = products
      .map((p) => ({ ...p, image: p?.image_principale || p?.images?.[0]?.url }))
      .filter((p) => p.image)
      .slice(0, 3)
      .map((p) => ({
        image: p.image,
        kicker: p.condition ? CONDITION_LABELS[p.condition] ?? 'Annonce Djassa' : 'Annonce Djassa',
        title: p.titre ?? 'Annonce Djassa',
        sub: [p.boutique?.nom_boutique ?? p.proprietaire?.nom ?? 'Particulier', p.quartier]
          .filter(Boolean)
          .join(' · '),
        price: formatFCFA(p.prix_actuel ?? p.prix),
      }));

    return [...real, ...FALLBACKS].slice(0, 3);
  }, [products, publicitesData]);

  const [index, setIndex] = useState(0);
  const [paused, setPaused] = useState(false);
  const [hoverOrFocus, setHoverOrFocus] = useState(false);

  // Défilement automatique : coupé en prefers-reduced-motion, en pause explicite,
  // au survol et dès que le clavier est dans le carrousel (WCAG 2.2.2).
  useEffect(() => {
    if (ads.length < 2 || paused || hoverOrFocus) return undefined;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return undefined;
    const timer = setInterval(() => setIndex((i) => (i + 1) % ads.length), 5000);
    return () => clearInterval(timer);
  }, [ads.length, paused, hoverOrFocus]);

  const safeIndex = ads.length ? index % ads.length : 0;
  const ad = ads[safeIndex] ?? FALLBACKS[0];

  // CTA administrable : ancre interne, externe http(s) ou route React.
  // Toute autre valeur (javascript:, //evil, data:…) retombe sur l'accueil.
  const rawCtaUrl = ad.ctaUrl ?? '#feed';
  const anchor = /^#[A-Za-z][\w-]*$/.test(rawCtaUrl) ? rawCtaUrl : null;
  const ctaUrl = anchor ?? safeUrl(rawCtaUrl) ?? '/';
  const ctaLabel = ad.ctaLabel ?? 'Voir les annonces';
  const ctaClass = 'inline-flex h-11 items-center gap-2 rounded-[5px] bg-white px-5 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.14em] text-djassa-black transition hover:bg-djassa-red hover:text-white active:scale-95';
  const cta = anchor ? (
    <a href={anchor} onClick={onBrowse} className={ctaClass}>{ctaLabel} <ArrowRight size={16} strokeWidth={3} /></a>
  ) : isExternalUrl(ctaUrl) ? (
    <a href={ctaUrl} target="_blank" rel="noreferrer" className={ctaClass}>{ctaLabel} <ArrowRight size={16} strokeWidth={3} /></a>
  ) : (
    <Link to={ctaUrl} className={ctaClass}>{ctaLabel} <ArrowRight size={16} strokeWidth={3} /></Link>
  );

  return (
    <section
      className="relative w-full overflow-hidden bg-djassa-black text-white"
      aria-label="Publicité Djassa Online"
      aria-roledescription="carrousel"
      onMouseEnter={() => setHoverOrFocus(true)}
      onMouseLeave={() => setHoverOrFocus(false)}
      onFocus={() => setHoverOrFocus(true)}
      onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget)) setHoverOrFocus(false); }}
    >
      <div className="grid w-full grid-cols-1 md:grid-cols-[1.15fr_1fr]">
        {/* Texte de la pub — fond plein, aucun chevauchement avec le visuel */}
        <div className="relative z-10 flex flex-col justify-center px-6 py-8 sm:px-10 md:min-h-[340px] lg:px-16 lg:py-12">
          <span className="inline-flex w-fit max-w-full items-center gap-2 rounded-[5px] bg-djassa-red px-3 py-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.22em] text-white">
            <Tag size={16} strokeWidth={3} className="shrink-0" /> <span className="truncate">{ad.kicker}</span>
          </span>
          <h2 className="mt-4 line-clamp-2 font-spacegrotesk text-3xl font-black leading-[0.98] tracking-tighter [overflow-wrap:anywhere] sm:text-4xl lg:text-5xl">
            {ad.title}
          </h2>
          {ad.sub && <p className="mt-3 max-w-md font-DM-Sans text-sm leading-relaxed text-white/75 [overflow-wrap:anywhere] sm:text-base">{ad.sub}</p>}
          <div className="mt-5 flex flex-wrap items-center gap-3">
            {ad.price && (
              <span className="font-spacegrotesk text-2xl font-extrabold tracking-tight text-white">{ad.price}</span>
            )}
            {cta}
            <Link
              to="/publier"
              className="inline-flex h-11 items-center rounded-[5px] border-[1px] border-solid border-white/35 px-5 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.14em] text-white transition hover:bg-white/10 active:scale-95"
            >
              Publier
            </Link>
          </div>

          {/* Puces + flèches sous le texte */}
          <div className="mt-6 flex items-center gap-2">
            <button
              type="button"
              onClick={() => setIndex((i) => (i - 1 + ads.length) % ads.length)}
              aria-label="Publicité précédente"
              className="flex h-11 w-11 items-center justify-center rounded-[5px] bg-white/10 text-white transition hover:bg-djassa-red"
            >
              <ChevronLeft size={16} strokeWidth={3} />
            </button>
            <div className="flex items-center">
              {ads.map((_, i) => (
                <button
                  key={i}
                  type="button"
                  onClick={() => setIndex(i)}
                  aria-label={`Publicité ${i + 1}`}
                  aria-current={i === safeIndex ? 'true' : undefined}
                  className="flex h-11 w-11 items-center justify-center rounded-[5px]"
                >
                  <span aria-hidden="true" className={`h-1.5 rounded-full transition-all ${i === safeIndex ? 'w-6 bg-white' : 'w-1.5 bg-white/40'}`} />
                </button>
              ))}
            </div>
            {ads.length > 1 && (
              <button
                type="button"
                onClick={() => setPaused((v) => !v)}
                aria-pressed={paused}
                aria-label={paused ? 'Reprendre le défilement des publicités' : 'Mettre en pause le défilement des publicités'}
                className="flex h-11 w-11 items-center justify-center rounded-[5px] bg-white/10 text-white transition hover:bg-djassa-red"
              >
                {paused ? <Play size={16} strokeWidth={3} /> : <Pause size={16} strokeWidth={3} />}
              </button>
            )}
            <button
              type="button"
              onClick={() => setIndex((i) => (i + 1) % ads.length)}
              aria-label="Publicité suivante"
              className="flex h-11 w-11 items-center justify-center rounded-[5px] bg-white/10 text-white transition hover:bg-djassa-red"
            >
              <ChevronRight size={16} strokeWidth={3} />
            </button>
          </div>
        </div>

        {/* Visuel de la pub — cadre dédié à droite */}
        <div className="relative h-52 w-full sm:h-64 md:h-auto md:min-h-[340px]">
          {ads.map((a, i) => (
            a.image ? (
              <img
                key={`${a.image}-${i}`}
                src={a.image}
                alt=""
                aria-hidden={i !== safeIndex}
                className={`absolute inset-0 h-full w-full object-cover transition-opacity duration-700 ${i === safeIndex ? 'opacity-100' : 'opacity-0'}`}
                loading="lazy"
                decoding="async"
              />
            ) : (
              <div
                key={`placeholder-${i}`}
                aria-hidden={i !== safeIndex}
                className={`absolute inset-0 flex items-center justify-center bg-djassa-red transition-opacity duration-700 ${i === safeIndex ? 'opacity-100' : 'opacity-0'}`}
              >
                <Megaphone size={72} strokeWidth={1.4} className="text-white/70" />
              </div>
            )
          ))}
        </div>
      </div>

      <div className="w-full bg-djassa-red py-2.5">
        <div className="flex w-full items-center justify-center gap-5 overflow-hidden flex-wrap px-4 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.22em] text-white">
          <span>Abidjan</span><span>◆</span>
          <span>Paiement sécurisé</span><span>◆</span>
          <span>Troc &amp; occasion</span><span>◆</span>
          <span>Boutiques vérifiées</span><span>◆</span>
          <span>Livraison</span>
        </div>
      </div>
    </section>
  );
}
