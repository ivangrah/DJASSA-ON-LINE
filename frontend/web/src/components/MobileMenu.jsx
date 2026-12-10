import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { Link } from 'react-router-dom';
import { ChevronRight, Home, LogOut, Sparkles, X } from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useCart } from '../context/CartContext';
import { getNavConfig } from '../lib/navConfig';
import { LEGAL_LINKS } from '../lib/legalLinks';

/**
 * Menu burger mobile — les entrées visibles viennent de getNavConfig() (lib/navConfig),
 * partagé avec Navbar pour que les deux surfaces ne divergent jamais.
 * S'ouvre depuis le hero de la page d'accueil.
 */
export default function MobileMenu() {
  const [open, setOpen] = useState(false);
  const { isAuthenticated, user, isAdmin, isPro, dashboardPath, logout } = useAuth();
  const { count: cartCount } = useCart();
  const nav = getNavConfig({ isAuthenticated, user, isAdmin, isPro, dashboardPath });

  // Bloque le scroll du body quand le menu est ouvert
  useEffect(() => {
    if (!open) return undefined;
    const prev = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.body.style.overflow = prev; };
  }, [open]);

  // Ferme avec Échap
  useEffect(() => {
    if (!open) return undefined;
    const onKey = (e) => { if (e.key === 'Escape') setOpen(false); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open]);

  const navEntries = [
    { key: 'accueil', to: '/', label: 'Accueil', icon: Home, desc: 'Le marché Djassa' },
    ...nav.links,
    ...(nav.actions.publish ? [{ ...nav.actions.publish, desc: 'Vendre ou troquer', accent: true }] : []),
    ...(nav.actions.messages ? [{ ...nav.actions.messages, desc: 'Vos conversations' }] : []),
    ...(nav.actions.support ? [{ ...nav.actions.support, desc: 'Contacter le service client' }] : []),
    {
      ...nav.actions.cart,
      desc: cartCount ? `${cartCount} article${cartCount > 1 ? 's' : ''}` : 'Vos achats',
      badge: cartCount,
    },
    ...(nav.space ? [{ ...nav.space }] : []),
    ...nav.roleLinks,
  ];

  const close = () => setOpen(false);

  return (
    <>
      {/* Bouton burger */}
      <button
        type="button"
        onClick={() => setOpen(true)}
        aria-label="Ouvrir le menu"
        aria-expanded={open}
        className="relative flex h-11 w-11 items-center justify-center rounded-[5px] bg-white/10 text-white transition hover:bg-white/20 active:scale-95 lg:hidden"
      >
        <span className="flex flex-col gap-[5px]">
          <span className="block h-[2px] w-5 rounded-[5px] bg-white" />
          <span className="block h-[2px] w-5 rounded-[5px] bg-white" />
          <span className="block h-[2px] w-3.5 rounded-[5px] bg-white" />
        </span>
        {cartCount > 0 && (
          <span className="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-[5px] bg-[#780000] px-1 text-xs font-extrabold text-white ring-2 ring-[#121212]">
            {cartCount > 9 ? '9+' : cartCount}
          </span>
        )}
      </button>

      {/* Drawer — rendu dans un portal pour échapper au hero (animations GSAP / pin) */}
      {open && createPortal(
        <div className="fixed inset-0 z-[100] lg:hidden" role="dialog" aria-modal="true" aria-label="Menu de navigation">
          {/* Backdrop */}
          <button type="button" aria-label="Fermer le menu" onClick={close} className="absolute inset-0 bg-djassa-black/70" />

          {/* Panneau */}
          <div className="absolute right-0 top-0 flex h-full w-[82%] max-w-sm flex-col bg-white shadow-2xl">
            {/* En-tête */}
            <div className="relative overflow-hidden bg-gradient-to-br from-[#780000] via-[#780000] to-[#780000] px-5 pb-6 pt-6 text-white">
              <button type="button" onClick={close} aria-label="Fermer" className="absolute right-4 top-4 flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] bg-white/15 transition hover:bg-white/25">
                <X size={20} />
              </button>
              <div className="flex items-center gap-2.5">
                <img src="/images/logo-mark.svg" alt="" className="h-10 w-10 rounded-[5px] object-contain" />
                <div>
                  <p className="font-spacegrotesk text-sm font-extrabold uppercase tracking-tight">Djassa <span className="text-white/80">Online</span></p>
                  <p className="font-DM-Sans text-xs text-white/70">Le marché d'Abidjan</p>
                </div>
              </div>
              <div className="mt-5 flex items-center gap-2">
                <span className="flex h-9 w-9 items-center justify-center rounded-[5px] bg-white/20"><Sparkles size={16} /></span>
                <p className="font-spacegrotesk text-sm font-bold">Achète. Vends. Troque.</p>
              </div>
            </div>

            {/* Liens */}
            <nav className="flex-1 overflow-y-auto px-3 py-3">
              {navEntries.map(({ key, to, label, icon: Icon, desc, accent, badge }) => (
                <Link
                  key={key}
                  to={to}
                  onClick={close}
                  className={`mb-1 flex min-h-[44px] items-center gap-3 rounded-[5px] px-3 py-3 transition ${accent ? 'bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] text-white shadow-[0_6px_16px_rgba(120,0,0,0.25)]' : 'text-djassa-black hover:bg-djassa-cloud'}`}
                >
                  <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-[5px] ${accent ? 'bg-white/20' : 'bg-djassa-red/10'}`}>
                    <Icon size={19} strokeWidth={2.3} className={accent ? 'text-white' : 'text-djassa-red'} />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className={`block font-spacegrotesk text-[13px] font-extrabold ${accent ? 'text-white' : 'text-djassa-black'}`}>{label}</span>
                    <span className={`block truncate font-DM-Sans text-xs ${accent ? 'text-white/70' : 'text-djassa-black/70'}`}>{desc}</span>
                  </span>
                  {badge > 0 && <span className="flex h-5 min-w-5 items-center justify-center rounded-[5px] bg-[#780000] px-1 text-xs font-extrabold text-white">{badge > 9 ? '9+' : badge}</span>}
                  {!accent && <ChevronRight size={16} className="text-djassa-black/70" />}
                </Link>
              ))}
              {nav.space && (
                <button
                  type="button"
                  onClick={() => { close(); logout(); }}
                  aria-label="Se déconnecter"
                  className="mb-1 flex min-h-[44px] w-full items-center gap-3 rounded-[5px] px-3 py-3 text-left text-djassa-black transition hover:bg-djassa-cloud"
                >
                  <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-[5px] bg-djassa-red/10">
                    <LogOut size={19} strokeWidth={2.3} className="text-djassa-red" />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="block font-spacegrotesk text-[13px] font-extrabold">Se déconnecter</span>
                    <span className="block truncate font-DM-Sans text-xs text-djassa-black/70">Fermer la session</span>
                  </span>
                </button>
              )}
            </nav>

            {/* Pied : auth */}
            <div className="bg-djassa-cloud/50 p-4">
              {nav.space ? (
                <Link to={nav.space.to} onClick={close} className="flex items-center gap-2 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] p-3 shadow-card">
                  <span className="flex h-9 w-9 items-center justify-center rounded-[5px] bg-djassa-red font-spacegrotesk text-xs font-extrabold text-white">
                    {(user?.nom ?? 'D').slice(0, 1).toUpperCase()}
                  </span>
                  <span className="min-w-0 flex-1 truncate font-spacegrotesk text-[12px] font-bold text-djassa-black">{user?.nom ?? 'Mon Djassa'}</span>
                  <ChevronRight size={16} className="text-djassa-black/70" />
                </Link>
              ) : (
                <div className="grid grid-cols-2 gap-2">
                  <Link to="/login" onClick={close} className="rounded-[5px] py-2.5 text-center font-spacegrotesk text-xs font-extrabold text-djassa-black">Connexion</Link>
                  <Link to="/register" onClick={close} className="rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-2.5 text-center font-spacegrotesk text-xs font-extrabold text-white">S'inscrire</Link>
                </div>
              )}
              <nav aria-label="Informations légales" className="mt-2 flex flex-wrap items-center justify-center gap-x-4">
                {LEGAL_LINKS.map(({ to, label }) => (
                  <Link key={to} to={to} onClick={close} className="inline-flex min-h-[44px] items-center font-DM-Sans text-xs text-djassa-black/65 transition hover:text-djassa-red">
                    {label}
                  </Link>
                ))}
              </nav>
            </div>
          </div>
        </div>,
        document.body,
      )}
    </>
  );
}
