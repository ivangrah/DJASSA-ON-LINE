import { useMemo, useRef, useState } from 'react';
import { usePageReveal } from '../hooks/usePageReveal';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  BadgeCheck, Heart, Mail, MapPin, Phone, ShoppingBag,
  Star, Store, TrendingUp,
} from 'lucide-react';
import { api } from '../lib/api';
import { ProductCardSkeleton, EmptyState } from '../components/ui';
import { formatFCFA, formatNumberFR } from '../lib/format';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';

const EMPTY_ARTICLES = [];

const TABS = [
  { key: 'tous', label: 'Tous' },
  { key: 'nouveautes', label: 'Nouveautés' },
  { key: 'promotions', label: 'Promotions' },
  { key: 'populaires', label: 'Plus populaires' },
];

/** Vitrine Boutique Pro — /boutique/:slug */
export default function BoutiquePage() {
  const { slug } = useParams();
  const navigate = useNavigate();
  const { isAuthenticated } = useAuth();
  const toast = useToast();
  const [page, setPage] = useState(1);
  const [tab, setTab] = useState('tous');
  const [favs, setFavs] = useState([]);
  const [badLogo, setBadLogo] = useState(null);
  const [badBanniere, setBadBanniere] = useState(null);
  const scope = useRef(null);
  usePageReveal(scope);

  const { data, isLoading, isError } = useQuery({
    queryKey: ['boutique', slug, page],
    queryFn: async () => (await api.get(`/boutiques/${slug}`, { params: { page } })).data,
    enabled: Boolean(slug),
  });

  // L’endpoint renvoie la ressource boutique seule ({ data: {...} }) : normaliser ici.
  const boutique = data?.boutique ?? data?.data ?? null;
  const articles = data?.articles?.data ?? EMPTY_ARTICLES;
  const meta = data?.articles?.meta;
  const totalArticles = meta?.total ?? articles.length;
  const shopName = boutique?.nom_boutique?.trim() || 'Boutique';

  // Onglets : filtre/tri front sur la page d’articles chargée uniquement
  // (la pagination serveur — 12/page, meta.last_page — est inchangée).
  const visibleArticles = useMemo(() => {
    if (tab === 'nouveautes') {
      return [...articles].sort(
        (a, b) => new Date(b.created_at ?? 0).getTime() - new Date(a.created_at ?? 0).getTime(),
      );
    }
    if (tab === 'promotions') {
      // Même définition que ProductCard : vente_flash && prix_flash (prix barré = prix).
      return articles.filter((a) => a.vente_flash && a.prix_flash);
    }
    if (tab === 'populaires') {
      return [...articles].sort(
        (x, y) => (Number(y.vues || 0) - Number(x.vues || 0)) || (Number(y.favoris || 0) - Number(x.favoris || 0)),
      );
    }
    return articles;
  }, [articles, tab]);

  // Catégories réelles déduites des articles de la page chargée (aucune catégorie inventée).
  const categories = useMemo(
    () => [...new Set(articles.map((a) => String(a?.categorie ?? '').trim()).filter(Boolean))],
    [articles],
  );

  // BoutiqueResource n’expose pas utilisateur_id : le contact passe par le premier
  // article chargé (proprietaire.id réel), comme ProductDetail (même URL /messages).
  const contactArticle = articles.find((a) => a?.proprietaire?.id) ?? null;

  const toggleFav = (id) => setFavs((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

  const selectTab = (key) => {
    setTab(key);
    setPage(1);
  };

  const contactBoutique = () => {
    if (!contactArticle) return;
    if (!isAuthenticated) {
      toast.info('Connectez-vous pour continuer.');
      navigate('/login', { state: { from: `/boutique/${slug}` } });
      return;
    }
    navigate(`/messages?to=${contactArticle.proprietaire.id}&article=${contactArticle.id}`);
  };

  if (isLoading) {
    return (
      <div className="mx-auto max-w-7xl px-4 py-6">
        <div className="skeleton h-40 w-full rounded-[5px]" />
        <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">{Array.from({ length: 8 }).map((_, i) => <ProductCardSkeleton key={i} />)}</div>
      </div>
    );
  }

  if (isError || !boutique) {
    return (
      <div className="mx-auto max-w-md px-4 py-20 text-center">
        <p className="font-spacegrotesk text-lg font-extrabold">Boutique introuvable</p>
        <Link to="/" className="btn-red btn-sm mt-4">Retour au fil</Link>
      </div>
    );
  }

  const phoneHref = boutique.telephone ? `tel:${String(boutique.telephone).replace(/[\s.-]/g, '')}` : null;
  const showLogo = Boolean(boutique.logo) && badLogo !== boutique.logo;
  const showBanniere = Boolean(boutique.banniere) && badBanniere !== boutique.banniere;
  const noteDisplay = Number(boutique.nombre_avis) > 0
    ? `${Number(boutique.note_moyenne || 0).toLocaleString('fr-FR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}/5`
    : '—';
  const cardClass = 'rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] p-4 shadow-card';
  const cardTitleClass = 'font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-djassa-red';

  return (
    <div ref={scope} data-reveal className="mx-auto max-w-7xl px-3 pb-10 sm:px-6">
      <nav className="mt-2 flex min-w-0 flex-wrap items-center gap-x-1 font-DM-Sans text-xs text-djassa-black/55" aria-label="Fil d’Ariane">
        <Link to="/" className="hover:text-djassa-red">Accueil</Link> <span className="px-1">/</span>
        <span className="font-semibold text-djassa-red">Boutique</span> <span className="px-1">/</span>
        <span className="inline-block max-w-[55vw] truncate font-semibold text-djassa-black" title={shopName} aria-current="page">{shopName}</span>
      </nav>

      {showBanniere && (
        <img
          src={boutique.banniere}
          alt=""
          className="mt-2 h-40 w-full rounded-[5px] border-none object-cover sm:h-56 lg:h-64"
          loading="lazy"
          decoding="async"
          onError={() => setBadBanniere(boutique.banniere)}
        />
      )}

      {/* ===== HERO ROUGE ===== */}
      <section className="relative mt-2 overflow-hidden rounded-[5px] bg-djassa-red px-5 py-6 text-white shadow-card sm:px-8 sm:py-8">
        <div className="relative z-10 flex flex-wrap items-center gap-4 sm:gap-5">
          <div className="flex h-20 w-20 shrink-0 items-center justify-center overflow-hidden rounded-[5px] bg-white font-spacegrotesk text-3xl font-extrabold text-djassa-red shadow-card sm:h-24 sm:w-24">
            {showLogo ? (
              <img src={boutique.logo} alt="" className="h-full w-full object-cover" loading="lazy" decoding="async" onError={() => setBadLogo(boutique.logo)} />
            ) : (
              shopName.slice(0, 1).toUpperCase()
            )}
          </div>
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-2">
              <h1 className="min-w-0 font-spacegrotesk text-[24px] font-extrabold leading-tight tracking-tight [overflow-wrap:anywhere] sm:text-[32px]">{boutique.nom_boutique}</h1>
              {Boolean(boutique.verifie) && (
                <span className="inline-flex shrink-0 items-center gap-1 rounded-[5px] bg-white/15 px-2.5 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide">
                  <BadgeCheck size={16} /> Vérifié
                </span>
              )}
            </div>
            <p className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1.5 font-DM-Sans text-sm text-white/85">
              {(boutique.adresse || boutique.ville) && (
                <span className="flex min-w-0 items-center gap-1.5">
                  <MapPin size={16} className="shrink-0" />
                  <span className="[overflow-wrap:anywhere]">{[boutique.adresse, boutique.ville].filter(Boolean).join(', ')}</span>
                </span>
              )}
              {boutique.telephone && (
                <a href={phoneHref} className="flex items-center gap-1.5 hover:text-white">
                  <Phone size={16} className="shrink-0" />{boutique.telephone}
                </a>
              )}
              {boutique.categorie && (
                <span className="flex min-w-0 items-center gap-1.5">
                  <Store size={16} className="shrink-0" />
                  <span className="[overflow-wrap:anywhere]">{boutique.categorie}</span>
                </span>
              )}
            </p>
            {contactArticle && (
              <button
                type="button"
                onClick={contactBoutique}
                aria-label={`Contacter ${shopName}`}
                className="mt-4 inline-flex min-h-[44px] items-center gap-2 rounded-[5px] bg-white px-4 py-2.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-djassa-red transition hover:bg-djassa-cream focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-djassa-red"
              >
                <Mail size={20} /> Contacter
              </button>
            )}
          </div>
          {/* Illustration devanture existante (assets du dépôt, aucun binaire ajouté, décorative uniquement). */}
          <div aria-hidden="true" className="relative ml-auto hidden shrink-0 lg:block">
            <img src="/images/illustrations/market-stand.png" alt="" className="h-40 w-auto select-none object-contain" loading="lazy" decoding="async" />
            <img src="/images/shop-open.webp" alt="" className="absolute -bottom-4 -left-10 h-16 w-auto -rotate-6 select-none object-contain drop-shadow-[0_8px_16px_rgba(0,0,0,0.35)]" loading="lazy" decoding="async" />
          </div>
        </div>
      </section>

      <div className="mt-4 grid gap-4 lg:grid-cols-[250px_minmax(0,1fr)]">
        {/* ===== COLONNE GAUCHE (sous la principale sur mobile) ===== */}
        <aside className="order-2 space-y-3 lg:order-1">
          {(boutique.description || boutique.telephone) && (
            <div className={cardClass}>
              <h2 className={cardTitleClass}>À propos</h2>
              {boutique.description && (
                <p className="mt-2 font-DM-Sans text-sm leading-relaxed text-djassa-black/70 [overflow-wrap:anywhere]">{boutique.description}</p>
              )}
              {boutique.telephone && (
                <a
                  href={phoneHref}
                  className="mt-3 flex min-h-[44px] w-full items-center justify-center gap-2 rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-djassa-red-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-djassa-red/40 focus-visible:ring-offset-2"
                >
                  <Phone size={20} /> Appeler
                </a>
              )}
            </div>
          )}

          <div className={cardClass}>
            <h2 className={cardTitleClass}>La boutique en chiffres</h2>
            <div className="mt-3 space-y-2.5">
              <div className="flex items-center justify-between font-DM-Sans text-sm">
                <span className="flex items-center gap-2 text-djassa-black/60"><TrendingUp size={20} className="shrink-0 text-djassa-red" /> Ventes</span>
                <span className="font-spacegrotesk font-extrabold tabular-nums">{formatNumberFR(boutique.total_ventes)}</span>
              </div>
              <div className="flex items-center justify-between font-DM-Sans text-sm">
                <span className="flex items-center gap-2 text-djassa-black/60"><Star size={20} className="shrink-0 text-djassa-red" /> Note</span>
                <span className="font-spacegrotesk font-extrabold tabular-nums">{noteDisplay}</span>
              </div>
              <div className="flex items-center justify-between font-DM-Sans text-sm">
                <span className="flex items-center gap-2 text-djassa-black/60"><ShoppingBag size={20} className="shrink-0 text-djassa-red" /> Articles</span>
                <span className="font-spacegrotesk font-extrabold tabular-nums">{formatNumberFR(totalArticles)}</span>
              </div>
            </div>
          </div>

          {categories.length > 0 && (
            <div className={cardClass}>
              <h2 className={cardTitleClass}>Catégories</h2>
              <ul className="mt-3 flex flex-wrap gap-1.5">
                {categories.map((categorie) => (
                  <li key={categorie} className="max-w-full">
                    <span
                      title={categorie}
                      className="inline-block max-w-full rounded-full bg-djassa-red-soft px-3 py-1.5 font-DM-Sans text-xs font-semibold text-djassa-red [overflow-wrap:anywhere]"
                    >
                      {categorie}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}

          <div className="overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card">
            <img src="/images/bag-heart.webp" alt="" aria-hidden="true" className="h-28 w-full object-cover"  loading="lazy" decoding="async" />
            <p className="p-3 font-DM-Sans text-xs leading-relaxed text-djassa-black/65">
              Chaque achat est protégé par séquestre et code PIN sur Djassa Online.
            </p>
          </div>
        </aside>

        {/* ===== COLONNE PRINCIPALE ===== */}
        <main className="order-1 min-w-0 lg:order-2">
          <div className="flex items-end justify-between gap-3">
            <div className="min-w-0">
              <h2 className="font-spacegrotesk text-[18px] font-extrabold text-djassa-black sm:text-[22px]">
                Nouveautés de la boutique<span className="text-djassa-red">.</span>
              </h2>
              <p className="mt-0.5 font-DM-Sans text-xs text-djassa-black/55">
                {formatNumberFR(totalArticles)} article{Number(totalArticles) !== 1 ? 's' : ''} en ligne
              </p>
            </div>
            <img src="/images/shoppers.webp" alt="" aria-hidden="true" className="art-warm pointer-events-none hidden h-16 w-auto shrink-0 select-none object-contain sm:block"  loading="lazy" decoding="async" />
          </div>

          {articles.length > 0 && (
            <div className="mt-3 flex gap-2 overflow-x-auto pb-1" role="group" aria-label="Filtrer les articles de la boutique">
              {TABS.map((t) => (
                <button
                  key={t.key}
                  type="button"
                  aria-pressed={tab === t.key}
                  onClick={() => selectTab(t.key)}
                  className={`${tab === t.key ? 'pill-active' : 'pill-idle'} shrink-0`}
                >
                  {t.label}
                </button>
              ))}
            </div>
          )}

          {articles.length === 0 ? (
            <div className="mt-3">
              <img src="/images/wire-basket.webp" alt="" aria-hidden="true" className="mx-auto h-40 w-auto object-contain opacity-70"  loading="lazy" decoding="async" />
              <EmptyState art="box" title="Aucun article disponible pour le moment" hint="Cette boutique n'a pas encore publié d'articles." />
            </div>
          ) : visibleArticles.length === 0 ? (
            <div className="mt-3">
              <EmptyState
                icon={ShoppingBag}
                title="Aucune promotion disponible"
                hint="Aucun article en promotion dans les articles chargés pour le moment."
                action={(
                  <button type="button" className="btn-red btn-sm" onClick={() => selectTab('tous')}>
                    Voir tous les articles
                  </button>
                )}
              />
            </div>
          ) : (
            <>
              <div className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
                {visibleArticles.map((a) => {
                  const image = a.image_principale ?? a.images?.[0];
                  const prixActuel = Number(a.prix_actuel ?? a.prix);
                  const isFav = favs.includes(a.id);
                  return (
                    <article key={a.id} className="group overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card transition hover:shadow-pop">
                      <div className="relative aspect-square overflow-hidden bg-djassa-cream">
                        <Link to={`/article/${a.id}`}>
                          {image ? (
                            <img src={image} alt={a.titre} loading="lazy" className="h-full w-full object-cover transition duration-500 group-hover:scale-[1.05]" />
                          ) : (
                            <div className="flex h-full w-full items-center justify-center font-spacegrotesk text-2xl font-extrabold text-djassa-black/15">Djassa</div>
                          )}
                        </Link>
                        <button
                          type="button"
                          onClick={() => toggleFav(a.id)}
                          aria-label={isFav ? 'Retirer des favoris' : 'Ajouter aux favoris'}
                          aria-pressed={isFav}
                          className="absolute right-2 top-2 flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] bg-white shadow-card transition hover:scale-105"
                        >
                          <Heart size={20} className={isFav ? 'fill-djassa-red text-djassa-red' : 'text-djassa-black'} />
                        </button>
                      </div>
                      <div className="p-2.5">
                        <Link to={`/article/${a.id}`} className="line-clamp-2 min-h-[2.2rem] font-spacegrotesk text-xs font-bold leading-snug text-djassa-black transition hover:text-djassa-red">
                          {a.titre}
                        </Link>
                        <p className="mt-1 font-spacegrotesk text-[14px] font-extrabold tabular-nums text-[#780000]">{formatFCFA(prixActuel)}</p>
                        <div className="mt-2 flex gap-1.5">
                          <Link to={`/article/${a.id}`} className="flex-1 rounded-[5px] bg-djassa-red px-2 py-2 text-center font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-[#9b0000]">
                            Voir
                          </Link>
                        </div>
                      </div>
                    </article>
                  );
                })}
              </div>
              {meta && (tab === 'tous' || tab === 'nouveautes') && page < meta.last_page && (
                <div className="mt-4 flex justify-center"><button className="btn-red btn-sm" onClick={() => setPage((p) => p + 1)}>Charger plus</button></div>
              )}
            </>
          )}
        </main>
      </div>
    </div>
  );
}
