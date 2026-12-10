import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { gsap } from 'gsap';
import {
  AlertTriangle, ArrowRight, ArrowUpRight, BadgeCheck, Boxes, Check, ChevronDown, ChevronRight, Crown,
  ExternalLink, ImagePlus, Minus, Package, Plus, PlusCircle, RefreshCw, ShieldCheck, Store,
} from 'lucide-react';
import { api } from '../../lib/api';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { ARTICLE_STATUS, CONDITION_LABELS, formatFCFA, isValidPhoneCI, toPhoneCI } from '../../lib/format';
import { PUBLISH_CATEGORIES } from '../../lib/categories';
import { DashboardSkeleton, EmptyState, Spinner } from '../../components/ui';
import { PageHead, Panel, ProductThumb, StatCard, TinyBadge } from './ui';

const EMPTY_CREATE = {
  nom_boutique: '',
  description: '',
  telephone: '',
  categorie: 'High-Tech',
  ville: 'Abidjan',
  adresse: '',
  accepte_troc: true,
};

function BoutiqueForm({ value, onChange, onSubmit, submitting, editing = false }) {
  const set = (key) => (e) => onChange({
    ...value,
    [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value,
  });

  const champ = 'min-h-[48px] w-full rounded-xl border-none bg-[#F0F0F0] px-4 py-3 font-DM-Sans text-sm text-djassa-black shadow-none outline-none transition placeholder:text-djassa-black/35 focus:ring-2 focus:ring-djassa-red/25';
  const labelCls = 'mb-2 block font-DM-Sans text-xs font-bold uppercase tracking-[0.08em] text-djassa-black/55';
  const ast = <span className="text-djassa-red" aria-hidden="true">*</span>;

  return (
    <form onSubmit={onSubmit} className="space-y-5">
      <div>
        <label htmlFor="nom_boutique" className={labelCls}>Nom de la boutique {ast}</label>
        <div className="relative">
          <span aria-hidden="true" className="absolute left-2.5 top-1/2 h-6 w-[3px] -translate-y-1/2 rounded-full bg-djassa-red" />
          <input id="nom_boutique" required minLength={3} maxLength={150} style={{ paddingLeft: 24 }} className={champ} placeholder="Nom de votre boutique" value={value.nom_boutique} onChange={set('nom_boutique')} />
        </div>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div>
          <label htmlFor="telephone" className={labelCls}>Téléphone professionnel {ast}</label>
          <div className="flex min-h-[48px] items-center rounded-xl bg-[#F0F0F0] transition focus-within:ring-2 focus-within:ring-djassa-red/25">
            <span className="flex shrink-0 items-center gap-1 pl-4 pr-2.5 font-DM-Sans text-sm font-semibold text-djassa-black">+225<ChevronDown size={16} className="text-djassa-black/50" aria-hidden="true" /></span>
            <span aria-hidden="true" className="h-6 w-px shrink-0 bg-djassa-black/10" />
            <input id="telephone" required className="min-w-0 flex-1 bg-transparent px-3 py-3 font-DM-Sans text-sm text-djassa-black outline-none placeholder:text-djassa-black/35" placeholder="Votre numéro professionnel" value={value.telephone} onChange={set('telephone')} />
          </div>
        </div>
        <div>
          <label htmlFor="ville" className={labelCls}>Ville</label>
          <input id="ville" className={champ} placeholder="Votre ville" value={value.ville} onChange={set('ville')} />
        </div>
      </div>
      <div>
        <span className={labelCls}>Catégorie principale {ast}</span>
        <div className="flex flex-wrap gap-2">
          {PUBLISH_CATEGORIES.map(({ key, label }) => (
            <button
              key={key}
              type="button"
              aria-pressed={value.categorie === key}
              onClick={() => onChange({ ...value, categorie: key })}
              className={`inline-flex min-h-[44px] items-center rounded-full px-4 py-2 font-DM-Sans text-sm font-semibold transition ${
                value.categorie === key
                  ? 'bg-djassa-red text-white'
                  : 'bg-[#F0F0F0] text-djassa-black/75 hover:bg-[#EFEFEF] hover:text-djassa-black'
              }`}
            >
              {label}
            </button>
          ))}
        </div>
      </div>
      <div>
        <label htmlFor="adresse" className={labelCls}>Adresse / quartier</label>
        <input id="adresse" className={champ} placeholder="Votre adresse ou quartier" value={value.adresse} onChange={set('adresse')} />
      </div>
      <div>
        <label htmlFor="description" className={labelCls}>Description</label>
        <textarea id="description" rows={3} maxLength={2000} className={`${champ} min-h-[96px] resize-y`} placeholder="Décrivez votre boutique, vos produits et services…" value={value.description} onChange={set('description')} />
      </div>
      <label className="flex min-h-[44px] cursor-pointer items-center justify-between gap-3 rounded-xl bg-[#F6F6F6] p-4">
        <span>
          <span className="block font-DM-Sans text-sm font-bold text-djassa-black">Accepter les trocs</span>
          <span className="mt-0.5 block font-DM-Sans text-xs leading-relaxed text-djassa-black/50">Les particuliers pourront vous proposer un échange.</span>
        </span>
        <input type="checkbox" className="h-5 w-5 shrink-0 accent-[#780000]" checked={value.accepte_troc} onChange={set('accepte_troc')} />
      </label>
      <button
        type="submit"
        disabled={submitting}
        className="inline-flex min-h-[48px] w-full items-center justify-center gap-2 rounded-xl bg-djassa-red font-DM-Sans text-sm font-bold text-white shadow-pop transition hover:bg-djassa-red-dark active:scale-[0.99] disabled:opacity-50"
      >
        {submitting ? <Spinner size={16} className="" /> : editing ? <><Check size={16} /> Enregistrer les modifications</> : <><Store size={16} /> Créer ma boutique <ArrowRight size={16} /></>}
      </button>
    </form>
  );
}

export default function MaBoutique() {
  const { user, isAdmin, refreshMe } = useAuth();
  const toast = useToast();
  const queryClient = useQueryClient();
  const root = useRef(null);
  const location = useLocation();
  const isInfos = location.pathname.endsWith('/infos');
  const [createForm, setCreateForm] = useState(EMPTY_CREATE);
  const [editForm, setEditForm] = useState(null);
  const [productFilter, setProductFilter] = useState('neuf');
  const banniereInputRef = useRef(null);
  const [banniereError, setBanniereError] = useState('');

  const { data, isLoading, isError } = useQuery({
    queryKey: ['boutique', 'dashboard'],
    queryFn: async () => (await api.get('/boutiques/me/dashboard')).data,
    retry: false,
  });

  const boutique = data?.boutique ?? null;
  const noBoutique = isError || (data && !boutique);

  const { data: productsData, isLoading: loadingProducts } = useQuery({
    queryKey: ['products', 'mine', 'stock'],
    queryFn: async () => (await api.get('/products/mine')).data,
    enabled: Boolean(boutique),
  });

  useEffect(() => {
    if (!boutique) return;
    setEditForm({
      nom_boutique: boutique.nom_boutique ?? '',
      description: boutique.description ?? '',
      telephone: boutique.telephone ?? '',
      categorie: boutique.categorie ?? 'High-Tech',
      ville: boutique.ville ?? 'Abidjan',
      adresse: boutique.adresse ?? '',
      accepte_troc: Boolean(boutique.accepte_troc),
    });
  }, [boutique]);

  const createBoutique = useMutation({
    mutationFn: async (payload) => (await api.post('/boutiques', payload)).data,
    onSuccess: async () => {
      toast.success('Boutique créée ! Publiez vos premiers articles neufs.');
      await refreshMe();
      queryClient.invalidateQueries({ queryKey: ['boutique', 'dashboard'] });
      setCreateForm(EMPTY_CREATE);
      window.scrollTo({ top: 0, behavior: 'smooth' });
    },
    onError: (err) => toast.error(err.response?.data?.message ?? 'Impossible de créer la boutique.'),
  });

  const updateBoutique = useMutation({
    mutationFn: async (payload) => (await api.put(`/boutiques/${boutique.id}`, payload)).data,
    onSuccess: async () => {
      toast.success('Boutique mise à jour.');
      await refreshMe();
      queryClient.invalidateQueries({ queryKey: ['boutique', 'dashboard'] });
    },
    onError: (err) => toast.error(err.response?.data?.message ?? 'Impossible de mettre à jour la boutique.'),
  });

  const uploadBanniere = useMutation({
    mutationFn: async (file) => {
      if (!boutique?.id) throw new Error('Boutique introuvable.');
      const formData = new FormData();
      formData.append('banniere', file);
      return (await api.post(`/boutiques/${boutique.id}/banniere`, formData)).data;
    },
    onSuccess: async () => {
      setBanniereError('');
      toast.success('Photo de couverture mise à jour.');
      await queryClient.invalidateQueries({ queryKey: ['boutique', 'dashboard'] });
      await queryClient.invalidateQueries({ queryKey: ['boutique'] });
    },
    onError: (err) => {
      setBanniereError(err.response?.data?.message ?? 'Impossible de téléverser la couverture.');
    },
  });

  const updateProduct = useMutation({
    mutationFn: async ({ id, payload }) => (await api.put(`/products/${id}`, payload)).data,
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['products', 'mine', 'stock'] });
      queryClient.invalidateQueries({ queryKey: ['boutique', 'dashboard'] });
    },
    onError: (err) => toast.error(err.response?.data?.message ?? 'Mise à jour impossible.'),
  });

  useLayoutEffect(() => {
    if (isLoading || noBoutique || !root.current) return undefined;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return undefined;
    const targets = root.current.querySelectorAll('.boutique-reveal');
    if (!targets.length) return undefined;
    const ctx = gsap.context(() => {
      gsap.from(targets, { y: 20, opacity: 0, duration: 0.6, stagger: 0.08, ease: 'power3.out' });
    }, root);
    return () => ctx.revert();
  }, [isLoading, noBoutique, location.pathname]);

  if (isLoading) {
    return <DashboardSkeleton />;
  }

  if (noBoutique) {
    if (isAdmin) {
      return (
        <div className="space-y-5">
          <PageHead eyebrow="Ma boutique" title="Boutique & stocks neufs" subtitle="La création de boutique est réservée aux comptes vendeur_pro. Ce compte est en mode supervision." />
          <div className="rounded-[5px] bg-amber-50 p-5 text-[12px] text-amber-900">
            Utilisez un compte <strong>vendeur_pro</strong> pour gérer une boutique et ses stocks.
          </div>
        </div>
      );
    }

    return (
      <div ref={root} className="space-y-6 lg:space-y-8">
        <div className="boutique-reveal">
          <p className="font-DM-Sans text-xs font-bold uppercase tracking-[0.18em] text-djassa-red">Étape prioritaire · Offre Pro active</p>
          <h1 className="mt-2 font-display text-4xl font-bold leading-[1.05] tracking-[-0.03em] text-djassa-black lg:text-[44px]">Créons votre boutique</h1>
          <p className="mt-3 max-w-2xl font-DM-Sans text-base leading-relaxed text-djassa-black/55">Quelques informations suffisent pour ouvrir votre vitrine officielle. Le badge Vendeur Vérifié sera ajouté après validation KYC.</p>
        </div>

        <div className="boutique-reveal grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
          <section className="rounded-[20px] border border-[rgba(18,18,18,0.08)] bg-white p-5 shadow-card sm:p-8">
            <h2 className="font-display text-xl font-bold tracking-tight text-djassa-black">Informations de la boutique</h2>
            <p className="mt-1 font-DM-Sans text-sm text-djassa-black/50">Les champs marqués <span className="text-djassa-red">*</span> sont obligatoires</p>
            <div className="mt-6">
            <BoutiqueForm
              value={createForm}
              onChange={setCreateForm}
              onSubmit={(e) => { e.preventDefault(); if (!isValidPhoneCI(createForm.telephone)) { toast.error('Numéro invalide : 10 chiffres après +225, commençant par 0.'); return; } createBoutique.mutate({ ...createForm, telephone: toPhoneCI(createForm.telephone) }); }}
              submitting={createBoutique.isPending}
            />
            </div>
          </section>

          <div className="boutique-reveal space-y-4">
            <div className="overflow-hidden rounded-[20px] border border-[rgba(18,18,18,0.08)] bg-white shadow-card">
              <div aria-hidden="true" className="h-11 bg-djassa-red" />
              <div className="p-5 sm:p-6">
                <p className="font-display text-lg font-bold tracking-tight text-djassa-black">Votre offre Pro est active</p>
                <p className="mt-2 font-DM-Sans text-sm leading-relaxed text-djassa-black/60">
                  Dès la boutique créée, vous pourrez publier des articles neufs, gérer les stocks et éditer vos factures PDF.
                </p>
                <p className="mt-4 inline-flex min-h-[44px] items-center rounded-full bg-djassa-red px-4 py-2 font-DM-Sans text-sm font-bold text-white">
                  {user?.abonnement_actif_jusqu_au
                    ? <>Active jusqu’au {new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(user.abonnement_actif_jusqu_au))}</>
                    : 'Offre Pro active'}
                </p>
              </div>
            </div>
            <div className="rounded-[20px] bg-[#F6F6F6] p-5 sm:p-6">
              <p className="font-display text-base font-bold tracking-tight text-djassa-black">Ce que vous allez débloquer</p>
              <ul className="mt-4 space-y-3.5 font-DM-Sans text-sm leading-relaxed text-djassa-black/75">
                {['Vitrine publique avec nom, logo et description', 'Publication d’articles neufs avec stock', 'Badge Vendeur Vérifié après KYC', 'Factures et reçus PDF professionnels'].map((item) => (
                  <li key={item} className="flex items-start gap-2.5">
                    <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2 border-djassa-red text-djassa-red"><Check size={16} strokeWidth={3} /></span>
                    {item}
                  </li>
                ))}
              </ul>
            </div>
          </div>
        </div>
      </div>
    );
  }

  const stats = data.stats ?? {};
  const products = productsData?.data ?? [];
  const visibleProducts = products.filter((p) => (
    productFilter === 'neuf'
      ? p.condition === 'neuf'
      : p.condition !== 'neuf'
  ));

  return (
    <div ref={root} className="space-y-5">
      <div className="boutique-reveal">
        <PageHead
          eyebrow={isInfos ? 'Informations boutique' : 'Ma boutique & stocks neufs'}
          title={isInfos ? 'Modifier ma boutique' : boutique.nom_boutique}
          subtitle={isInfos
            ? 'Les changements sont visibles immédiatement sur votre vitrine.'
            : 'Gérez vos quantités et gardez vos annonces à jour.'}
          action={
            <div className="flex flex-wrap gap-2">
              {!isInfos && (
                <Link to="/publier" className="inline-flex items-center gap-2 rounded-[5px] bg-djassa-red border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] min-h-[44px] px-4 py-2.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white shadow-pop transition hover:bg-djassa-red-dark active:scale-95">
                  <PlusCircle size={16} /> Ajouter un article neuf
                </Link>
              )}
              {boutique.slug && (
                <Link to={`/boutique/${boutique.slug}`} className="inline-flex items-center gap-2 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card min-h-[44px] px-4 py-2.5 font-spacegrotesk text-xs font-extrabold text-djassa-black/65 transition hover:text-djassa-red">
                  <ExternalLink size={16} /> Voir ma vitrine
                </Link>
              )}
            </div>
          }
        />
      </div>

      {/* Statut vérification */}
      <div className={`boutique-reveal flex flex-wrap items-center gap-3 rounded-[5px]  px-4 py-3 ${
        boutique.verifie
          ? 'bg-emerald-50 text-emerald-800 shadow-card'
          : 'border-amber-300/60 bg-amber-50 text-amber-900'
      }`}>
        <span className={`flex h-9 w-9 items-center justify-center rounded-[5px] ${boutique.verifie ? 'bg-emerald-100' : 'bg-amber-100'}`}>
          {boutique.verifie ? <BadgeCheck size={18} /> : <ShieldCheck size={18} />}
        </span>
        <div className="min-w-0 flex-1">
          <p className="font-spacegrotesk text-[12px] font-extrabold">
            {boutique.verifie ? 'Vendeur Vérifié' : 'Vérification KYC en attente'}
          </p>
          <p className="mt-0.5 text-xs text-djassa-black/60">
            {boutique.verifie
              ? 'Votre badge de confiance est visible sur votre vitrine et vos annonces.'
              : 'Notre équipe valide votre dossier. Le badge apparaîtra automatiquement après vérification.'}
          </p>
        </div>
        <TinyBadge tone={boutique.verifie ? 'green' : 'amber'}>
          {boutique.verifie ? 'Vérifiée' : 'En attente'}
        </TinyBadge>
      </div>

      {/* KPI rapides — uniquement dans l'onglet stocks */}
      {!isInfos && (
        <div className="boutique-reveal grid grid-cols-2 gap-3 lg:grid-cols-4">
          <StatCard icon={Package} label="Articles en ligne" value={stats.articles_en_ligne ?? 0} hint="Tous rayons confondus" />
          <StatCard icon={Boxes} label="Stocks neufs" value={products.filter((p) => p.condition === 'neuf').length} hint="Annonces actives" />
          <StatCard icon={Crown} label="Note boutique" value={`${Number(stats.note_moyenne ?? 0).toFixed(1)}/5`} hint={`${stats.nombre_avis ?? 0} avis`} tone="dark" />
          <StatCard icon={ArrowUpRight} label="Ventes" value={stats.ventes_total ?? 0} hint="Depuis l’ouverture" />
        </div>
      )}

      {/* Formulaire d'édition + aperçu — onglet « Informations boutique » */}
      {isInfos && (
      <div className="boutique-reveal grid gap-4 lg:grid-cols-[minmax(0,1fr)_300px]">
        <Panel title="Modifier ma boutique" hint="Les changements sont visibles immédiatement sur votre vitrine">
          {editForm && (
            <BoutiqueForm
              value={editForm}
              onChange={setEditForm}
              onSubmit={(e) => { e.preventDefault(); if (!isValidPhoneCI(editForm.telephone)) { toast.error('Numéro invalide : 10 chiffres après +225, commençant par 0.'); return; } updateBoutique.mutate({ ...editForm, telephone: toPhoneCI(editForm.telephone) }); }}
              submitting={updateBoutique.isPending}
              editing
            />
          )}
        </Panel>

        <div className="space-y-3">
          <div className="rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card p-5">
            <p className="font-spacegrotesk text-[12px] font-extrabold">Photo de couverture</p>
            <p className="mt-1 font-DM-Sans text-xs leading-relaxed text-djassa-black/55">Image de vitrine affichée en haut de votre boutique publique.</p>
            <div className="mt-3">
              {boutique.banniere ? (
                <img src={boutique.banniere} alt="" className="h-40 w-full rounded-[5px] object-cover" loading="lazy" decoding="async" />
              ) : (
                <div className="flex h-40 items-center justify-center rounded-[5px] bg-[#EFEFEF] px-4 text-center">
                  <p className="font-DM-Sans text-sm text-djassa-black/60">Aucune couverture — ajoutez une image de vitrine</p>
                </div>
              )}
            </div>
            <input
              ref={banniereInputRef}
              type="file"
              accept="image/*"
              className="hidden"
              aria-label="Choisir une photo de couverture"
              onChange={(e) => {
                const file = e.target.files?.[0];
                e.target.value = '';
                if (!file) return;
                setBanniereError('');
                uploadBanniere.mutate(file);
              }}
            />
            <button
              type="button"
              onClick={() => banniereInputRef.current?.click()}
              disabled={uploadBanniere.isPending}
              className="mt-3 inline-flex min-h-[44px] w-full items-center justify-center gap-2 rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-djassa-red-dark disabled:opacity-60"
            >
              {uploadBanniere.isPending
                ? <><Spinner size={16} /> Envoi en cours…</>
                : <><ImagePlus size={20} aria-hidden="true" /> {boutique.banniere ? 'Changer la couverture' : 'Ajouter une couverture'}</>}
            </button>
            {banniereError && (
              <p role="alert" className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-amber-50 px-3 py-2.5 font-DM-Sans text-xs font-semibold text-amber-900">
                <AlertTriangle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
                <span>{banniereError}</span>
              </p>
            )}
          </div>
          <div className="relative overflow-hidden rounded-[5px] bg-djassa-black border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] p-5 text-white">
            <Store size={20} className="relative text-djassa-red" />
            <p className="relative mt-3 truncate font-spacegrotesk text-[15px] font-extrabold">{boutique.nom_boutique}</p>
            <p className="relative mt-1 text-xs text-white/45">{boutique.categorie ?? 'Boutique Pro'} · {boutique.ville ?? 'Abidjan'}</p>
            {boutique.description && <p className="relative mt-2 line-clamp-3 text-xs leading-relaxed text-white/60">{boutique.description}</p>}
            <div className="relative mt-3 flex flex-wrap gap-2 text-xs font-bold text-white/50">
              <span className="rounded-[5px] bg-white/10 px-2.5 py-1">{boutique.telephone}</span>
              {boutique.accepte_troc && <span className="rounded-[5px] bg-djassa-red px-2.5 py-1 text-white">Troc accepté</span>}
            </div>
          </div>
          <div className="rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card p-5">
            <p className="font-spacegrotesk text-[12px] font-extrabold">Adresse de la vitrine</p>
            <p className="mt-1 break-all font-DM-Sans text-xs text-djassa-black/50">/boutique/{boutique.slug}</p>
            <Link to={`/boutique/${boutique.slug}`} className="mt-3 inline-flex min-h-[44px] items-center gap-1.5 font-spacegrotesk text-xs font-extrabold text-djassa-red hover:underline">
              Ouvrir la vitrine <ChevronRight size={16} />
            </Link>
          </div>
        </div>
      </div>
      )}

      {/* Stocks — onglet « Ma boutique & stocks neufs » */}
      {!isInfos && (
      <Panel
        title="Mes articles & stocks"
        hint="Ajustez les quantités et l’état de publication en un clic"
        action={
          <div className="flex rounded-[5px] bg-djassa-cloud p-1">
            {[['neuf', 'Stocks neufs'], ['occasion', 'Occasion & troc']].map(([key, label]) => (
              <button
                key={key}
                type="button"
                onClick={() => setProductFilter(key)}
                className={`min-h-[44px] rounded-[5px] px-3 py-1.5 font-spacegrotesk text-xs font-extrabold transition ${
                  productFilter === key ? 'bg-djassa-black text-white' : 'text-djassa-black/50 hover:text-djassa-black'
                }`}
              >
                {label}
              </button>
            ))}
          </div>
        }
      >
        {loadingProducts ? (
          <div className="space-y-3 py-4" aria-busy="true"><span className="sr-only">Chargement…</span><div className="flex items-center gap-3"><div className="skeleton h-12 w-12 shrink-0" /><div className="flex-1 space-y-2"><div className="skeleton h-4 w-2/5" /><div className="skeleton h-3 w-3/5" /></div></div><div className="flex items-center gap-3"><div className="skeleton h-12 w-12 shrink-0" /><div className="flex-1 space-y-2"><div className="skeleton h-4 w-1/3" /><div className="skeleton h-3 w-1/2" /></div></div></div>
        ) : visibleProducts.length === 0 ? (
          <EmptyState
            icon={Store}
            title={productFilter === 'neuf' ? 'Aucun article neuf en stock' : 'Aucun article d’occasion'}
            hint={productFilter === 'neuf' ? 'Publiez un article neuf avec une quantité en stock pour alimenter votre boutique.' : 'Vous pouvez aussi publier des articles d’occasion et trocables.'}
            action={<Link to="/publier" className="btn-red btn-sm"><PlusCircle size={16} /> Publier un article</Link>}
          />
        ) : (
          <div className="divide-y divide-djassa-gray/20">
            {visibleProducts.map((article) => {
              const status = ARTICLE_STATUS[article.statut] ?? ARTICLE_STATUS.published;
              const stock = Number(article.stock ?? 0);
              const canChangeStock = article.condition === 'neuf';
              return (
                <div key={article.id} className="flex flex-wrap items-center gap-3 py-3 first:pt-0 last:pb-0">
                  <ProductThumb article={article} />
                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-1.5">
                      <p className="truncate font-spacegrotesk text-[12px] font-extrabold">{article.titre}</p>
                      <span className={`rounded-[5px] px-2 py-0.5 text-xs font-extrabold uppercase tracking-wide ${status.cls}`}>{status.label}</span>
                    </div>
                    <p className="mt-0.5 text-xs text-djassa-black/45">
                      {formatFCFA(article.prix)} · {CONDITION_LABELS[article.condition] ?? article.condition}
                      {article.vente_flash && <span className="ml-1 font-bold text-djassa-red">· Flash</span>}
                    </p>
                  </div>
                  {canChangeStock && (
                    <div className="flex items-center gap-1 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card p-1">
                      <button
                        type="button"
                        onClick={() => updateProduct.mutate({ id: article.id, payload: { stock: Math.max(0, stock - 1) } })}
                        disabled={stock <= 0 || updateProduct.isPending}
                        className="flex h-11 w-11 items-center justify-center rounded-[5px] text-djassa-black/60 transition hover:bg-djassa-cloud disabled:opacity-30"
                        aria-label="Diminuer le stock"
                      >
                        <Minus size={16} />
                      </button>
                      <span className="w-8 text-center font-spacegrotesk text-xs font-extrabold">{stock}</span>
                      <button
                        type="button"
                        onClick={() => updateProduct.mutate({ id: article.id, payload: { stock: stock + 1 } })}
                        disabled={updateProduct.isPending}
                        className="flex h-11 w-11 items-center justify-center rounded-[5px] text-djassa-black/60 transition hover:bg-djassa-cloud disabled:opacity-30"
                        aria-label="Augmenter le stock"
                      >
                        <Plus size={16} />
                      </button>
                    </div>
                  )}
                  <button
                    type="button"
                    onClick={() => updateProduct.mutate({
                      id: article.id,
                      payload: { statut: article.statut === 'published' ? 'archived' : 'published' },
                    })}
                    disabled={updateProduct.isPending}
                    className="inline-flex items-center gap-1 rounded-[5px] min-h-[44px] px-2.5 py-1.5 font-spacegrotesk text-xs font-extrabold text-djassa-black/55 transition hover:text-djassa-red disabled:opacity-40"
                  >
                    <RefreshCw size={20} /> {article.statut === 'published' ? 'Archiver' : 'Republier'}
                  </button>
                  <Link to={`/article/${article.id}`} className="inline-flex min-h-[44px] items-center gap-1 rounded-[5px] px-2 py-1.5 font-spacegrotesk text-xs font-extrabold text-djassa-red hover:underline">
                    Voir <ArrowRight size={20} />
                  </Link>
                </div>
              );
            })}
          </div>
        )}
      </Panel>
      )}
    </div>
  );
}
