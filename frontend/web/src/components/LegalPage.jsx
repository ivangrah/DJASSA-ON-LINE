import { Link, useLocation } from 'react-router-dom';
import { AlertTriangle, ArrowUpRight, CalendarDays, Scale } from 'lucide-react';
import { LEGAL_LINKS } from '../lib/legalLinks';

/** Les trois documents légaux publics, partagés par le footer, les drawers et les liens croisés. */
export { LEGAL_LINKS };

/** Section numérotée et ancrée d'un document légal. */
export function LegalSection({ id, n, title, children }) {
  return (
    <section id={id} aria-labelledby={`${id}-titre`} className="scroll-mt-36">
      <h2
        id={`${id}-titre`}
        className="mt-10 font-spacegrotesk text-xl font-extrabold tracking-tight text-djassa-black sm:text-2xl"
      >
        <span className="mr-2 tabular-nums text-djassa-red" aria-hidden="true">{n}.</span>
        {title}
      </h2>
      <div className="mt-3 space-y-3 font-DM-Sans text-[15px] leading-relaxed text-djassa-black/80 sm:text-base">
        {children}
      </div>
    </section>
  );
}

/**
 * Gabarit commun des pages légales : titre, date, encart « modèle à valider »,
 * sommaire ancré (si le document est long), contenu, liens croisés.
 * Aucune valeur de confidentialité n'est affichée ici : le texte est statique.
 */
export default function LegalPage({ title, subtitle, updatedAt, toc = [], children }) {
  const { pathname } = useLocation();
  const showToc = toc.length >= 4;
  const others = LEGAL_LINKS.filter((link) => link.to !== pathname);

  return (
    <article className="mx-auto max-w-3xl px-4 pb-16 pt-8 sm:px-6 sm:pt-10">
      <p className="flex items-center gap-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-djassa-red">
        <Scale size={16} aria-hidden="true" /> Djassa Online · Informations légales
      </p>
      <h1 className="mt-2 font-spacegrotesk text-3xl font-black tracking-tighter text-djassa-black sm:text-4xl">{title}</h1>
      {subtitle && <p className="mt-2 font-DM-Sans text-sm leading-relaxed text-djassa-black/70 sm:text-base">{subtitle}</p>}
      <p className="mt-3 flex items-center gap-1.5 font-DM-Sans text-xs text-djassa-black/60">
        <CalendarDays size={16} aria-hidden="true" /> Dernière mise à jour : {updatedAt}
      </p>

      {/* Encart modèle */}
      <div role="note" className="mt-6 rounded-[5px] bg-djassa-cloud p-4 sm:p-5">
        <p className="flex items-start gap-2 font-spacegrotesk text-sm font-extrabold text-djassa-black">
          <AlertTriangle size={20} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
          <span>MODÈLE à faire valider juridiquement</span>
        </p>
        <p className="mt-2 font-DM-Sans text-sm leading-relaxed text-djassa-black/75">
          Ce document est un modèle rédactionnel : il doit être relu et validé par un avocat avant publication
          officielle. Djassa Online ne prétend pas à une conformité certifiée à ce stade.
        </p>
        <p className="mt-2 font-DM-Sans text-sm leading-relaxed text-djassa-black/75">
          Les mentions entre crochets doivent être renseignées avant mise en ligne :
          {' '}<span className="font-semibold text-djassa-black">[À COMPLÉTER : raison sociale, RCCM, adresse du siège, contact du DPO, hébergeur]</span>.
        </p>
      </div>

      {showToc && (
        <nav aria-label="Sommaire" className="mt-6 rounded-[5px] bg-white p-4 sm:p-5">
          <p className="font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.16em] text-djassa-black/70">Sommaire</p>
          <ol className="mt-3 grid gap-1.5 font-DM-Sans text-sm text-djassa-black/80 sm:grid-cols-2">
            {toc.map(({ id, label }, i) => (
              <li key={id} className="flex items-baseline gap-2">
                <span className="w-5 shrink-0 text-right font-spacegrotesk text-xs font-bold tabular-nums text-djassa-red" aria-hidden="true">{i + 1}.</span>
                <a href={`#${id}`} className="min-w-0 underline decoration-djassa-black/20 underline-offset-4 transition hover:text-djassa-red hover:decoration-djassa-red">{label}</a>
              </li>
            ))}
          </ol>
        </nav>
      )}

      {children}

      <nav aria-label="Autres documents légaux" className="mt-12 rounded-[5px] bg-djassa-cloud p-4 sm:p-5">
        <p className="font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.16em] text-djassa-black/70">Voir aussi</p>
        <ul className="mt-2 flex flex-col gap-1 font-DM-Sans text-sm font-semibold text-djassa-red sm:flex-row sm:flex-wrap sm:gap-x-5">
          {others.map(({ to, label }) => (
            <li key={to}>
              <Link to={to} className="inline-flex min-h-[44px] items-center gap-1 hover:underline">
                {label} <ArrowUpRight size={16} aria-hidden="true" />
              </Link>
            </li>
          ))}
        </ul>
        <p className="mt-1 font-DM-Sans text-xs leading-relaxed text-djassa-black/60">
          Question ou demande sur vos données ? Écrivez à [À COMPLÉTER : contact du DPO].
        </p>
      </nav>
    </article>
  );
}
