/**
 * Nom affiché du vendeur d'un article.
 *
 * Le nom d'un vendeur Pro vit dans le catalogue (`boutique.nom_boutique`).
 * Le nom d'un particulier vit dans le service auth (autre base) : le catalogue
 * public ne l'expose pas. On n'invente donc jamais de nom — on affiche un
 * libellé neutre qui reste exact.
 *
 * @param {object} article Article au format de l'API catalogue.
 * @returns {string} Nom du vendeur ou libellé neutre.
 */
export function sellerName(article) {
  const boutique = article?.boutique;
  const pro = Boolean(boutique?.id || article?.est_neuf_boutique);

  const raw = pro
    ? boutique?.nom_boutique
    : article?.proprietaire?.nom;

  const name = String(raw ?? '').trim();
  if (name) return name;

  return pro ? 'Boutique Pro' : 'Vendeur particulier';
}

/**
 * Identité du vendeur pour l'affichage : nom + quartier quand il existe.
 * @param {object} article Article au format de l'API catalogue.
 * @returns {string} Libellé « nom · quartier ».
 */
export function sellerLabel(article) {
  const name = sellerName(article);
  const quartier = String(article?.quartier ?? '').trim();
  return quartier ? `${name} · ${quartier}` : name;
}
