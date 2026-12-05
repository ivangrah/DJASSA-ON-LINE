/** Utilitaires partagés pour les publicités/promos administrables (API /publicites). */

/** Normalise une réponse API en tableau (liste brute ou enveloppe { data }). */
export function publicitesFromResponse(data) {
  if (Array.isArray(data?.data)) return data.data;
  if (Array.isArray(data)) return data;
  return [];
}

/** Tri par ordre d'affichage croissant (l'ordre admin pilote l'accueil). */
export function sortPublicites(list) {
  return [...(Array.isArray(list) ? list : [])].sort((a, b) => (Number(a.ordre) || 0) - (Number(b.ordre) || 0));
}

/** Vrai si le CTA pointe vers un site externe (http/https). */
export function isExternalUrl(url) {
  return /^https?:\/\//i.test(url ?? '');
}
