import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ArrowRight, Megaphone } from 'lucide-react';
import { api } from '../lib/api';
import { isExternalUrl, publicitesFromResponse, safeUrl, sortPublicites } from '../lib/affichage';

/**
 * Bandeau promo administrable (type=promo), affiché au-dessus des offres.
 * Ne rend rien si l'API est indisponible ou si aucune promo active n'existe.
 */
export default function PromoBanner() {
  const { data } = useQuery({
    queryKey: ['publicites', 'promo'],
    queryFn: async () => (await api.get('/publicites', { params: { type: 'promo' } })).data,
    retry: false,
    staleTime: 60_000,
  });

  const promo = useMemo(() => sortPublicites(publicitesFromResponse(data))[0], [data]);
  if (!promo) return null;

  // cta_url vient du serveur : ancre interne, externe http(s) ou route React,
  // toute autre valeur (javascript:, //evil, data:…) retombe sur l'accueil.
  const rawCtaUrl = promo.cta_url || '#feed';
  const anchor = /^#[A-Za-z][\w-]*$/.test(rawCtaUrl) ? rawCtaUrl : null;
  const ctaUrl = anchor ?? safeUrl(rawCtaUrl) ?? '/';
  const ctaLabel = promo.cta_label || 'En profiter';
  const ctaClass = 'inline-flex h-11 shrink-0 items-center gap-2 rounded-[5px] bg-white px-5 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.14em] text-djassa-red transition hover:bg-djassa-black hover:text-white active:scale-95';

  const cta = anchor ? (
    <a href={anchor} className={ctaClass}>{ctaLabel} <ArrowRight size={16} strokeWidth={3} /></a>
  ) : isExternalUrl(ctaUrl) ? (
    <a href={ctaUrl} target="_blank" rel="noreferrer" className={ctaClass}>{ctaLabel} <ArrowRight size={16} strokeWidth={3} /></a>
  ) : (
    <Link to={ctaUrl} className={ctaClass}>{ctaLabel} <ArrowRight size={16} strokeWidth={3} /></Link>
  );

  return (
    <section className="bg-djassa-cream pt-8 sm:pt-12" aria-label="Promotion en cours">
      <div className="mx-auto max-w-7xl px-3 sm:px-6">
        <div className="flex flex-wrap items-center gap-3 rounded-[5px] bg-djassa-red px-4 py-3.5 text-white sm:gap-4 sm:px-5">
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-[5px] bg-white/15">
            <Megaphone size={22} aria-hidden="true" />
          </span>
          <div className="min-w-0 flex-1">
            <p className="font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.2em] text-white/75">Promo Djassa</p>
            <p className="font-spacegrotesk text-base font-extrabold leading-tight sm:text-lg">{promo.titre}</p>
            {promo.sous_titre && <p className="mt-0.5 font-DM-Sans text-[0.8125rem] text-white/80">{promo.sous_titre}</p>}
          </div>
          {cta}
        </div>
      </div>
    </section>
  );
}
