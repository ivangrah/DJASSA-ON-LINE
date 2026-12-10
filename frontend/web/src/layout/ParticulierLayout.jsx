import { useEffect } from 'react';
import { Link, Outlet, useLocation, useSearchParams } from 'react-router-dom';
import {
  ArrowLeftRight, ArrowRight, Bell, Heart, LayoutList, LifeBuoy, LogOut, MessageCircle,
  PackageCheck, PlusCircle, ShieldCheck, ShoppingBag, Store, Wallet,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { Avatar } from '../components/ui';
import SoundToggle from '../components/SoundToggle';

const TABS = [
  { key: 'articles', label: 'Mes articles à troquer', short: 'Articles', icon: LayoutList },
  { key: 'propositions', label: 'Mes propositions de troc', short: 'Propositions', icon: ArrowLeftRight },
  { key: 'achats', label: 'Mes achats & Codes PIN', short: 'Achats & PIN', icon: ShoppingBag },
  { key: 'souhaits', label: 'Mes souhaits', short: 'Souhaits', icon: Heart },
];

export default function ParticulierLayout() {
  const { user, logout } = useAuth();
  const location = useLocation();
  const [searchParams] = useSearchParams();
  const active = searchParams.get('onglet') ?? 'articles';

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [location.pathname]);

  return (
    <div className="min-h-screen bg-djassa-cloud font-DM-Sans text-djassa-black">
      {/* Barre supérieure */}
      <header className="sticky top-0 z-50" style={{ background: 'linear-gradient(135deg, #780000 0%, #4A0000 60%, #140505 100%)' }}>
        <div className="mx-auto flex h-16 max-w-7xl items-center gap-2 px-4 sm:gap-3 sm:px-6 lg:px-8">
          <Link to="/" className="flex shrink-0 items-center gap-2.5" aria-label="Djassa Online — accueil">
            <img src="/images/logo-mark.svg" alt="" className="h-9 w-9 rounded-[5px] shadow-[0_4px_14px_rgba(120,0,0,0.3)]" />
            <span className="hidden font-spacegrotesk text-[17px] font-extrabold tracking-tight sm:inline">
              Djassa<span className="text-white/55"> Online</span>
            </span>
          </Link>

          <span className="ml-1 hidden rounded-[5px] bg-white/15 px-2.5 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.16em] text-white lg:inline-flex">
            Espace particulier
          </span>

          <nav className="ml-auto hidden items-center gap-1 md:flex" aria-label="Navigation rapide">
            <Link to="/" className="rounded-[5px] px-3 py-2 text-[13px] font-semibold text-white/75 transition hover:bg-white/10 hover:text-white">
              Marché
            </Link>
            <Link to="/souhaits" className="rounded-[5px] px-3 py-2 text-[13px] font-semibold text-white/75 transition hover:bg-white/10 hover:text-white">
              Mur des souhaits
            </Link>
            <Link to="/messages" data-notification-bell className="flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] text-white/80 transition hover:bg-white/10 hover:text-white active:scale-[0.98]" aria-label="Messages">
              <MessageCircle size={24} />
            </Link>
            <Link to="/support" className="hidden h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] text-white/80 transition hover:bg-white/10 hover:text-white active:scale-[0.98] md:flex" aria-label="Service client" title="Service client">
              <LifeBuoy size={24} />
            </Link>
            <Link to="/publier" className="ml-1 inline-flex items-center gap-1.5 rounded-[5px] bg-white px-3.5 py-2 font-spacegrotesk text-[12px] font-extrabold text-[#780000] shadow-card transition hover:bg-white/85 active:scale-[0.98]">
              <PlusCircle size={20} /> Publier
            </Link>
          </nav>

          <SoundToggle className="ml-auto bg-white/10 text-white/85 hover:bg-white/20 hover:text-white md:ml-0" />
          <Link to="/messages" data-notification-bell className="flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] text-white/80 md:hidden active:scale-[0.98]" aria-label="Messages">
            <Bell size={20} />
          </Link>
          <Link to="/publier" aria-label="Publier une annonce" className="inline-flex h-11 min-h-[44px] items-center gap-1 rounded-[5px] bg-white px-3 py-2 font-spacegrotesk text-xs font-extrabold text-[#780000] md:hidden">
            <PlusCircle size={20} /> <span className="hidden sm:inline">Publier</span>
          </Link>
          <Link to="/dashboard" className="flex h-11 w-11 min-h-[44px] min-w-[44px] shrink-0 items-center justify-center rounded-[5px] ring-2 transition" aria-label="Mon profil">
            <Avatar name={user?.nom} size={34} tone="red" />
          </Link>
          <button
            type="button"
            onClick={logout}
            aria-label="Se déconnecter"
            title="Se déconnecter"
            className="flex h-11 w-11 min-h-[44px] min-w-[44px] shrink-0 items-center justify-center gap-1.5 rounded-[5px] bg-white/10 p-0 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-white/20 lg:w-auto lg:px-2.5"
          >
            <LogOut size={18} /> <span className="hidden lg:inline">Déconnexion</span>
          </button>
        </div>

        {/* Onglets mobile / tablette */}
        <div className="bg-black/15 lg:hidden">
          <nav className="no-scrollbar mx-auto flex max-w-7xl gap-1 overflow-x-auto px-3 py-2" aria-label="Onglets de mon espace">
            {TABS.map(({ key, short, icon: Icon }) => {
              const isActive = active === key;
              return (
                <Link
                  key={key}
                  to={`/dashboard?onglet=${key}`}
                  className={`inline-flex min-h-[44px] shrink-0 items-center gap-1.5 rounded-[5px] px-3 py-1.5 text-xs font-bold transition ${
                    isActive ? 'bg-white text-[#780000] shadow-card' : 'bg-white/10 text-white/75 hover:text-white'
                  }`}
                >
                  <Icon size={16} /> {short}
                </Link>
              );
            })}
          </nav>
        </div>
      </header>

      <div className="mx-auto max-w-7xl px-4 pb-16 pt-6 sm:px-6 lg:grid lg:grid-cols-[264px_minmax(0,1fr)] lg:gap-8 lg:px-8 lg:pt-8">
        {/* Colonne latérale desktop */}
        <aside className="hidden lg:block">
          <div className="sticky top-24 space-y-4">
            <div className="rounded-[5px] bg-white p-5 text-djassa-black shadow-card">
              <div className="flex items-start justify-between gap-3">
                <Avatar name={user?.nom} size={56} tone="red" />
                <span className="shrink-0 rounded-[5px] bg-djassa-red px-2.5 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white">
                  Gratuit
                </span>
              </div>
              <div className="mt-3 min-w-0">
                <p className="truncate font-spacegrotesk text-base font-extrabold leading-tight" title={user?.nom ?? undefined}>
                  {user?.nom}
                </p>
                <p className="mt-1 text-sm text-djassa-black/55 [overflow-wrap:anywhere]" title={user?.email ?? user?.telephone ?? undefined}>
                  {user?.email ?? user?.telephone}
                </p>
                <div className="mt-3 flex items-center gap-2 rounded-[5px] bg-djassa-cloud px-3 py-2">
                  <ShieldCheck size={20} className="shrink-0 text-djassa-red" />
                  <div className="min-w-0">
                    <p className="text-xs uppercase tracking-wide text-djassa-black/45">Confiance Djassa</p>
                    <p className="font-spacegrotesk text-sm font-extrabold">{user?.score_confiance ?? 50}/100</p>
                  </div>
                </div>
              </div>
            </div>

            <nav className="rounded-[5px] bg-white p-2 shadow-card" aria-label="Navigation de mon espace">
              {TABS.map(({ key, label, icon: Icon }) => {
                const isActive = active === key;
                return (
                  <Link
                    key={key}
                    to={`/dashboard?onglet=${key}`}
                    aria-current={isActive ? 'page' : undefined}
                    className={`relative flex min-h-[44px] items-center gap-3 rounded-[5px] px-3.5 py-3 text-sm font-bold transition ${
                      isActive
                        ? 'bg-djassa-cloud font-extrabold text-djassa-red'
                        : 'text-djassa-black/65 hover:bg-djassa-cloud hover:text-djassa-black'
                    }`}
                  >
                    {isActive && <span aria-hidden="true" className="absolute inset-y-2 left-0 w-1 rounded-full bg-djassa-red" />}
                    <Icon size={20} strokeWidth={isActive ? 2.6 : 2} className="shrink-0" />
                    <span className="min-w-0 flex-1 [overflow-wrap:anywhere]">{label}</span>
                  </Link>
                );
              })}
              <Link
                to="/support"
                aria-current={location.pathname === '/support' ? 'page' : undefined}
                className="relative flex min-h-[44px] items-center gap-3 rounded-[5px] px-3.5 py-3 text-sm font-bold text-djassa-black/65 transition hover:bg-djassa-cloud hover:text-djassa-black"
              >
                <LifeBuoy size={20} strokeWidth={2} className="shrink-0" />
                <span className="min-w-0 flex-1">Service client</span>
              </Link>
            </nav>

            {/* Encart Pro discret */}
            <div className="rounded-[5px] bg-white p-5 shadow-card">
              <p className="font-spacegrotesk text-base font-extrabold leading-tight">
                Passer à l’offre Pro pour ouvrir une boutique
              </p>
              <p className="mt-1 text-sm leading-relaxed text-djassa-black/55">
                Vendez du neuf, gérez vos stocks et éditez vos factures PDF.
              </p>
              <Link
                to="/choisir-offre"
                className="mt-4 inline-flex min-h-[44px] w-full items-center justify-center gap-2 rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-djassa-red-dark active:scale-95"
              >
                Ouvrir une boutique <ArrowRight size={20} />
              </Link>
            </div>

            <button
              type="button"
              onClick={logout}
              className="flex min-h-[44px] w-full items-center gap-2 rounded-[5px] px-3.5 py-3 text-[12px] font-bold text-djassa-black/65 transition hover:bg-white hover:text-djassa-black"
            >
              <LogOut size={20} /> Se déconnecter
            </button>
          </div>
        </aside>

        <main key={location.pathname} className="route-enter min-w-0">
          <Outlet />

          {/* Liens mobiles de secours */}
          <div className="mt-8 grid grid-cols-3 gap-2 lg:hidden">
            <Link to="/" className="flex flex-col items-center gap-1 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card px-2 py-3 text-xs font-bold text-djassa-black/65">
              <Store size={16} className="text-djassa-red" /> Marché
            </Link>
            <Link to="/publier" className="flex flex-col items-center gap-1 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card px-2 py-3 text-xs font-bold text-djassa-black/65">
              <PackageCheck size={16} className="text-djassa-red" /> Publier
            </Link>
            <Link to="/choisir-offre" className="flex flex-col items-center gap-1 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card px-2 py-3 text-xs font-bold text-djassa-black/65">
              <Wallet size={16} className="text-djassa-red" /> Offre Pro
            </Link>
          </div>
        </main>
      </div>
    </div>
  );
}
