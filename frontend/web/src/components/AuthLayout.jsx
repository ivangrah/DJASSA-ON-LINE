import { useRef } from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeft, Mail, ShieldCheck, Sparkles } from 'lucide-react';
import { usePageReveal } from '../hooks/usePageReveal';

/**
 * Coquille des écrans d'authentification secondaires (mot de passe oublié, réinitialisation).
 * Même structure que Login : carte centrée à deux colonnes ; sur desktop le panneau marque
 * reste fixe et seule la colonne de formulaire défile (md:h-dvh md:overflow-hidden).
 * Sur mobile, le document défile naturellement.
 */
export default function AuthLayout({ title, subtitle, children }) {
  const scope = useRef(null);
  usePageReveal(scope);

  return (
    <div ref={scope} data-reveal className="flex min-h-[calc(100vh-3.5rem)] items-center justify-center bg-[#F1F5F9] px-4 py-8 sm:px-6 md:h-dvh md:min-h-0 md:overflow-hidden">
      <div className="grid w-full max-w-6xl overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-[0_20px_60px_rgba(18,18,18,0.08)] md:h-full md:grid-cols-2 md:grid-rows-1">

        {/* Panneau marque — fixe sur desktop */}
        <div className="relative hidden min-h-[380px] flex-col overflow-hidden bg-[#780000] p-5 text-white sm:min-h-[460px] sm:p-8 md:flex md:min-h-0 md:p-9">
          <div className="relative z-10 pt-8 sm:pt-10 md:pt-12">
            <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-white/15 px-3 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-white">
              <Sparkles size={16} aria-hidden="true" /> Sécurité Djassa
            </span>
            <h2 className="mt-4 font-spacegrotesk text-3xl font-extrabold leading-[1.1] tracking-tight sm:text-[36px]">
              Ton compte,<br /><span className="text-white/70">ton accès.</span>
            </h2>
            <div className="mt-3 h-0.5 w-16 rounded-[5px] bg-white/70" aria-hidden="true" />
            <p className="mt-4 max-w-sm font-DM-Sans text-[12.5px] leading-relaxed text-white/85">
              Réinitialise ton mot de passe en quelques étapes. Le lien reçu par e-mail est unique,
              expire vite et ne doit jamais être partagé.
            </p>
            <ul className="mt-5 space-y-2">
              <li className="flex items-center gap-2 rounded-[5px] bg-white/10 px-3 py-2 font-DM-Sans text-xs text-white/90">
                <Mail size={16} aria-hidden="true" /> Lien envoyé par e-mail
              </li>
              <li className="flex items-center gap-2 rounded-[5px] bg-white/10 px-3 py-2 font-DM-Sans text-xs text-white/90">
                <ShieldCheck size={16} aria-hidden="true" /> Paiements protégés par séquestre
              </li>
            </ul>
          </div>

          <div className="relative z-10 mt-auto flex flex-1 items-end justify-center pt-2">
            <img src="/images/illustrations/cart-3d-phone.webp" alt="" aria-hidden="true" className="art-warm h-56 w-auto max-w-[85%] select-none object-contain drop-shadow-[0_20px_40px_rgba(0,0,0,0.3)] sm:h-64 md:h-[360px]" loading="lazy" decoding="async" />
          </div>
        </div>

        {/* Colonne de contenu — seule zone défilante sur desktop */}
        <div className="flex flex-col px-5 py-8 sm:px-10 sm:py-9 md:min-h-0 md:overflow-y-auto md:overscroll-contain md:px-14 lg:px-20">
          <div className="mx-auto my-auto w-full max-w-sm">
            <Link to="/" className="mb-5 inline-flex min-h-[44px] items-center gap-1.5 rounded-[5px] bg-djassa-gray/15 px-3 py-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-djassa-black transition hover:bg-djassa-red/10 md:hidden">
              <ArrowLeft size={16} strokeWidth={2.8} aria-hidden="true" /> Retour à l'accueil
            </Link>

            <div className="flex flex-col items-center text-center">
              <img src="/images/logo-mark.svg" alt="" className="h-12 w-12 rounded-[5px] object-contain" />
              <p className="mt-2.5 font-spacegrotesk text-[15px] font-extrabold tracking-tight text-djassa-black">
                Djassa <span className="text-djassa-red">Online</span>
              </p>
              <h1 className="mt-4 font-spacegrotesk text-2xl font-extrabold tracking-tight text-djassa-black">{title}</h1>
              {subtitle && <p className="mt-1 font-DM-Sans text-sm leading-relaxed text-djassa-black/70">{subtitle}</p>}
            </div>

            {children}
          </div>
        </div>
      </div>
    </div>
  );
}
