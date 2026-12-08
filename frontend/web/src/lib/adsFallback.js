/**
 * Visuels de secours du carrousel publicitaire de la page d'accueil.
 *
 * Affichés uniquement quand l'API n'a renvoyé aucune publicité active ET que le
 * catalogue n'a fourni aucune vraie annonce avec image (AdCarousel). Ce sont des
 * visuels génériques de marque : les textes restent volontairement larges, sans
 * promesse produit chiffrée.
 *
 * Les images sont des détourages à fond transparent (WebP avec alpha), d'où
 * `fit: 'contain'` : elles doivent être présentées entières sur le fond sombre,
 * jamais recadrées par `object-cover`. `width`/`height` sont les dimensions
 * réelles du fichier (attributs anti-CLS).
 */
export const FALLBACK_ADS = [
  {
    id: 'panier-shopping',
    kicker: 'Occasion & Troc',
    title: 'Le panier malin.',
    sub: 'Des bonnes affaires d’occasion, près de chez vous à Abidjan.',
    img: '/images/ads/pub-01-panier-shopping.webp',
    width: 736,
    height: 1307,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
  {
    id: 'ordinateur-podcast',
    kicker: 'Tech & Bonnes affaires',
    title: 'Le numérique d’occasion.',
    sub: 'Ordinateurs, accessoires et bons plans à petit prix.',
    img: '/images/ads/pub-02-ordinateur-podcast.webp',
    width: 736,
    height: 490,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
  {
    id: 'casque-audio',
    kicker: 'Audio & Tech',
    title: 'Le bon son, d’occasion.',
    sub: 'Casques et enceintes vérifiés, payés en confiance.',
    img: '/images/ads/pub-03-casque-audio.webp',
    width: 700,
    height: 700,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
  {
    id: 'cle-securite',
    kicker: 'Sécurité',
    title: 'Votre compte, votre accès.',
    sub: 'Paiement séquestré et PIN à la remise, en toute confiance.',
    img: '/images/ads/pub-04-cle-securite.webp',
    width: 736,
    height: 734,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
  {
    id: 'ambiance-fete',
    kicker: 'Saison des fêtes',
    title: 'Ambiance de fête.',
    sub: 'Préparez vos célébrations avec les bons plans du moment.',
    img: '/images/ads/pub-05-ambiance-fete.webp',
    width: 736,
    height: 1308,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
  {
    id: 'pere-noel-actu',
    kicker: 'Le père Noël lit la presse',
    title: 'Les actus du Djassa.',
    sub: 'Nouveautés, promos et annonces fraîches toute la journée.',
    img: '/images/ads/pub-06-pere-noel-actu.webp',
    width: 736,
    height: 981,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
  {
    id: 'noel-abidjan',
    kicker: 'Noël à Abidjan',
    title: 'Joyeux Noël !',
    sub: 'Toute l’équipe Djassa vous souhaite de belles fêtes.',
    img: '/images/ads/pub-07-noel-abidjan.webp',
    width: 896,
    height: 1200,
    fit: 'contain',
    ctaUrl: '#feed',
    ctaLabel: 'Voir les annonces',
  },
];

export default FALLBACK_ADS;
