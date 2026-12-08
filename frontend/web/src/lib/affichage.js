/** Utilitaires partagés (publicités/promos administrables, validation d'URL). */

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

/**
 * Valide une destination dynamique (redirect_to, cta_url, payment_url…) avant
 * navigation ou href. N'accepte que :
 *  - un chemin interne commençant par '/' (sans '//', sans anti-slash) ;
 *  - une URL absolue http(s).
 * Retourne null pour tout le reste : javascript:, data:, vbscript:, protocol-relative
 * ('//evil.com'), anti-slash ('/\\evil.com'), caractères de contrôle (tab, newline…).
 */
export function safeUrl(value) {
  if (typeof value !== 'string') return null;
  const url = value.trim();
  if (!url) return null;
  // Les navigateurs suppriment tabulations/retours à la ligne : "java\tscript:" devient "javascript:".
  // eslint-disable-next-line no-control-regex -- refus volontaire des caractères de contrôle
  if (/[\u0000-\u001F\u007F]/.test(url)) return null;

  if (/^https?:\/\//i.test(url)) {
    try {
      const parsed = new URL(url);
      return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : null;
    } catch {
      return null;
    }
  }

  if (!url.startsWith('/')) return null;
  // '//evil.com' est protocol-relative ; '/\evil.com' est interprété comme '//evil.com' par les navigateurs.
  if (url.startsWith('//') || url.includes('\\')) return null;
  return url;
}
