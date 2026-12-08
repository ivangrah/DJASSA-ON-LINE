import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  Activity, ArrowLeftRight, BadgeCheck, Bell, BellRing, IdCard, LayoutDashboard,
  LogOut, Megaphone, Menu, ReceiptText, Server, Settings, Settings2, ShieldCheck, ShoppingBag, Sparkles, Store, Truck, Users, X,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { Avatar } from '../components/ui';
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
  { to: '/admin?tab=users', tab: 'users', label: 'Utilisateurs & Audit', short: 'Users', icon: Users },
  { to: '/admin?tab=boutiques', tab: 'boutiques', label: 'Boutiques & CA', short: 'Boutiques', icon: Store },
  { to: '/admin?tab=offres', tab: 'offres', label: 'Offres & Plans', short: 'Offres', icon: ReceiptText },
  { to: '/admin?tab=notifications', tab: 'notifications', label: 'Notifications & Email', short: 'Notif', icon: BellRing },
  { to: '/admin/publicites', label: 'Publicités & Promos', short: 'Pubs', icon: Megaphone },
  { to: '/admin/candidatures', label: 'Candidatures livreur', short: 'Candidats', icon: IdCard, desktopOnly: true },
  { to: '/admin/missions-livreur', label: 'Missions livreur', short: 'Missions', icon: Truck, desktopOnly: true },
  { to: '/admin?tab=system', tab: 'system', label: 'Maintenance & Profil', short: 'Système', icon: Settings },
];

function SidebarContent({ onNavigate, counts }) {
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
    <div className="flex h-full flex-col text-white" style={{ background: 'linear-gradient(180deg, #780000 0%, #4A0000 55%, #140505 100%)' }}>
      {/* ===== MARQUE ===== */}
      <div className="px-5 pb-4 pt-5">
        <Link to="/" className="group flex items-center gap-3" onClick={onNavigate} aria-label="Djassa Online — accueil">
          <img src="/images/logo-mark.svg" alt="" className="h-11 w-11 shrink-0 rounded-[5px] shadow-[0_6px_20px_rgba(120,0,0,0.55)] transition group-hover:shadow-[0_8px_26px_rgba(120,0,0,0.75)]" />
          <div className="min-w-0">
            <p className="font-display text-[1.25rem] font-extrabold leading-none tracking-tight">
              Djassa <span className="text-white/45">Online</span>
            </p>
            <p className={`mt-1.5 uppercase ${isAdmin ? 'font-sans text-xs font-semibold tracking-[0.14em] text-white/75' : 'font-display text-xs font-extrabold tracking-[0.24em] text-djassa-red'}`}>
              {isAdmin ? 'Supervision plateforme' : 'Espace vendeur'}
            </p>
          </div>
        </Link>
      </div>

      {/* ===== IDENTITÉ / BADGE ADMIN ===== */}
      <div className="px-4">
        <div className="relative overflow-hidden rounded-[5px] bg-white/10 px-3.5 py-3.5">
          <div className="relative flex items-center gap-3">
            <Avatar name={isAdmin ? 'SA' : nomBoutique} size={42} tone="red" />
            <div className="min-w-0 flex-1">
              {isAdmin ? (
                <>
                  <p className="font-sans text-[0.875rem] font-extrabold uppercase tracking-[0.14em] text-white">SUPER ADMIN</p>
                  <p className="mt-1 inline-flex items-center gap-1 rounded-[5px] bg-white/12 px-2 py-1 font-sans text-[0.8125rem] font-extrabold uppercase tracking-[0.12em] text-white/90">
                    <ShieldCheck size={16} aria-hidden="true" /> Accès Total
                  </p>
                </>
              ) : (
                <>
                  <p className="truncate font-sans text-[0.9375rem] font-extrabold">{nomBoutique}</p>
                  <p className="mt-0.5 flex items-center gap-1 text-[0.8125rem] font-bold uppercase tracking-wide text-white/55">
                    {boutique?.verifie ? (
                      <><BadgeCheck size={16} className="text-white" /> Vendeur vérifié</>
                    ) : (
                      <><Sparkles size={16} className="text-white" /> Offre Pro active</>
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
              className="relative mt-3 flex min-h-[2.875rem] items-center justify-center rounded-[5px] bg-white px-4 py-2.5 font-sans text-[0.875rem] font-extrabold text-[#780000] transition hover:bg-white/85"
            >
              Créer ma boutique
            </Link>
          )}
        </div>
      </div>

      {/* ===== NAVIGATION ===== */}
      <nav className={`mt-4 min-h-0 flex-1 px-3 ${isAdmin ? 'space-y-0.5 overflow-y-auto overscroll-contain' : 'space-y-1 overflow-y-auto'}`} aria-label="Navigation espace Pro">
        <p className={`px-3.5 uppercase ${isAdmin ? 'mb-1 font-sans text-xs font-bold tracking-[0.12em] text-white/60' : 'mb-2 font-display text-xs font-extrabold tracking-[0.24em] text-white/50'}`}>Pilotage</p>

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
                const adminTypo = isItemActive ? 'font-sans text-sm font-semibold' : 'font-sans text-sm font-medium';
                return `group flex items-center gap-3 rounded-[5px] px-3.5 ${isAdmin ? 'py-2' : 'py-2.5'} ${isAdmin ? adminTypo : 'text-[0.9375rem] font-bold'} transition-all duration-200 ${
                  isItemActive
                    ? 'bg-[#0A0A0A] text-white shadow-[0_8px_22px_rgba(0,0,0,0.35)]'
                    : 'text-white/75 hover:bg-black/20 hover:text-white'
                }`;
              }}
            >
              {({ isActive }) => {
                const isItemActive = isAdmin ? active : isActive;
                return (
                  <>
                    <span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-[5px] transition ${
                      isItemActive
                        ? 'bg-white/15 text-white'
                        : 'bg-white/10 text-white/80 group-hover:bg-white/20'
                    }`}>
                      <Icon size={20} strokeWidth={isItemActive ? 2.6 : 2} />
                    </span>
                    <span className="min-w-0 flex-1 leading-tight">{label}</span>
                    {key && counts[key] > 0 && (
                      <span className="flex h-[1.375rem] min-w-[1.375rem] shrink-0 items-center justify-center rounded-[5px] bg-white px-1 font-sans text-xs font-extrabold tabular-nums text-[#780000]">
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
      <div className="px-4 pb-2">
        <div className="relative overflow-hidden rounded-[5px] bg-white/[0.04] p-3.5">
          {isAdmin ? (
            <>
              <p className="font-sans text-xs font-bold uppercase tracking-[0.12em] text-white/60">État Système</p>
              <div className="mt-2.5 flex items-center gap-2">
                <span className="flex h-7 w-7 items-center justify-center rounded-[5px] bg-emerald-500/15 text-emerald-300">
                  <Server size={16} aria-hidden="true" />
                </span>
                <span className="font-sans text-sm font-medium text-white/90"><span className="font-mono tabular-nums">5</span> Microservices Actifs</span>
              </div>
              <p className="mt-2 flex items-center gap-1.5 font-sans text-xs text-white/55">
                <span className="h-1.5 w-1.5 rounded-full bg-emerald-400" aria-hidden="true" /> Gateway, Auth, Catalogue, Troc, Escrow
              </p>
            </>
          ) : (
            <>
              <p className="font-sans text-[0.8125rem] font-extrabold uppercase tracking-[0.2em] text-white/40">Santé boutique</p>
              <div className="mt-2.5 flex items-center justify-between gap-2">
                <span className="text-[0.875rem] font-bold text-white/85">Offre Pro active</span>
                {joursRestants !== null && (
                  <span className="font-sans text-[0.8125rem] font-extrabold tabular-nums text-white/60">{joursRestants} j restants</span>
                )}
              </div>
              <p className="mt-2 text-[0.8125rem] text-white/45">Compte vérifié · Paiements sécurisés</p>
            </>
          )}
        </div>
      </div>

      {/* ===== PROFIL ===== */}
      <div className="px-5 pb-4 pt-3">
        <div className="flex items-center gap-3">
          <Avatar name={nomUser} size={34} tone="red" />
          <div className="min-w-0 flex-1">
            <p className="truncate font-sans text-[0.875rem] font-extrabold">{nomUser}</p>
            <p className="truncate text-[0.8125rem] text-white/40">{user?.email}</p>
          </div>
          <button
            type="button"
            onClick={logout}
            className="flex h-11 w-11 min-h-[44px] min-w-[44px] shrink-0 items-center justify-center -my-1.5 -mr-1.5 rounded-[5px] text-white/50 transition hover:bg-black/25 hover:text-white"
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
  const [drawer, setDrawer] = useState(false);

  useEffect(() => {
    setDrawer(false);
    window.scrollTo(0, 0);
  }, [location.pathname]);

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
    <div className="min-h-screen bg-djassa-cream font-DM-Sans text-djassa-black">
      {/* Sidebar desktop (visible dès la tablette pour éviter le drawer superposé) */}
      <aside className="fixed inset-y-0 left-0 z-40 hidden w-72 md:block">
        <SidebarContent counts={counts} />
      </aside>

      {/* Drawer mobile (uniquement sous md) */}
      {drawer && (
        <div className="fixed inset-0 z-[80] md:hidden">
          <button className="absolute inset-0 bg-[#0A0A0A]/40" onClick={() => setDrawer(false)} aria-label="Fermer le menu" />
          <div className="absolute inset-y-0 left-0 w-[290px] max-w-[86vw] animate-[drawerIn_.28s_cubic-bezier(.22,1,.36,1)] shadow-2xl">
            <SidebarContent onNavigate={() => setDrawer(false)} counts={counts} />
            <button onClick={() => setDrawer(false)} className="absolute right-3 top-4 flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] bg-white/10 text-white" aria-label="Fermer">
              <X size={20} />
            </button>
          </div>
        </div>
      )}

      <div className="md:pl-72">
        {/* Barre supérieure */}
        <header className="sticky top-0 z-30 bg-white">
          <div className="flex h-16 items-center gap-3 px-4 sm:px-6 lg:px-8">
            <button onClick={() => setDrawer(true)} className="flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] text-djassa-black/70 transition hover:bg-djassa-cloud md:hidden" aria-label="Ouvrir le menu">
              <Menu size={22} />
            </button>
            <div className="min-w-0">
              <p className={`truncate ${isAdmin ? 'font-sans text-xs font-bold uppercase tracking-[0.15em] text-[#780000]' : 'font-display text-[0.8125rem] font-extrabold uppercase tracking-[0.2em] text-djassa-red'}`}>
                {isAdmin ? 'Administration' : 'Espace vendeur Pro'}
              </p>
              <p className={`truncate ${isAdmin ? 'font-display text-base font-bold tracking-tight text-neutral-950' : 'font-display text-[1rem] font-extrabold'}`}>
                {isAdmin ? 'Supervision de la plateforme' : 'Pilotage de votre activité'}
              </p>
            </div>

            <div className="ml-auto flex items-center gap-2">
              <SoundToggle className="text-djassa-black/60 hover:bg-djassa-cloud hover:text-djassa-black" />
              <Link to="/messages" data-notification-bell className="hidden h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] text-djassa-black/60 transition hover:bg-djassa-cloud hover:text-djassa-black sm:inline-flex active:scale-[0.98]" aria-label="Notifications — mes messages">
                <Bell size={24} />
              </Link>
              <Link to="/" className="hidden rounded-[5px] px-3 py-2 font-sans text-[0.875rem] font-extrabold text-djassa-black/70 transition hover:text-djassa-red sm:inline-flex">
                Marché
              </Link>
              <Link to={isAdmin ? '/admin' : '/dashboard-pro/ma-boutique'} className="flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] ring-2 ring-transparent transition hover:ring-djassa-red/40" aria-label={isAdmin ? 'Mon profil admin' : 'Mon profil Pro'}>
                <Avatar name={user?.nom} size={34} tone="red" />
              </Link>
            </div>
          </div>
        </header>

        <main key={location.pathname} className="route-enter mx-auto max-w-[1400px] px-4 pb-28 pt-5 sm:px-6 lg:px-8 lg:pb-12 lg:pt-7">
          <Outlet />
        </main>
      </div>

      {/* Barre mobile (masquée si le drawer est ouvert ou sur grand écran) */}
      <nav className={`fixed inset-x-0 bottom-0 z-50 bg-white pb-[env(safe-area-inset-bottom)] md:hidden ${drawer ? 'hidden' : ''}`} aria-label="Navigation Pro mobile">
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
                  return `relative flex flex-1 flex-col items-center gap-0.5 py-2.5 text-[0.8125rem] font-bold transition ${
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
                          <span className="absolute -right-2 -top-1 flex h-5 min-w-5 items-center justify-center rounded-[5px] bg-djassa-red px-0.5 font-sans text-xs font-extrabold text-white">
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
