/**
 * Coordonnées publiques du service client Djassa Online.
 *
 * Source unique de vérité, lue depuis les variables d'environnement Vite :
 *   VITE_SUPPORT_EMAIL    — adresse e-mail du support (ex. support@djassa.ci)
 *   VITE_SUPPORT_PHONE    — téléphone / WhatsApp du support
 *   VITE_SUPPORT_ADDRESS  — adresse postale du siège, Abidjan
 *
 * Tant qu'une valeur n'est pas renseignée, le site affiche un texte neutre
 * et invite à passer par la page « Service client » (/support). Aucune
 * coordonnée n'est inventée : une valeur absente reste absente.
 */

/** Valeurs brutes (peuvent être vides). */
const RAW = {
  email: (import.meta.env.VITE_SUPPORT_EMAIL ?? '').trim(),
  phone: (import.meta.env.VITE_SUPPORT_PHONE ?? '').trim(),
  address: (import.meta.env.VITE_SUPPORT_ADDRESS ?? '').trim(),
};

/** Le support est-il joignable hors application ? */
export const supportContact = {
  email: RAW.email,
  phone: RAW.phone,
  address: RAW.address,
  /** true si au moins une coordonnée publique est renseignée. */
  isPublished: Boolean(RAW.email || RAW.phone || RAW.address),
};

/**
 * Texte de contact pour les pages légales.
 * @param {string} fallback Libellé de repli (ex. « le service client »).
 */
export function supportContactLine(fallback = 'le service client') {
  const parts = [];
  if (RAW.email) parts.push(RAW.email);
  if (RAW.phone) parts.push(RAW.phone);
  if (RAW.address) parts.push(`${RAW.address}, Abidjan, Côte d’Ivoire`);
  if (parts.length === 0) return fallback;
  return parts.join(' · ');
}

/**
 * Coordonnées formatées pour un affichage court (page Support, cartes).
 * Retourne null quand rien n'est publié : l'appelant affiche alors un lien
 * vers /support plutôt qu'un contact vide.
 */
export function supportContactParts() {
  const parts = [];
  if (RAW.email) parts.push({ type: 'email', value: RAW.email, href: `mailto:${RAW.email}` });
  if (RAW.phone) parts.push({ type: 'phone', value: RAW.phone, href: `tel:${RAW.phone.replace(/[^\d+]/g, '')}` });
  if (RAW.address) parts.push({ type: 'address', value: RAW.address, href: null });
  return parts;
}
