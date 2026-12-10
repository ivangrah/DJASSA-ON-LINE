import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  Activity, ArrowLeftRight, BadgeCheck, Bell, BellRing, CircleHelp, IdCard, LayoutDashboard,
  LifeBuoy, LogOut, Megaphone, Menu, ReceiptText, Search, Server, Settings, Settings2, ShieldCheck, ShoppingBag, Sparkles, Store, Truck, Users, X,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import SoundToggle from '../components/SoundToggle';
import { api } from '../lib/api';

const NAV = [
  { to: '/dashboard-pro', end: true, label: 'Vue d’ensemble & ventes', short: 'Vue', icon: LayoutDashboard },
  { to: '/dashboard-pro/ma-boutique', end: true, label: 'Ma boutique & stocks neufs', short: 'Boutique', icon: Store },
  { to: '/dashboard-pro/ma-boutique/infos', label: 'Modifier ma boutique', short: 'Infos', icon: Settings2, desktopOnly: true },
  { to: '/dashboard-pro/trocs', label: 'Mes trocs (envois & reçus)', short: 'Trocs', icon: ArrowLeftRight, key: 'trocs' },
  { to: '/dashboard-pro/achats', label: 'Mes achats', short: 'Achats', icon: ShoppingBag, key: 'achats' },
  { to: '/dashboard-pro/factures', label: 'Factures & reçus PDF', short: 'Factures', icon: ReceiptText },
];

const ADMIN_NAV = [
  { to: '/admin?tab=overview', tab: 'overview', end: true, label: 'Vue globale', short: 'Vue', icon: Activity },
  { to: '/admin/litiges', label: 'Litiges & Escrow', short: 'Litiges', icon: ShieldCheck, desktopOnly: true },
  { to: '/admin/utilisateurs', label: 'Utilisateurs', short: 'Users', icon: Users },
  { to: '/admin/boutiques', label: 'Boutiques & Modération', short: 'Boutiques', icon: Store },
  { to: '/admin?tab=offres', tab: 'offres', label: 'Offres & Plans', short: 'Offres', icon: ReceiptText },
  { to: '/admin?tab=notifications', tab: 'notifications', label: 'Notifications & Email', short: 'Notif', icon: BellRing },
  { to: '/admin/publicites', label: 'Publicités & Promos', short: 'Pubs', icon: Megaphone },
  { to: '/admin/candidatures', label: 'Candidatures livreur', short: 'Candidats', icon: IdCard, desktopOnly: true },
  { to: '/admin/missions-livreur', label: 'Missions livreur', short: 'Missions', icon: Truck, desktopOnly: true },
  { to: '/admin/support', label: 'Service client (tickets)', short: 'Support', icon: LifeBuoy },
  { to: '/admin?tab=system', tab: 'system', label: 'Maintenance & Profil', short: 'Système', icon: Settings },
];

function initialesDe(texte) {
  const mots = String(texte ?? '').trim().split(/\s+/).filter(Boolean);
  return mots.length ? mots.slice(0, 2).map((p) => [...p][0]?.toUpperCase()).join('') : '?';
}

function SidebarContent({ onNavigate, counts, showBrand = false }) {
  const { user, boutique, logout } = useAuth();
  const location = useLocation();

  const isAdmin = user?.role === 'admin';
  const nav = isAdmin ? ADMIN_NAV : NAV;
  // Les onglets ?tab= ne sont actifs que sur /admin ; les sous-pages admin ont leur propre route.
  const activeTab = location.pathname === '/admin' ? (new URLSearchParams(location.search).get('tab') || 'overview') : null;

  // Correction défensive d'une ancienne valeur mal orthographiée en base.
  const nomBoutique = (boutique?.nom_boutique ?? 'Boutique à créer').replace('Quincallierie', 'Quincaillerie');
  const nomUser = (user?.nom ?? '').replace('Quincallierie', 'Quincaillerie');
  const finPro = user?.abonnement_actif_jusqu_au ? new Date(user.abonnement_actif_jusqu_au) : null;
  const joursRestants = finPro ? Math.max(0, Math.ceil((finPro.getTime() - Date.now()) / 86_400_000)) : null;

  return (
    <div className="flex h-full flex-col bg-white font-DM-Sans text-djassa-black">
      {/* ===== MARQUE (tiroir mobile uniquement — sur desktop elle est dans le header global) ===== */}
      {showBrand && (
        <div className="px-5 pb-3 pt-5">
          <Link to="/" className="group flex min-h-[44px] items-center gap-3" onClick={onNavigate} aria-label="Djassa Online — accueil">
            <img src="/images/logo-mark.svg" alt="" className="h-10 w-10 shrink-0 rounded-[10px]" />
            <div className="min-w-0">
              <p className="font-display text-xl font-extrabold leading-none tracking-tight text-djassa-black">
                Djassa <span className="text-djassa-red">Online</span>
              </p>
              <p className="mt-1.5 text-xs font-bold uppercase tracking-[0.18em] text-djassa-black/45">
                {isAdmin ? 'Supervision plateforme' : 'Espace vendeur Pro'}
              </p>
            </div>
          </Link>
        </div>
      )}

      {/* ===== IDENTITÉ / BADGE ADMIN ===== */}
      <div className="px-4 pt-4">
        <div className="rounded-2xl border border-[rgba(18,18,18,0.08)] bg-[#F6F6F6] p-4">
          <div className="flex items-center gap-3">
            <span className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-[#EFEFEF] font-spacegrotesk text-base font-bold text-djassa-black" aria-hidden="true">
              {isAdmin ? 'SA' : initialesDe(nomBoutique)}
            </span>
            <div className="min-w-0 flex-1">
              {isAdmin ? (
                <>
                  <p className="font-DM-Sans text-sm font-extrabold uppercase tracking-[0.14em] text-djassa-black">SUPER ADMIN</p>
                  <p className="mt-1.5 inline-flex items-center gap-1 rounded-full bg-djassa-red px-2.5 py-1 font-DM-Sans text-xs font-bold uppercase tracking-wide text-white">
                    <ShieldCheck size={16} aria-hidden="true" /> Accès Total
                  </p>
                </>
              ) : (
                <>
                  <p className="truncate font-DM-Sans text-[15px] font-bold text-djassa-black">{nomBoutique}</p>
                  <p className="mt-1.5 inline-flex items-center gap-1 rounded-full bg-djassa-red px-2.5 py-1 font-DM-Sans text-xs font-bold uppercase tracking-wide text-white">
                    {boutique?.verifie ? (
                      <><BadgeCheck size={16} aria-hidden="true" /> Vendeur vérifié</>
                    ) : (
                      <><Sparkles size={16} aria-hidden="true" /> Offre Pro active</>
                    )}
                  </p>
                </>
              )}
            </div>
          </div>
          {!isAdmin && !boutique && (
            <Link
              to="/dashboard-pro/ma-boutique"
              onClick={onNavigate}
              className="mt-4 flex min-h-[48px] items-center justify-center rounded-xl bg-djassa-red px-4 py-3 font-DM-Sans text-sm font-bold text-white transition hover:bg-djassa-red-dark"
            >
              Créer ma boutique
            </Link>
          )}
        </div>
      </div>

      {/* ===== NAVIGATION ===== */}
      <nav className="mt-6 min-h-0 flex-1 space-y-1 overflow-y-auto px-3 overscroll-contain" aria-label="Navigation espace Pro">
        {isAdmin && (
          <p className="mb-2 px-3.5 font-DM-Sans text-xs font-bold uppercase tracking-[0.14em] text-djassa-black/40">Pilotage</p>
        )}

        {nav.map(({ to, end, label, icon: Icon, key, tab }) => {
          const active = isAdmin ? (tab ? activeTab === tab : location.pathname.startsWith(to)) : undefined;
          return (
            <NavLink
              key={to}
              to={to}
              end={end}
              onClick={onNavigate}
              className={({ isActive }) => {
                const isItemActive = isAdmin ? active : isActive;
                return `group flex min-h-[48px] items-center gap-3 rounded-xl px-3.5 py-3 font-DM-Sans text-[15px] transition ${
                  isItemActive
                    ? 'bg-[#F6F6F6] font-bold text-djassa-black'
                    : 'font-medium text-djassa-black/80 hover:bg-[#F6F6F6] hover:text-djassa-black'
                }`;
              }}
            >
              {({ isActive }) => {
                const isItemActive = isAdmin ? active : isActive;
                return (
                  <>
                    <Icon size={20} strokeWidth={isItemActive ? 2.4 : 2} className={`shrink-0 ${isItemActive ? 'text-djassa-red' : 'text-djassa-black/65 group-hover:text-djassa-black'}`} aria-hidden="true" />
                    <span className="min-w-0 flex-1 leading-tight">{label}</span>
                    {key && counts[key] > 0 && (
                      <span className="flex h-6 min-w-6 shrink-0 items-center justify-center rounded-full bg-djassa-red px-1.5 font-DM-Sans text-xs font-bold tabular-nums text-white">
                        {counts[key] > 9 ? '9+' : counts[key]}
                      </span>
                    )}
                  </>
                );
              }}
            </NavLink>
          );
        })}
      </nav>

      {/* ===== ÉTAT SYSTÈME / SANTÉ BOUTIQUE ===== */}
      <div className="px-4 pb-3 pt-2">
        <div className="rounded-2xl bg-[#F6F6F6] p-4">
          {isAdmin ? (
            <>
              <p className="font-DM-Sans text-xs font-bold uppercase tracking-[0.14em] text-djassa-black/45">État Système</p>
              <div className="mt-2.5 flex items-center gap-2">
                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700">
                  <Server size={20} aria-hidden="true" />
                </span>
                <span className="font-DM-Sans text-sm font-semibold text-djassa-black"><span className="font-mono tabular-nums">5</span> Microservices Actifs</span>
              </div>
              <p className="mt-2 flex items-center gap-1.5 font-DM-Sans text-xs text-djassa-black/50">
                <span className="h-2 w-2 shrink-0 rounded-full bg-emerald-500" aria-hidden="true" /> Gateway, Auth, Catalogue, Troc, Escrow
              </p>
            </>
          ) : (
            <>
              <div className="flex items-center justify-between gap-2">
                <p className="font-DM-Sans text-xs font-bold uppercase tracking-[0.14em] text-djassa-black/45">Santé boutique</p>
                <span className="h-2.5 w-2.5 shrink-0 rounded-full bg-djassa-red ring-4 ring-djassa-red/15" aria-hidden="true" />
              </div>
              <p className="mt-2.5 font-DM-Sans text-sm font-bold text-djassa-black">
                Offre Pro active{joursRestants !== null && <> · <span className="tabular-nums">{joursRestants} j restants</span></>}
              </p>
              <p className="mt-1 font-DM-Sans text-xs leading-relaxed text-djassa-black/50">Compte vérifié · Paiements sécurisés</p>
            </>
          )}
        </div>
      </div>

      {/* ===== PROFIL ===== */}
      <div className="border-t border-[rgba(18,18,18,0.08)] px-5 py-4">
        <div className="flex items-center gap-3">
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-[#EFEFEF] font-DM-Sans text-sm font-bold text-djassa-black" aria-hidden="true">
            {initialesDe(nomUser)}
          </span>
          <div className="min-w-0 flex-1">
            <p className="truncate font-DM-Sans text-sm font-bold text-djassa-black">{nomUser}</p>
            <p className="truncate font-DM-Sans text-xs text-djassa-black/50">{user?.email}</p>
          </div>
          <button
            type="button"
            onClick={logout}
            className="-mr-1.5 flex h-11 w-11 min-h-[44px] min-w-[44px] shrink-0 items-center justify-center rounded-xl text-djassa-black/55 transition hover:bg-[#F6F6F6] hover:text-djassa-red"
            aria-label="Se déconnecter"
          >
            <LogOut size={20} />
          </button>
        </div>
      </div>
    </div>
  );
}

export default function ProLayout() {
  const { user, authResolved } = useAuth();
  const isAdmin = user?.role === 'admin';
  const nav = isAdmin ? ADMIN_NAV : NAV;
  const location = useLocation();
  const navigate = useNavigate();
  const [drawer, setDrawer] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');

  useEffect(() => {
    setDrawer(false);
    window.scrollTo(0, 0);
  }, [location.pathname]);

  const submitSearch = (e) => {
    e.preventDefault();
    const q = searchQuery.trim();
    navigate(q ? `/?q=${encodeURIComponent(q)}` : '/');
  };

  const { data: txData } = useQuery({
    queryKey: ['transactions', 'pro', 'sidebar'],
    queryFn: async () => (await api.get('/transactions')).data,
    enabled: Boolean(user && authResolved),
    retry: false,
    staleTime: 30_000,
  });
  const { data: trocData } = useQuery({
    queryKey: ['barter-offers', 'sidebar'],
    queryFn: async () => (await api.get('/barter-offers')).data,
    enabled: Boolean(user && authResolved),
    retry: false,
    staleTime: 30_000,
  });

  const counts = {
    achats: (txData?.data ?? []).filter((tx) => tx.role_utilisateur === 'acheteur' && tx.escrow_status === 'held').length,
    trocs: (trocData?.data ?? []).filter((o) => o.statut === 'pending').length,
  };

  return (
    <div className="min-h-screen bg-[#F6F6F6] font-DM-Sans text-djassa-black">
      {/* Barre supérieure globale — pleine largeur, au-dessus de la sidebar */}
      <header className="sticky top-0 z-50 border-b border-[rgba(18,18,18,0.08)] bg-white">
        <div className="flex h-16 items-center gap-3 px-4 sm:px-6 lg:px-8">
          <button onClick={() => setDrawer(true)} className="flex h-11 w-11 min-h-[44px] min-w-[44px] shrink-0 items-center justify-center rounded-xl text-djassa-black/70 transition hover:bg-[#F6F6F6] md:hidden" aria-label="Ouvrir le menu">
            <Menu size={22} />
          </button>
          <Link to="/" className="flex min-h-[44px] shrink-0 items-center gap-2.5" aria-label="Djassa Online — accueil">
            <img src="/images/logo-mark.svg" alt="" className="h-10 w-10 shrink-0 rounded-[10px]" />
            <span className="hidden font-spacegrotesk text-xl font-extrabold tracking-tight text-djassa-black sm:inline">
              Djassa <span className="text-djassa-red">Online</span>
            </span>
          </Link>
          <span aria-hidden="true" className="mx-1 hidden h-7 w-px shrink-0 bg-djassa-black/10 xl:block" />
          <p className="hidden min-w-0 truncate font-DM-Sans text-sm lg:block">
            <span className="font-bold uppercase tracking-[0.06em] text-djassa-black">{isAdmin ? 'Administration' : 'Espace vendeur Pro'}</span>
            <span className="text-djassa-black/45"> · {isAdmin ? 'Supervision de la plateforme' : 'Pilotage de votre activité'}</span>
          </p>

          <form onSubmit={submitSearch} role="search" className="relative ml-auto hidden w-full max-w-[320px] md:block">
            <Search size={20} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/35" aria-hidden="true" />
            <input
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Rechercher…"
              aria-label="Rechercher un article"
              className="h-11 w-full rounded-full border border-[rgba(18,18,18,0.12)] bg-white pl-11 pr-4 font-DM-Sans text-sm text-djassa-black outline-none transition placeholder:text-djassa-black/35 focus:border-djassa-red/50 focus:ring-2 focus:ring-djassa-red/20"
            />
          </form>

          <div className="ml-auto flex shrink-0 items-center gap-1.5 md:ml-6">
            <SoundToggle className="rounded-full text-djassa-black/60 hover:bg-[#F6F6F6] hover:text-djassa-black" />
            <Link to="/messages" data-notification-bell className="relative flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-full text-djassa-black/70 transition hover:bg-[#F6F6F6] hover:text-djassa-black active:scale-[0.98]" aria-label="Notifications — mes messages">
              <Bell size={24} />
              <span aria-hidden="true" className="absolute right-2 top-2 h-2 w-2 rounded-full bg-djassa-red ring-2 ring-white" />
            </Link>
            <Link to="/messages" className="hidden h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-full border border-[rgba(18,18,18,0.12)] text-djassa-black/70 transition hover:border-djassa-red/50 hover:text-djassa-red active:scale-[0.98] sm:inline-flex" aria-label="Aide" title="Aide">
              <CircleHelp size={22} />
            </Link>
            {!isAdmin && (
              <Link to="/support" className="hidden h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-full border border-[rgba(18,18,18,0.12)] text-djassa-black/70 transition hover:border-djassa-red/50 hover:text-djassa-red active:scale-[0.98] sm:inline-flex" aria-label="Service client" title="Service client">
                <LifeBuoy size={22} />
              </Link>
            )}
            <Link to="/" className="hidden min-h-[44px] items-center rounded-full px-3 py-2 font-DM-Sans text-sm font-bold text-djassa-black transition hover:text-djassa-red sm:inline-flex">
              Marché
            </Link>
            <Link to={isAdmin ? '/admin' : '/dashboard-pro/ma-boutique'} className="flex min-h-[44px] items-center gap-2.5 rounded-full py-1 pl-1 pr-2 transition hover:bg-[#F6F6F6]" aria-label={isAdmin ? 'Mon profil admin' : 'Mon profil Pro'}>
              <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[#EFEFEF] font-DM-Sans text-[13px] font-bold text-djassa-black" aria-hidden="true">
                {initialesDe(user?.nom)}
              </span>
              <span className="hidden max-w-[160px] truncate font-DM-Sans text-sm font-bold text-djassa-black lg:inline">{user?.nom}</span>
            </Link>
          </div>
        </div>
      </header>

      {/* Sidebar desktop (visible dès la tablette pour éviter le drawer superposé) */}
      <aside className="fixed bottom-0 left-0 top-16 z-40 hidden w-72 border-r border-[rgba(18,18,18,0.08)] bg-white md:block">
        <SidebarContent counts={counts} />
      </aside>

      {/* Drawer mobile (uniquement sous md) */}
      {drawer && (
        <div className="fixed inset-0 z-[80] md:hidden">
          <button className="absolute inset-0 bg-[#0A0A0A]/40" onClick={() => setDrawer(false)} aria-label="Fermer le menu" />
          <div className="absolute inset-y-0 left-0 w-[290px] max-w-[86vw] animate-[drawerIn_.28s_cubic-bezier(.22,1,.36,1)] bg-white shadow-2xl">
            <SidebarContent onNavigate={() => setDrawer(false)} counts={counts} showBrand />
            <button onClick={() => setDrawer(false)} className="absolute right-3 top-4 flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-full bg-[#F6F6F6] text-djassa-black transition hover:text-djassa-red" aria-label="Fermer">
              <X size={20} />
            </button>
          </div>
        </div>
      )}

      <div className="md:pl-72">
        <main key={location.pathname} className="route-enter mx-auto max-w-[1400px] px-4 pb-28 pt-5 sm:px-6 lg:px-8 lg:pb-12 lg:pt-7">
          <Outlet />
        </main>
      </div>

      {/* Barre mobile (masquée si le drawer est ouvert ou sur grand écran) */}
      <nav className={`fixed inset-x-0 bottom-0 z-50 border-t border-[rgba(18,18,18,0.08)] bg-white pb-[env(safe-area-inset-bottom)] md:hidden ${drawer ? 'hidden' : ''}`} aria-label="Navigation Pro mobile">
        <div className="mx-auto flex max-w-lg items-stretch justify-around px-1">
          {nav.filter((item) => !item.desktopOnly).map(({ to, end, short, icon: Icon, key, tab }) => {
            const activeTab = location.pathname === '/admin' ? (new URLSearchParams(location.search).get('tab') || 'overview') : null;
            return (
              <NavLink
                key={to}
                to={to}
                end={end}
                className={({ isActive }) => {
                  const isItemActive = isAdmin ? (tab ? activeTab === tab : location.pathname.startsWith(to)) : isActive;
                  return `relative flex flex-1 flex-col items-center gap-0.5 py-2.5 font-DM-Sans text-[13px] font-bold transition ${
                    isItemActive ? 'text-djassa-red' : 'text-djassa-black/50'
                  }`;
                }}
              >
                {({ isActive }) => {
                  const activeTabNow = location.pathname === '/admin' ? (new URLSearchParams(location.search).get('tab') || 'overview') : null;
                  const isItemActive = isAdmin ? (tab ? activeTabNow === tab : location.pathname.startsWith(to)) : isActive;
                  return (
                    <>
                      <span className="relative">
                        <Icon size={20} strokeWidth={isItemActive ? 2.6 : 2} />
                        {key && counts[key] > 0 && (
                          <span className="absolute -right-2 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-djassa-red px-0.5 font-DM-Sans text-xs font-bold text-white">
                            {counts[key] > 9 ? '9+' : counts[key]}
                          </span>
                        )}
                      </span>
                      {short}
                    </>
                  );
                }}
              </NavLink>
            );
          })}
        </div>
      </nav>

      <style>{`@keyframes drawerIn { from { transform: translateX(-100%) } to { transform: translateX(0) } }`}</style>
    </div>
  );
}
