/**
 * Source de vérité unique de la navigation visible par rôle.
 *
 * Consommée par :
 *  - components/Navbar.jsx     (barre desktop + tiroir mobile)
 *  - components/MobileMenu.jsx (burger du hero d'accueil)
 *
 * Aucune surface de navigation ne décide seule de ce qu'elle affiche :
 * elle lit `getNavConfig(auth)` et rend les éléments fournis.
 * Les rôles sont ceux déjà normalisés par AuthContext
 * (visiteur non connecté, particulier, vendeur_pro, livreur, admin).
 */
import {
  Heart, LayoutGrid, LifeBuoy, MessageCircle, Plus, ShieldCheck, ShoppingCart, Store, Truck, UserRound,
} from 'lucide-react';

/** Rôles d'affichage normalisés (mêmes valeurs que user.role côté AuthContext). */
export const NAV_ROLES = {
  VISITEUR: 'visiteur',
  PARTICULIER: 'particulier',
  VENDEUR_PRO: 'vendeur_pro',
  LIVREUR: 'livreur',
  ADMIN: 'admin',
};

/** Rôle d'affichage à partir du contexte Auth (user.role est déjà normalisé). */
export function resolveNavRole({ isAuthenticated, user, isAdmin, isPro } = {}) {
  if (!isAuthenticated || !user) return NAV_ROLES.VISITEUR;
  if (isAdmin) return NAV_ROLES.ADMIN;
  if (isPro) return NAV_ROLES.VENDEUR_PRO;
  if (user.role === NAV_ROLES.LIVREUR) return NAV_ROLES.LIVREUR;
  return NAV_ROLES.PARTICULIER;
}

/**
 * Liens marketplace communs à tous les rôles.
 * Souhaits reste public : le mur se consulte sans compte, seules les actions invitent à se connecter.
 */
const MARKETPLACE_LINKS = [
  { key: 'catalogue', to: '/#feed', label: 'Catalogue', desc: 'Toutes les annonces', icon: LayoutGrid },
  { key: 'souhaits', to: '/souhaits', label: 'Souhaits', desc: 'Mur des souhaits', icon: Heart },
  { key: 'boutiques', to: '/?marche=neuf', label: 'Boutiques Pro', desc: 'Boutiques vérifiées', icon: Store },
];

/**
 * Espace personnel par rôle. Le libellé reste « Mon Djassa »,
 * seule la destination change (dashboardPath d'AuthContext fait foi).
 */
const SPACE_BY_ROLE = {
  [NAV_ROLES.PARTICULIER]: { key: 'espace', to: '/dashboard', label: 'Mon Djassa', desc: 'Tableau de bord', icon: UserRound },
  [NAV_ROLES.VENDEUR_PRO]: { key: 'espace', to: '/dashboard-pro', label: 'Mon Djassa', desc: 'Espace Pro', icon: Store },
  [NAV_ROLES.LIVREUR]: { key: 'espace', to: '/devenir-livreur', label: 'Mon Djassa', desc: 'Espace livreur', icon: Truck },
  [NAV_ROLES.ADMIN]: { key: 'espace', to: '/admin', label: 'Mon Djassa', desc: 'Administration', icon: ShieldCheck },
};

export function getNavConfig({ isAuthenticated, user, isAdmin, isPro, dashboardPath } = {}) {
  const role = resolveNavRole({ isAuthenticated, user, isAdmin, isPro });
  const isGuest = role === NAV_ROLES.VISITEUR;
  // Le livreur reste acheteur mais ne publie pas : /publier appartient au parcours vendeur
  // (RequireAuth + OnboardingGuard vers /choisir-offre), hors de son espace.
  const canPublish = role === NAV_ROLES.PARTICULIER || role === NAV_ROLES.VENDEUR_PRO;
  const spaceBase = SPACE_BY_ROLE[role] ?? null;

  return {
    role,
    isGuest,
    links: MARKETPLACE_LINKS,
    actions: {
      publish: canPublish ? { key: 'publier', to: '/publier', label: 'Publier', icon: Plus } : null,
      // Panier conservé pour tous : /panier est une route publique (connexion demandée au paiement).
      cart: { key: 'panier', to: '/panier', label: 'Panier', icon: ShoppingCart },
      messages: isGuest ? null : { key: 'messages', to: '/messages', label: 'Messages', icon: MessageCircle },
      // Service client : ouvert aux particuliers, vendeurs Pro et livreurs.
      // L'admin ne demande pas le support, il le traite (/admin/support).
      support: role === NAV_ROLES.ADMIN
        ? null
        : { key: 'support', to: '/support', label: 'Service client', icon: LifeBuoy },
    },
    space: spaceBase ? { ...spaceBase, to: dashboardPath || spaceBase.to } : null,
    // Accès complémentaire propre au rôle (la vitrine du Pro n'existe que pour lui).
    roleLinks: role === NAV_ROLES.VENDEUR_PRO
      ? [{ key: 'ma-boutique', to: '/dashboard-pro/ma-boutique', label: 'Ma boutique', desc: 'Gérer ma vitrine', icon: Store }]
      : [],
    authActions: isGuest
      ? [
        { key: 'connexion', to: '/login', label: 'Connexion', icon: UserRound },
        { key: 'inscription', to: '/register', label: "S'inscrire" },
      ]
      : [],
  };
}
