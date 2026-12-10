import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, Check, ChevronLeft, Clock, FileText, Plus, Truck, Upload, X,
} from 'lucide-react';
import { api } from '../../lib/api';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { isValidPhoneCI, toPhoneCI } from '../../lib/format';
import { COMMUNES } from '../../lib/communes';
import { EmptyState } from '../../components/ui';
import { useSubmitLock } from '../../hooks/useSubmitLock';

const VEHICULES = [
  { key: 'moto', label: 'Moto' },
  { key: 'voiture', label: 'Voiture' },
  { key: 'velo', label: 'Vélo' },
  { key: 'a_pied', label: 'À pied' },
];

const PIECE_ACCEPT = 'image/jpeg,image/png,application/pdf';
const PHOTO_ACCEPT = 'image/jpeg,image/png';
const MAX_SIZE = 5 * 1024 * 1024;
const EMPTY_DOCS = { piece_recto: null, piece_verso: null, photo: null };

function formatTaille(bytes) {
  const mo = bytes / (1024 * 1024);
  return mo >= 1 ? `${mo.toFixed(1)} Mo` : `${Math.max(1, Math.round(bytes / 1024))} Ko`;
}

/** Zone de dépôt d'un document KYC : input file caché, aperçu image ou nom du PDF. */
function DocField({ id, label, hint, accept, doc, onSelect, onRemove }) {
  return (
    <div className="mt-2">
      <input
        id={id}
        type="file"
        accept={accept}
        className="peer sr-only"
        onChange={(e) => { onSelect(e.target.files?.[0] ?? null); e.target.value = ''; }}
      />
      {doc ? (
        <div className="flex flex-wrap items-center gap-3 rounded-[5px] bg-white p-3 shadow-card">
          {doc.url ? (
            <img src={doc.url} alt="" className="h-14 w-14 rounded-[5px] object-cover" loading="lazy" decoding="async" />
          ) : (
            <span className="flex h-14 w-14 shrink-0 items-center justify-center rounded-[5px] bg-djassa-cloud text-djassa-red">
              <FileText size={24} />
            </span>
          )}
          <div className="min-w-0 flex-1">
            <p className="truncate font-spacegrotesk text-xs font-extrabold" title={doc.file.name}>{doc.file.name}</p>
            <p className="text-xs text-djassa-black/50">{label} · {formatTaille(doc.file.size)}</p>
          </div>
          <div className="flex items-center gap-1.5">
            <label htmlFor={id} className="inline-flex min-h-[44px] cursor-pointer items-center rounded-[5px] px-3 font-spacegrotesk text-xs font-extrabold text-djassa-red transition hover:bg-djassa-red/10">
              Remplacer
            </label>
            <button
              type="button"
              onClick={onRemove}
              aria-label={`Retirer ${label}`}
              className="inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-[5px] text-djassa-black/50 transition hover:bg-djassa-red/10 hover:text-djassa-red"
            >
              <X size={20} />
            </button>
          </div>
        </div>
      ) : (
        <label
          htmlFor={id}
          className="flex min-h-[96px] cursor-pointer flex-col items-center justify-center gap-1.5 rounded-[5px] bg-djassa-cloud px-4 py-4 text-center transition hover:bg-djassa-cloud/70 peer-focus-visible:ring-2 peer-focus-visible:ring-djassa-red/40"
        >
          <Upload size={24} className="text-djassa-black" />
          <span className="font-spacegrotesk text-xs font-extrabold">{label}</span>
          <span className="text-xs text-djassa-black/50">{hint}</span>
          <span className="text-xs text-djassa-black/40">
            JPG, PNG{accept.includes('pdf') ? ' ou PDF' : ''} · 5 Mo max
          </span>
        </label>
      )}
    </div>
  );
}

/** Carte d'état de la candidature (textes repris de l'écran mobile). */
function StateCard({ icon: Icon, tone = 'neutral', title, children }) {
  const tones = {
    success: 'bg-emerald-50 text-emerald-700',
    warning: 'bg-djassa-red/10 text-djassa-red',
    neutral: 'bg-djassa-cloud text-djassa-black',
  };
  return (
    <section className="mt-5 rounded-[5px] bg-white p-4 shadow-card sm:p-5">
      <div className="flex items-start gap-3">
        <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-[5px] ${tones[tone] ?? tones.neutral}`}>
          <Icon size={20} />
        </span>
        <div className="min-w-0 flex-1">
          <h2 className="font-spacegrotesk text-[15px] font-extrabold">{title}</h2>
          <div className="mt-1 text-[13px] leading-relaxed text-djassa-black/55">{children}</div>
        </div>
      </div>
    </section>
  );
}

/** Candidature livreur KYC sur le web : consultation de l'état + dépôt multipart. */
export default function DevenirLivreur() {
  const { dashboardPath, user: authUser } = useAuth();
  const toast = useToast();
  const queryClient = useQueryClient();
  const { run: runSubmit, pending } = useSubmitLock();

  const [formOverride, setFormOverride] = useState(null);
  const [zone, setZone] = useState('');
  const [communeResidence, setCommuneResidence] = useState('');
  const [zones, setZones] = useState([]);
  const [zoneLibre, setZoneLibre] = useState('');
  const [vehicule, setVehicule] = useState('moto');
  const [immatriculation, setImmatriculation] = useState('');
  const [telephone, setTelephone] = useState('');
  const [docs, setDocs] = useState(EMPTY_DOCS);

  const docsRef = useRef(docs);
  useEffect(() => { docsRef.current = docs; }, [docs]);
  useEffect(() => () => {
    Object.values(docsRef.current).forEach((doc) => { if (doc?.url) URL.revokeObjectURL(doc.url); });
  }, []);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['livreur', 'candidature'],
    queryFn: async () => {
      try {
        return (await api.get('/livreur/candidature')).data;
      } catch (error) {
        if (error.response?.status === 404) return { data: null };
        throw error;
      }
    },
    retry: false,
    staleTime: 30_000,
  });

  const candidature = data?.data ?? null;
  const statut = candidature?.statut ?? null;
  const motifRefus = candidature?.motif_refus ?? candidature?.motif_rejet ?? null;
  const candidatureId = candidature?.id ?? null;

  // --- Dashboard livreur (branche approuvée) : mêmes endpoints que le mobile ---
  const formatFCFA = (n) => `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(Number(n) || 0)} FCFA`;
  const MISSION_LABELS = { proposee: 'À traiter', acceptee: 'Acceptée', en_cours: 'En cours', livree: 'Livrée', refusee: 'Refusée', annulee: 'Annulée', echec: 'Échec' };
  const fmtDate = (v) => (v ? new Date(v).toLocaleDateString('fr-FR') : '—');

  const profilQuery = useQuery({ queryKey: ['livreur', 'profil'], queryFn: async () => (await api.get('/auth/me')).data, enabled: statut === 'approved', retry: false });
  const aboQuery = useQuery({ queryKey: ['livreur', 'abonnement'], queryFn: async () => (await api.get('/abonnements/me')).data, enabled: statut === 'approved', retry: false });
  const missionsQuery = useQuery({ queryKey: ['livreur', 'missions'], queryFn: async () => (await api.get('/livreur/missions')).data, enabled: statut === 'approved', retry: false });
  const tarifsQuery = useQuery({ queryKey: ['livreur', 'tarifs'], queryFn: async () => (await api.get('/livreur/tarifs')).data, enabled: statut === 'approved', retry: false });

  const profil = profilQuery.data?.data ?? authUser ?? null;
  const abo = aboQuery.data?.data ?? aboQuery.data ?? null;
  const hasActivePlan = Boolean(abo?.has_active_livreur_plan);
  const missions = missionsQuery.data?.data ?? [];
  const tarifs = tarifsQuery.data?.data ?? [];
  const fonds = Number(profil?.solde_portefeuille ?? authUser?.solde_portefeuille ?? 0);

  const stats = {
    total: missions.length,
    aTraiter: missions.filter((m) => m.statut === 'proposee').length,
    enCours: missions.filter((m) => m.statut === 'acceptee' || m.statut === 'en_cours').length,
    echecs: missions.filter((m) => m.statut === 'echec').length,
    livrees: missions.filter((m) => m.statut === 'livree').length,
  };
  const denomReussite = stats.livrees + stats.echecs + missions.filter((m) => m.statut === 'refusee').length + missions.filter((m) => m.statut === 'annulee').length;
  const tauxReussite = denomReussite > 0 ? Math.round((stats.livrees / denomReussite) * 100) : 0;
  const historique = missions.filter((m) => ['livree', 'echec', 'refusee', 'annulee'].includes(m.statut)).sort((a, b) => new Date(b.created_at) - new Date(a.created_at));
  const montantsTarifs = tarifs.map((t) => Number(t.montant_fcfa)).filter((n) => Number.isFinite(n) && n > 0);
  const zonesCandidature = Array.isArray(candidature?.zones_couvertes) ? candidature.zones_couvertes : [];
  const communesTarifs = [...new Set([...zonesCandidature, ...tarifs.map((t) => t.commune).filter(Boolean)])];
  const livreurNom = profil?.nom ?? authUser?.nom ?? '';
  const livreurInitiales = livreurNom.trim() ? livreurNom.trim().split(/\s+/).slice(0, 2).map((p) => p[0].toUpperCase()).join('') : '?';
  const missionsActives = missions.filter((m) => ['proposee', 'acceptee', 'en_cours', 'echec'].includes(m.statut));
  const annuleesEchouees = historique.filter((m) => m.statut !== 'livree');
  const accepteesOuPlus = missions.filter((m) => ['acceptee', 'en_cours', 'livree', 'echec'].includes(m.statut)).length;
  const tauxAcceptation = stats.total > 0 ? Math.round((accepteesOuPlus / stats.total) * 100) : 0;
  const debutJour = new Date();
  debutJour.setHours(0, 0, 0, 0);
  const livreesAujourdhui = missions.filter((m) => m.statut === 'livree' && new Date(m.updated_at ?? m.created_at) >= debutJour).length;

  const [amounts, setAmounts] = useState({});
  const [confirmLivreeId, setConfirmLivreeId] = useState(null);
  useEffect(() => {
    if (tarifs.length) {
      const init = {};
      tarifs.forEach((t) => { init[t.commune] = String(Math.round(Number(t.montant_fcfa) || 0)); });
      setAmounts(init);
    }
  }, [tarifs]);

  const missionMutation = useMutation({
    mutationFn: async ({ id, action }) => (await api.post(`/livreur/missions/${id}/${action}`, {})).data,
    onSuccess: (_d, vars) => {
      queryClient.invalidateQueries({ queryKey: ['livreur', 'missions'] });
      setConfirmLivreeId(null);
      toast.success(vars.action === 'livree' ? 'Mission marquée livrée. Le vendeur doit maintenant saisir le code PIN.' : 'Mission mise à jour.');
    },
    onError: (e) => toast.error(e?.response?.data?.message ?? 'Action impossible pour le moment.'),
  });

  const tarifsMutation = useMutation({
    mutationFn: async () => {
      const lignes = communesTarifs.map((commune) => ({ commune, montant: Number(String(amounts[commune] ?? '').replace(/\s/g, '')) })).filter((l) => l.montant > 0);
      return (await api.put('/livreur/tarifs', { tarifs: lignes.map((l) => ({ commune: l.commune, montant_fcfa: l.montant })) })).data;
    },
    onSuccess: () => { queryClient.invalidateQueries({ queryKey: ['livreur', 'tarifs'] }); toast.success('Tarifs enregistrés.'); },
    onError: (e) => toast.error(e?.response?.data?.message ?? 'Action impossible pour le moment.'),
  });

  const missionButtons = (m) => {
    const busy = missionMutation.isPending;
    const act = (action) => missionMutation.mutate({ id: m.id, action });
    if (m.statut === 'proposee') return (<div className="mt-2 flex flex-wrap gap-2"><button type="button" className="btn-red btn-sm min-h-[44px]" disabled={busy} onClick={() => act('accept')}>Accepter</button><button type="button" className="btn-outline btn-sm min-h-[44px]" disabled={busy} onClick={() => act('refuse')}>Refuser</button></div>);
    if (m.statut === 'acceptee') return (<div className="mt-2 flex flex-wrap gap-2"><button type="button" className="btn-red btn-sm min-h-[44px]" disabled={busy} onClick={() => act('start')}>Démarrer</button></div>);
    if (m.statut === 'en_cours') {
      if (confirmLivreeId === m.id) return (<div className="mt-2 rounded-[5px] bg-djassa-surface-1 p-3"><p>Colis remis à l’acheteur ? Le vendeur saisira ensuite le code PIN.</p><div className="mt-2 flex flex-wrap gap-2"><button type="button" className="btn-red btn-sm min-h-[44px]" disabled={busy} onClick={() => act('livree')}>Confirmer la livraison</button><button type="button" className="btn-outline btn-sm min-h-[44px]" disabled={busy} onClick={() => setConfirmLivreeId(null)}>Annuler</button></div></div>);
      return (<div className="mt-2 flex flex-wrap gap-2"><button type="button" className="btn-red btn-sm min-h-[44px]" disabled={busy} onClick={() => setConfirmLivreeId(m.id)}>Marquer comme livrée</button><button type="button" className="btn-outline btn-sm min-h-[44px]" disabled={busy} onClick={() => act('echec')}>Signaler un échec</button></div>);
    }
    if (m.statut === 'echec') return (<div className="mt-2 flex flex-wrap gap-2"><button type="button" className="btn-red btn-sm min-h-[44px]" disabled={busy} onClick={() => act('reprise')}>Reprendre</button></div>);
    return null;
  };

  // Ouverture automatique : aucune candidature ou candidature refusée ; override manuel
  // pour « Compléter mes documents » (pending) et après un envoi réussi.
  const showForm = formOverride ?? (!candidatureId || statut === 'rejected');

  const motorise = vehicule === 'moto' || vehicule === 'voiture';

  const toggleZone = (commune) => {
    if (zones.includes(commune)) {
      setZones(zones.filter((z) => z !== commune));
      return;
    }
    if (zones.length >= 20) {
      toast.error('20 zones desservies au maximum.');
      return;
    }
    setZones([...zones, commune]);
  };

  const addZoneLibre = () => {
    const value = zoneLibre.trim();
    if (!value) return;
    if (zones.includes(value)) {
      setZoneLibre('');
      return;
    }
    if (zones.length >= 20) {
      toast.error('20 zones desservies au maximum.');
      return;
    }
    setZones([...zones, value]);
    setZoneLibre('');
  };

  const setDoc = (kind, file) => {
    if (!file) return;
    const isPiece = kind !== 'photo';
    const allowedMimes = isPiece ? ['image/jpeg', 'image/png', 'application/pdf'] : ['image/jpeg', 'image/png'];
    const allowedExt = isPiece ? ['jpg', 'jpeg', 'png', 'pdf'] : ['jpg', 'jpeg', 'png'];
    const ext = String(file.name).split('.').pop()?.toLowerCase() ?? '';
    if (!allowedMimes.includes(file.type) && !allowedExt.includes(ext)) {
      toast.error(`${file.name} : format non accepté (${isPiece ? 'JPG, PNG ou PDF' : 'JPG ou PNG'}).`);
      return;
    }
    if (file.size > MAX_SIZE) {
      toast.error(`${file.name} dépasse 5 Mo.`);
      return;
    }
    const previous = docs[kind];
    if (previous?.url) URL.revokeObjectURL(previous.url);
    setDocs((prev) => ({
      ...prev,
      [kind]: { file, url: file.type.startsWith('image/') ? URL.createObjectURL(file) : null },
    }));
  };

  const removeDoc = (kind) => {
    const previous = docs[kind];
    if (previous?.url) URL.revokeObjectURL(previous.url);
    setDocs((prev) => ({ ...prev, [kind]: null }));
  };

  const clearDocs = () => {
    Object.values(docs).forEach((doc) => { if (doc?.url) URL.revokeObjectURL(doc.url); });
    setDocs(EMPTY_DOCS);
  };

  const submit = (event) => {
    event.preventDefault();
    if (!zone.trim()) { toast.error('Indiquez votre zone d’intervention.'); return; }
    if (!communeResidence.trim()) { toast.error('Indiquez votre commune de résidence.'); return; }
    if (zones.length === 0) { toast.error('Sélectionnez au moins une zone desservie.'); return; }
    if (!docs.piece_recto || !docs.piece_verso || !docs.photo) {
      toast.error('Joignez la pièce recto, verso et votre photo.');
      return;
    }
    if (telephone.trim() && !isValidPhoneCI(telephone)) {
      toast.error('Numéro invalide : 10 chiffres après +225, commençant par 0.');
      return;
    }

    runSubmit(async () => {
      try {
        const form = new FormData();
        form.append('zone', zone.trim());
        form.append('commune_residence', communeResidence.trim());
        zones.forEach((z) => form.append('zones_couvertes[]', z));
        form.append('vehicule_type', vehicule);
        if (immatriculation.trim()) form.append('vehicule_immatriculation', immatriculation.trim());
        if (telephone.trim()) form.append('telephone_mobile_money', toPhoneCI(telephone));
        form.append('piece_recto', docs.piece_recto.file);
        form.append('piece_verso', docs.piece_verso.file);
        form.append('photo', docs.photo.file);

        const { data: response } = await api.post('/livreur/candidature', form, {
          headers: { 'Content-Type': 'multipart/form-data' },
        });
        queryClient.setQueryData(['livreur', 'candidature'], { data: response?.data ?? null });
        clearDocs();
        setFormOverride(false);
        toast.success('Candidature envoyée. Nous vous répondrons après vérification.');
      } catch (error) {
        const resp = error.response?.data;
        const msg = resp?.errors
          ? Object.values(resp.errors).flat()[0]
          : (resp?.message ?? 'Envoi impossible pour le moment.');
        toast.error(msg);
      }
    });
  };

  if (isLoading) {
    return (
      <div className="mx-auto max-w-6xl px-4 pb-16 pt-6 sm:px-6" aria-busy="true">
        <span className="sr-only">Chargement de votre candidature…</span>
        <div className="skeleton h-4 w-36" />
        <div className="mt-6 flex items-start gap-4">
          <div className="skeleton h-16 w-16 shrink-0 rounded-[5px]" />
          <div className="flex-1 space-y-2">
            <div className="skeleton h-3 w-28" />
            <div className="skeleton h-8 w-64 max-w-full" />
            <div className="skeleton h-4 w-full max-w-md" />
          </div>
        </div>
        <div className="mt-6 skeleton h-32 w-full" />
        <div className="mt-3 skeleton h-32 w-full" />
      </div>
    );
  }

  if (isError) {
    return (
      <div className="mx-auto max-w-6xl px-4 pb-16 pt-6 sm:px-6">
        <EmptyState
          icon={AlertTriangle}
          title="Impossible de charger votre candidature"
          hint="Le serveur est injoignable ou la requête a échoué. Réessayez dans un instant."
          action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
        />
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-6xl px-4 pb-16 pt-6 sm:px-6">
      <nav aria-label="Fil d’Ariane" className="flex flex-wrap items-center gap-1 text-xs text-djassa-black/50">
        <Link to={dashboardPath || '/dashboard'} className="inline-flex min-h-[44px] items-center gap-1 px-1 transition hover:text-djassa-red">
          <ChevronLeft size={16} /> Mon espace
        </Link>
        <span aria-hidden="true">/</span>
        <span className="font-semibold text-djassa-black">Devenir livreur</span>
      </nav>

      <header className="mt-2 flex items-start gap-4">
        <span className="flex h-16 w-16 shrink-0 items-center justify-center rounded-[5px] bg-djassa-red/10 text-djassa-red">
          <Truck size={32} />
        </span>
        <div className="min-w-0">
          <p className="font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.2em] text-djassa-red">
            Candidature livreur
          </p>
          <h1 className="mt-1 font-spacegrotesk text-[27px] font-extrabold leading-tight tracking-tight sm:text-[32px]">
            Livrez avec Djassa<span className="text-djassa-red">.</span>
          </h1>
          <p className="mt-1 max-w-lg text-[13px] leading-relaxed text-djassa-black/50">
            Complétez votre candidature : un administrateur vérifie vos pièces avant l’activation de votre espace livreur.
          </p>
        </div>
      </header>

      {statut === 'approved' && (
        <>
        <section className="rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-5">
          <div className="flex flex-wrap items-center gap-4">
            <div className="flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-djassa-red font-spacegrotesk text-xl font-bold text-white" aria-hidden="true">
              {livreurInitiales}
            </div>
            <div className="min-w-[200px] flex-1">
              <h2 className="font-spacegrotesk text-[20px] font-bold">
                Bonjour{livreurNom ? ` ${livreurNom.trim().split(/\s+/)[0]}` : ''}
              </h2>
              {(profil?.email ?? authUser?.email) && <p className="mt-1 text-sm text-neutral-600">{profil?.email ?? authUser?.email}</p>}
              <div className="mt-2 flex flex-wrap gap-2">
                <span className="rounded-full bg-djassa-red px-3 py-1 text-xs font-bold text-white">Statut : Actif</span>
                {candidature?.vehicule && (
                  <span className="rounded-full bg-white px-3 py-1 text-xs font-bold">
                    Véhicule : {candidature.vehicule}{candidature.immatriculation ? ` • ${candidature.immatriculation}` : ''}
                  </span>
                )}
                {candidature?.commune_residence && <span className="rounded-full bg-white px-3 py-1 text-xs font-bold">{candidature.commune_residence}</span>}
                <span className="rounded-full bg-white px-3 py-1 text-xs font-bold">Abonnement livreur : {hasActivePlan ? 'Actif' : 'Inactif'}</span>
              </div>
            </div>
            <div className="flex flex-wrap gap-2">
              <Link to="/" className="btn-red btn-sm">Retour au marché</Link>
              <Link to="/messages" className="btn-outline btn-sm">Mes messages</Link>
              <Link to="/support" className="btn-outline btn-sm">Service client</Link>
            </div>
          </div>
          {(profil ?? authUser) && (
            <dl className="mt-4 grid gap-1 text-sm sm:grid-cols-2">
              {(profil?.role ?? authUser?.role) && <div><dt className="font-bold">Rôle</dt><dd>{profil?.role ?? authUser?.role}</dd></div>}
              {(profil?.statut_livreur ?? authUser?.statut_livreur ?? candidature?.statut) && <div><dt className="font-bold">Statut livreur</dt><dd>{profil?.statut_livreur ?? authUser?.statut_livreur ?? candidature?.statut}</dd></div>}
              {candidature?.zone && <div><dt className="font-bold">Zone</dt><dd>{candidature.zone}</dd></div>}
              {zonesCandidature.length > 0 && <div><dt className="font-bold">Zones couvertes</dt><dd>{zonesCandidature.join(', ')}</dd></div>}
            </dl>
          )}
        </section>

        <section className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div className="rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-4">
            <p className="text-sm font-bold">Livraisons aujourd’hui</p>
            <p className="mt-2 font-spacegrotesk text-[26px] font-bold">{livreesAujourdhui}</p>
            <p className="mt-1 text-xs text-neutral-600">{stats.livrees} livrée(s) au total · {stats.total} mission(s)</p>
          </div>
          <div className="rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-4">
            <p className="text-sm font-bold">Taux d’acceptation</p>
            <p className="mt-2 font-spacegrotesk text-[26px] font-bold">{tauxAcceptation}%</p>
            <div className="mt-2 h-2 rounded-full bg-neutral-200">
              <div className="h-2 rounded-full bg-djassa-red" style={{ width: `${tauxAcceptation}%` }} />
            </div>
            <p className="mt-1 text-xs text-neutral-600">Taux de réussite : {tauxReussite}%</p>
          </div>
          <div className="rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-4">
            <p className="text-sm font-bold">Missions en cours</p>
            <p className="mt-2 font-spacegrotesk text-[26px] font-bold">{stats.enCours}</p>
            <p className="mt-1 text-xs text-neutral-600">{stats.aTraiter} à traiter · {stats.echecs} échec(s)</p>
          </div>
          <div className="rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-4">
            <p className="text-sm font-bold">Solde disponible</p>
            <p className="mt-2 font-spacegrotesk text-[26px] font-bold text-djassa-red">{formatFCFA(fonds)}</p>
            <p className="mt-1 text-xs text-neutral-600">Crédité après validation du code PIN par le vendeur (escrow libéré).</p>
          </div>
        </section>

        <div className="mt-4 grid items-start gap-4 lg:grid-cols-2">
        <section className="rounded-[5px] bg-white p-5 shadow-card">
          <h2 className="font-spacegrotesk text-[17px] font-bold">Commandes reçues ({missionsActives.length} en attente)</h2>
          {missionsActives.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-600">Aucune commande en attente pour le moment.</p>
          ) : (
            <div className="mt-3 grid gap-3">
              {missionsActives.map((m) => (
                <div key={m.id} className="rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-4">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-bold">{m.transaction_ref}</span>
                    <span className="pill-idle">{MISSION_LABELS[m.statut] ?? m.statut}</span>
                    <span className="text-sm text-neutral-600">{fmtDate(m.created_at)}</span>
                  </div>
                  {m.motif_refus && <p className="mt-1 text-sm text-djassa-red">{m.motif_refus}</p>}
                  {m.motif_annulation && <p className="mt-1 text-sm text-djassa-red">{m.motif_annulation}</p>}
                  {missionButtons(m)}
                </div>
              ))}
            </div>
          )}
        </section>

        <section className="rounded-[5px] bg-white p-5 shadow-card">
          <h2 className="font-spacegrotesk text-[17px] font-bold">Zones et tarifs de livraison</h2>
          {zonesCandidature.length > 0 && (
            <div className="mt-2 flex flex-wrap gap-2">
              {zonesCandidature.map((z) => (
                <span key={z} className="rounded-full bg-[var(--surface-1,#F6F6F6)] px-3 py-1 text-xs font-bold">{z}</span>
              ))}
            </div>
          )}
          {montantsTarifs.length > 0 && (
            <p className="mt-2 text-sm text-neutral-600">{montantsTarifs.length} commune(s) · min {formatFCFA(Math.min(...montantsTarifs))} · max {formatFCFA(Math.max(...montantsTarifs))} · moy. {formatFCFA(Math.round(montantsTarifs.reduce((a, b) => a + b, 0) / montantsTarifs.length))}</p>
          )}
          {communesTarifs.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-600">Aucune commune couverte pour le moment.</p>
          ) : (
            <>
              <div className="mt-3 grid gap-2">
                {communesTarifs.map((commune) => (
                  <label key={commune} className="flex min-w-0 items-center gap-3">
                    <span className="min-w-0 flex-1 truncate text-sm font-bold" title={commune}>{commune}</span>
                    <input
                      className="input min-h-[44px] w-[112px] shrink-0"
                      inputMode="numeric"
                      value={amounts[commune] ?? ''}
                      disabled={tarifsMutation.isPending}
                      onChange={(e) => setAmounts((prev) => ({ ...prev, [commune]: e.target.value }))}
                    />
                    <span className="shrink-0 text-sm">FCFA</span>
                  </label>
                ))}
              </div>
              <button type="button" className="btn-red mt-4 min-h-[44px]" disabled={tarifsMutation.isPending} onClick={() => tarifsMutation.mutate()}>
                Enregistrer les tarifs
              </button>
            </>
          )}
        </section>
        </div>

        <div className="mt-4 grid items-start gap-4 lg:grid-cols-2">
        <section className="rounded-[5px] bg-white p-5 shadow-card">
          <h2 className="font-spacegrotesk text-[17px] font-bold">Historique de livraison ({historique.length})</h2>
          {historique.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-600">Aucune livraison terminée pour le moment.</p>
          ) : (
            <div className="mt-3 grid gap-2">
              {historique.map((m) => (
                <div key={m.id} className="flex flex-wrap items-center gap-2 rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-3">
                  <span className="font-bold">{m.transaction_ref}</span>
                  <span className="text-sm text-neutral-600">{fmtDate(m.created_at)}</span>
                  <span className="pill-idle ml-auto">{MISSION_LABELS[m.statut] ?? m.statut}</span>
                </div>
              ))}
            </div>
          )}
        </section>

        <section className="rounded-[5px] bg-white p-5 shadow-card">
          <h2 className="font-spacegrotesk text-[17px] font-bold">Échecs &amp; annulées ({annuleesEchouees.length})</h2>
          {annuleesEchouees.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-600">Aucune mission annulée ou en échec.</p>
          ) : (
            <div className="mt-3 grid gap-2">
              {annuleesEchouees.map((m) => (
                <div key={m.id} className="flex flex-wrap items-center gap-2 rounded-[5px] bg-[var(--surface-1,#F6F6F6)] p-3">
                  <span className="font-bold">{m.transaction_ref}</span>
                  <span className="text-sm text-neutral-600">{fmtDate(m.created_at)}</span>
                  <span className="pill-idle ml-auto">{MISSION_LABELS[m.statut] ?? m.statut}</span>
                  {m.motif_refus && <p className="w-full text-sm text-djassa-red">{m.motif_refus}</p>}
                  {m.motif_annulation && <p className="w-full text-sm text-djassa-red">{m.motif_annulation}</p>}
                </div>
              ))}
            </div>
          )}
        </section>
        </div>
        </>
      )}

      {statut === 'pending' && (
        <StateCard icon={Clock} tone="neutral" title="Candidature en cours d’examen">
          <p>Nous vérifions vos pièces. Vous serez prévenu de la décision sur votre compte.</p>
          {!showForm && (
            <button type="button" className="btn-outline btn-sm mt-3" onClick={() => setFormOverride(true)}>
              Compléter mes documents
            </button>
          )}
        </StateCard>
      )}

      {statut === 'suspended' && (
        <StateCard icon={AlertTriangle} tone="warning" title="Accès livreur suspendu">
          <p>{candidature?.motif_annulation || 'Votre accès livreur est suspendu. Contactez le support Djassa pour plus d’informations.'}</p>
        </StateCard>
      )}

      {statut === 'rejected' && (
        <StateCard icon={AlertTriangle} tone="warning" title="Candidature refusée">
          {motifRefus ? <p><span className="font-semibold">Motif :</span> {motifRefus}</p> : null}
          <p className="mt-1">Vous pouvez corriger vos informations et renvoyer une candidature.</p>
        </StateCard>
      )}

      {showForm && statut !== 'approved' && statut !== 'suspended' && (
        <form onSubmit={submit} className="mt-5 space-y-5 rounded-[5px] bg-white p-4 shadow-card sm:p-6" noValidate>
          <div>
            <label htmlFor="zone" className="label">Zone d’intervention *</label>
            <input
              id="zone"
              className="input"
              maxLength={150}
              placeholder="Ex : Cocody et Plateau"
              value={zone}
              onChange={(e) => setZone(e.target.value)}
            />
          </div>

          <div>
            <label htmlFor="commune-residence" className="label">Commune de résidence *</label>
            <input
              id="commune-residence"
              className="input"
              maxLength={80}
              list="communes-abidjan"
              placeholder="Ex : Cocody"
              value={communeResidence}
              onChange={(e) => setCommuneResidence(e.target.value)}
            />
            <datalist id="communes-abidjan">
              {COMMUNES.map((commune) => <option key={commune} value={commune} />)}
            </datalist>
          </div>

          <fieldset>
            <legend className="label">Zones desservies * <span className="font-normal normal-case tracking-normal text-djassa-black/40">({zones.length}/20)</span></legend>
            <div className="flex flex-wrap gap-1.5">
              {[...COMMUNES, ...zones.filter((z) => !COMMUNES.includes(z))].map((commune) => {
                const active = zones.includes(commune);
                return (
                  <button
                    key={commune}
                    type="button"
                    aria-pressed={active}
                    onClick={() => toggleZone(commune)}
                    className={active ? 'pill-black-active' : 'pill-idle'}
                  >
                    {active && <Check size={16} />} {commune}
                  </button>
                );
              })}
            </div>
            <div className="mt-2 flex gap-1.5">
              <input
                className="input"
                maxLength={80}
                placeholder="Autre commune"
                aria-label="Autre commune à desservir"
                value={zoneLibre}
                onChange={(e) => setZoneLibre(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addZoneLibre(); } }}
              />
              <button type="button" className="btn-outline shrink-0" onClick={addZoneLibre}>
                <Plus size={20} /> Ajouter
              </button>
            </div>
          </fieldset>

          <fieldset>
            <legend className="label">Type de véhicule *</legend>
            <div className="flex flex-wrap gap-1.5">
              {VEHICULES.map(({ key, label }) => (
                <button
                  key={key}
                  type="button"
                  aria-pressed={vehicule === key}
                  onClick={() => setVehicule(key)}
                  className={vehicule === key ? 'pill-black-active' : 'pill-idle'}
                >
                  {label}
                </button>
              ))}
            </div>
          </fieldset>

          {motorise && (
            <div>
              <label htmlFor="immatriculation" className="label">Immatriculation</label>
              <input
                id="immatriculation"
                className="input uppercase placeholder:normal-case"
                maxLength={30}
                autoCapitalize="characters"
                placeholder="Ex : 1234 AB 01"
                value={immatriculation}
                onChange={(e) => setImmatriculation(e.target.value)}
              />
            </div>
          )}

          <div>
            <label htmlFor="telephone" className="label">Téléphone Mobile Money</label>
            <div className="flex items-stretch overflow-hidden rounded-[5px] bg-white shadow-card">
              <span className="flex items-center px-3 font-spacegrotesk text-sm font-bold text-djassa-black/60">+225</span>
              <input
                id="telephone"
                className="min-h-[44px] min-w-0 flex-1 bg-transparent px-2 text-sm outline-none placeholder:text-djassa-slate/70 focus:ring-2 focus:ring-inset focus:ring-djassa-red/25"
                inputMode="tel"
                maxLength={20}
                placeholder="07 00 00 00 00"
                value={telephone}
                onChange={(e) => setTelephone(e.target.value)}
              />
            </div>
            <p className="mt-1 text-xs text-djassa-black/40">10 chiffres commençant par 0 (ex. 07 00 00 00 00).</p>
          </div>

          <fieldset>
            <legend className="label">Pièces justificatives *</legend>
            <DocField
              id="piece-recto"
              label="Pièce d’identité — recto"
              hint="Photo ou scan lisible"
              accept={PIECE_ACCEPT}
              doc={docs.piece_recto}
              onSelect={(file) => setDoc('piece_recto', file)}
              onRemove={() => removeDoc('piece_recto')}
            />
            <DocField
              id="piece-verso"
              label="Pièce d’identité — verso"
              hint="Photo ou scan lisible"
              accept={PIECE_ACCEPT}
              doc={docs.piece_verso}
              onSelect={(file) => setDoc('piece_verso', file)}
              onRemove={() => removeDoc('piece_verso')}
            />
            <DocField
              id="photo"
              label="Votre photo (visage)"
              hint="Portrait récent et net"
              accept={PHOTO_ACCEPT}
              doc={docs.photo}
              onSelect={(file) => setDoc('photo', file)}
              onRemove={() => removeDoc('photo')}
            />
          </fieldset>

          <div className="flex flex-col-reverse gap-3 pt-2 sm:flex-row sm:items-center sm:justify-between">
            <p className="text-xs text-djassa-black/40">Les champs marqués * sont obligatoires.</p>
            <button type="submit" className="btn-red min-h-[44px]" disabled={pending} aria-busy={pending}>
              {pending ? 'Envoi en cours…' : 'Envoyer ma candidature'}
            </button>
          </div>
        </form>
      )}
    </div>
  );
}
