import { useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
  CalendarClock, CheckCircle2, Eye, EyeOff, ImageOff, Megaphone, Pencil,
  Plus, RefreshCw, Trash2, XCircle,
} from 'lucide-react';
import { adminApi } from '../../lib/adminApi';
import { publicitesFromResponse } from '../../lib/publicites';
import { useToast } from '../../context/ToastContext';
import { usePageReveal } from '../../hooks/usePageReveal';
import { ConfirmModal, EmptyState, Modal } from '../../components/ui';
import AdminTable from '../../components/admin/AdminTable';
import { PageHead, Panel, TinyBadge } from '../pro/ui';

const TYPE_FILTERS = [
  { id: 'tous', label: 'Toutes' },
  { id: 'pub', label: 'Publicités' },
  { id: 'promo', label: 'Promos' },
];

const EMPTY_FORM = {
  titre: '',
  sous_titre: '',
  image_url: '',
  cta_label: '',
  cta_url: '',
  type: 'pub',
  actif: true,
  ordre: 0,
  date_debut: '',
  date_fin: '',
};

/** Valeur active quel que soit le type renvoyé par l'API (bool, 1, "1"). */
function isActive(pub) {
  return pub?.actif === true || pub?.actif === 1 || pub?.actif === '1';
}

/** ISO → valeur d'input date (YYYY-MM-DD). */
function toDateInput(value) {
  if (!value) return '';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '';
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('fr-FR');
}

/** Interrupteur de formulaire (même rendu que le dashboard admin). */
function Switch({ checked, onChange, label }) {
  return (
    <button
      type="button"
      role="switch"
      aria-checked={checked}
      aria-label={label}
      onClick={() => onChange(!checked)}
      className="relative inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-[5px] border-none transition-colors duration-200"
    >
      <span aria-hidden="true" className={`relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-200 ${checked ? 'bg-djassa-red' : 'bg-djassa-black/20'}`}>
        <span className={`inline-block h-4 w-4 rounded-full bg-white shadow transition-transform duration-200 ${checked ? 'translate-x-6' : 'translate-x-1'}`} />
      </span>
    </button>
  );
}

/** Administration des publicités et promos affichées sur l'accueil. */
export default function AdminPublicites() {
  const toast = useToast();
  const qc = useQueryClient();
  const scope = useRef(null);
  usePageReveal(scope);

  const [typeFilter, setTypeFilter] = useState('tous');
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState(EMPTY_FORM);
  const [saving, setSaving] = useState(false);
  const [toDelete, setToDelete] = useState(null);
  const [deleting, setDeleting] = useState(false);

  const { data, isLoading, isError, error, refetch, isFetching } = useQuery({
    queryKey: ['admin', 'publicites'],
    queryFn: async () => (await adminApi.publicites()).data,
    staleTime: 30_000,
  });

  const publicites = publicitesFromResponse(data);
  const counts = {
    tous: publicites.length,
    pub: publicites.filter((p) => p.type === 'pub').length,
    promo: publicites.filter((p) => p.type === 'promo').length,
  };
  const filtered = typeFilter === 'tous' ? publicites : publicites.filter((p) => p.type === typeFilter);

  const apiError = (err, fallback) => {
    const payload = err?.response?.data;
    if (payload?.errors) return Object.values(payload.errors).flat().join(' · ');
    return payload?.message ?? fallback;
  };

  const refreshAll = async () => {
    await qc.invalidateQueries({ queryKey: ['admin', 'publicites'] });
    // Le carrousel et le bandeau promo de l'accueil partagent la clé publique.
    qc.invalidateQueries({ queryKey: ['publicites'] });
  };

  const openCreate = () => {
    setEditingId(null);
    setForm(EMPTY_FORM);
    setModalOpen(true);
  };

  const openEdit = (pub) => {
    setEditingId(pub.id);
    setForm({
      titre: pub.titre ?? '',
      sous_titre: pub.sous_titre ?? '',
      image_url: pub.image_url ?? '',
      cta_label: pub.cta_label ?? '',
      cta_url: pub.cta_url ?? '',
      type: pub.type === 'promo' ? 'promo' : 'pub',
      actif: isActive(pub),
      ordre: pub.ordre ?? 0,
      date_debut: toDateInput(pub.date_debut),
      date_fin: toDateInput(pub.date_fin),
    });
    setModalOpen(true);
  };

  const save = async (e) => {
    e.preventDefault();
    if (!form.titre.trim()) {
      toast.error('Le titre est obligatoire.');
      return;
    }
    if (form.titre.trim().length < 3) {
      toast.error('Le titre doit contenir au moins 3 caractères.');
      return;
    }
    if (form.date_debut && form.date_fin && form.date_fin < form.date_debut) {
      toast.error('La date de fin doit être postérieure ou égale à la date de début.');
      return;
    }
    const payload = {
      titre: form.titre.trim(),
      sous_titre: form.sous_titre.trim() || null,
      image_url: form.image_url.trim() || null,
      cta_label: form.cta_label.trim() || null,
      cta_url: form.cta_url.trim() || null,
      type: form.type,
      actif: Boolean(form.actif),
      ordre: Number(form.ordre) || 0,
      date_debut: form.date_debut || null,
      date_fin: form.date_fin || null,
    };
    setSaving(true);
    try {
      if (editingId) await adminApi.updatePublicite(editingId, payload);
      else await adminApi.createPublicite(payload);
      toast.success(editingId ? 'Publicité mise à jour.' : 'Publicité créée.');
      setModalOpen(false);
      await refreshAll();
    } catch (err) {
      toast.error(apiError(err, 'Enregistrement impossible.'));
    } finally {
      setSaving(false);
    }
  };

  const toggle = async (pub) => {
    try {
      await adminApi.togglePublicite(pub.id);
      toast.success(isActive(pub) ? `« ${pub.titre} » désactivée.` : `« ${pub.titre} » activée.`);
      await refreshAll();
    } catch (err) {
      toast.error(apiError(err, 'Impossible de changer le statut.'));
    }
  };

  const confirmDelete = async () => {
    if (!toDelete) return;
    setDeleting(true);
    try {
      await adminApi.deletePublicite(toDelete.id);
      toast.success('Publicité supprimée.');
      setToDelete(null);
      await refreshAll();
    } catch (err) {
      toast.error(apiError(err, 'Suppression impossible.'));
    } finally {
      setDeleting(false);
    }
  };

  const inputClass = 'mt-1.5 w-full rounded-[5px] border-none bg-djassa-cloud min-h-[2.875rem] px-4 py-2.5 text-sm font-sans';
  const labelClass = 'block text-xs font-semibold text-neutral-700 mb-1.5';

  return (
    <div ref={scope} className="space-y-5">
      <PageHead
        eyebrow="Administration"
        title={<>Publicités & Promos<span className="text-djassa-red">.</span></>}
        subtitle="Gérez les encarts publicitaires du carrousel d'accueil et le bandeau promo de la page offres."
      />

      {/* Filtre par type + création */}
      <div className="flex flex-wrap items-center justify-between gap-2" data-reveal>
        <div className="flex flex-wrap gap-1.5" role="group" aria-label="Filtrer par type">
          {TYPE_FILTERS.map((f) => (
            <button
              key={f.id}
              type="button"
              aria-pressed={typeFilter === f.id}
              onClick={() => setTypeFilter(f.id)}
              className={`inline-flex min-h-[2.75rem] items-center gap-1.5 rounded-[5px] px-3.5 font-sans text-[0.8125rem] font-extrabold transition ${typeFilter === f.id ? 'bg-djassa-red text-white' : 'bg-white text-djassa-black/60 hover:bg-djassa-cloud'}`}
            >
              {f.label}
              <span className={`rounded-[5px] px-1.5 py-0.5 text-[0.75rem] tabular-nums ${typeFilter === f.id ? 'bg-white/20 text-white' : 'bg-djassa-cloud text-djassa-black/50'}`}>
                {counts[f.id]}
              </span>
            </button>
          ))}
        </div>
        <button
          type="button"
          onClick={openCreate}
          className="inline-flex min-h-[2.75rem] items-center gap-2 rounded-[5px] bg-djassa-black px-4 font-sans text-[0.8125rem] font-extrabold text-white transition hover:bg-djassa-red active:scale-95"
        >
          <Plus size={16} /> Nouvelle publicité
        </button>
      </div>

      {isLoading ? (
        <div className="space-y-3" aria-busy="true" aria-label="Chargement des publicités">
          <div className="rounded-[5px] bg-white p-4 shadow-card">
            {[0, 1, 2, 3].map((i) => (
              <div key={i} className="flex items-center gap-3 py-3">
                <div className="skeleton h-12 w-16 shrink-0 rounded-[5px]" />
                <div className="flex-1 space-y-2">
                  <div className="skeleton h-4 w-1/3" />
                  <div className="skeleton h-3 w-1/2" />
                </div>
                <div className="skeleton h-8 w-20 shrink-0" />
              </div>
            ))}
          </div>
          <span className="sr-only">Chargement…</span>
        </div>
      ) : isError ? (
        <Panel title="Publicités indisponibles" hint="L'API n'a pas répondu.">
          <div className="flex flex-col items-start gap-3">
            <p className="text-sm text-djassa-black/70">{apiError(error, 'Impossible de charger les publicités pour le moment.')}</p>
            <button
              type="button"
              onClick={() => refetch()}
              disabled={isFetching}
              className="inline-flex min-h-[2.75rem] items-center gap-2 rounded-[5px] bg-djassa-red px-4 font-sans text-[0.8125rem] font-extrabold text-white transition active:scale-95 disabled:opacity-60"
            >
              <RefreshCw size={16} className={isFetching ? 'animate-spin' : ''} /> Réessayer
            </button>
          </div>
        </Panel>
      ) : publicites.length === 0 ? (
        <Panel data-reveal>
          <EmptyState
            icon={Megaphone}
            title="Aucune publicité pour le moment"
            hint="Créez votre première publicité ou promo : elle s'affichera sur l'accueil dès qu'elle sera active."
            action={(
              <button type="button" onClick={openCreate} className="inline-flex min-h-[2.75rem] items-center gap-2 rounded-[5px] bg-djassa-red px-4 font-sans text-[0.8125rem] font-extrabold text-white active:scale-95">
                <Plus size={16} /> Créer la première
              </button>
            )}
          />
        </Panel>
      ) : (
        <div data-reveal>
          <AdminTable
            title="Publicités & Promos"
            totalLabel={`${filtered.length} encart(s)`}
            columns={[
              { key: 'titre', label: 'Publicité' },
              { key: 'type', label: 'Type' },
              { key: 'actif', label: 'Statut' },
              { key: 'ordre', label: 'Ordre' },
              { key: 'dates', label: 'Diffusion' },
              { key: 'actions', label: 'Actions' },
            ]}
            rows={filtered}
            renderRow={(pub) => (
              <>
                <td className="px-4 py-3.5">
                  <div className="flex items-center gap-3">
                    <div className="h-12 w-16 shrink-0 overflow-hidden rounded-[5px] bg-djassa-cloud">
                      {pub.image_url ? (
                        <img src={pub.image_url} alt="" className="h-full w-full object-cover" loading="lazy" decoding="async" />
                      ) : (
                        <span className="flex h-full w-full items-center justify-center text-djassa-black/25"><ImageOff size={18} /></span>
                      )}
                    </div>
                    <div className="min-w-0">
                      <p className="font-sans text-[0.9375rem] font-extrabold text-djassa-black">{pub.titre}</p>
                      {pub.sous_titre && <p className="max-w-[280px] truncate text-[0.8125rem] text-djassa-black/50">{pub.sous_titre}</p>}
                      {pub.cta_label && <p className="text-[0.8125rem] text-djassa-black/40">CTA : {pub.cta_label}</p>}
                    </div>
                  </div>
                </td>
                <td className="px-4 py-3.5">
                  <TinyBadge tone={pub.type === 'promo' ? 'dark' : 'red'}>{pub.type === 'promo' ? 'Promo' : 'Pub'}</TinyBadge>
                </td>
                <td className="px-4 py-3.5">
                  <span className={`inline-flex items-center gap-1.5 rounded-[5px] px-2 py-0.5 text-[0.8125rem] font-bold ${isActive(pub) ? 'bg-emerald-50 text-emerald-700' : 'bg-djassa-cloud text-djassa-black/45'}`}>
                    {isActive(pub) ? <CheckCircle2 size={16} /> : <XCircle size={16} />}
                    {isActive(pub) ? 'Active' : 'Inactive'}
                  </span>
                </td>
                <td className="px-4 py-3.5 font-bold tabular-nums">{pub.ordre ?? 0}</td>
                <td className="px-4 py-3.5 text-[0.8125rem] text-djassa-black/60">
                  <span className="inline-flex items-center gap-1 whitespace-nowrap">
                    <CalendarClock size={16} /> {formatDate(pub.date_debut)} → {formatDate(pub.date_fin)}
                  </span>
                </td>
                <td className="px-4 py-3.5">
                  <div className="flex items-center gap-1">
                    <button
                      type="button"
                      onClick={() => openEdit(pub)}
                      title="Modifier"
                      aria-label={`Modifier ${pub.titre}`}
                      className="inline-flex h-11 w-11 items-center justify-center rounded-[5px] text-djassa-black transition hover:bg-djassa-cloud active:scale-95"
                    >
                      <Pencil size={16} />
                    </button>
                    <button
                      type="button"
                      onClick={() => toggle(pub)}
                      title={isActive(pub) ? 'Désactiver' : 'Activer'}
                      aria-label={`${isActive(pub) ? 'Désactiver' : 'Activer'} ${pub.titre}`}
                      className="inline-flex h-11 w-11 items-center justify-center rounded-[5px] text-djassa-black transition hover:bg-djassa-cloud active:scale-95"
                    >
                      {isActive(pub) ? <EyeOff size={16} /> : <Eye size={16} />}
                    </button>
                    <button
                      type="button"
                      onClick={() => setToDelete(pub)}
                      title="Supprimer"
                      aria-label={`Supprimer ${pub.titre}`}
                      className="inline-flex h-11 w-11 items-center justify-center rounded-[5px] text-djassa-red transition hover:bg-djassa-red/10 active:scale-95"
                    >
                      <Trash2 size={16} />
                    </button>
                  </div>
                </td>
              </>
            )}
          />
        </div>
      )}

      {/* Création / édition */}
      <Modal
        open={modalOpen}
        onClose={() => setModalOpen(false)}
        title={editingId ? 'Modifier la publicité' : 'Nouvelle publicité'}
        wide
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" onClick={() => setModalOpen(false)} className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition active:scale-[0.98]">
              Annuler
            </button>
            <button type="submit" form="publicite-form" disabled={saving} className="min-h-[2.875rem] rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition active:scale-[0.98] disabled:opacity-60">
              {saving ? 'Enregistrement…' : editingId ? 'Mettre à jour' : 'Créer'}
            </button>
          </div>
        )}
      >
        <form id="publicite-form" onSubmit={save} className="grid gap-3 sm:grid-cols-2">
          <label className={`${labelClass} sm:col-span-2`}>Titre *
            <input required minLength={3} maxLength={150} value={form.titre} onChange={(e) => setForm({ ...form, titre: e.target.value })} placeholder="Ex. Occasion certifiée à Abidjan" className={inputClass} />
          </label>
          <label className={`${labelClass} sm:col-span-2`}>Sous-titre
            <input maxLength={255} value={form.sous_titre} onChange={(e) => setForm({ ...form, sous_titre: e.target.value })} placeholder="Une phrase courte sous le titre" className={inputClass} />
          </label>
          <label className={`${labelClass} sm:col-span-2`}>Image (URL)
            <input type="text" maxLength={2048} value={form.image_url} onChange={(e) => setForm({ ...form, image_url: e.target.value })} placeholder="https://… ou /images/…" className={inputClass} />
          </label>
          {form.image_url && (
            <div className="sm:col-span-2">
              <div className="h-28 w-full overflow-hidden rounded-[5px] bg-djassa-cloud">
                <img src={form.image_url} alt="Aperçu de l'image publicitaire" className="h-full w-full object-cover" loading="lazy" decoding="async" />
              </div>
            </div>
          )}
          <label className={labelClass}>Type
            <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })} className={inputClass}>
              <option value="pub">Publicité (carrousel d'accueil)</option>
              <option value="promo">Promo (bandeau offres)</option>
            </select>
          </label>
          <label className={labelClass}>Ordre d'affichage
            <input type="number" min={0} value={form.ordre} onChange={(e) => setForm({ ...form, ordre: e.target.value })} className={inputClass} />
          </label>
          <label className={labelClass}>Libellé du CTA
            <input maxLength={50} value={form.cta_label} onChange={(e) => setForm({ ...form, cta_label: e.target.value })} placeholder="Découvrir" className={inputClass} />
          </label>
          <label className={labelClass}>Lien du CTA
            <input maxLength={2048} value={form.cta_url} onChange={(e) => setForm({ ...form, cta_url: e.target.value })} placeholder="/souhaits, #feed ou https://…" className={inputClass} />
          </label>
          <label className={labelClass}>Début de diffusion
            <input type="date" value={form.date_debut} onChange={(e) => setForm({ ...form, date_debut: e.target.value })} className={inputClass} />
          </label>
          <label className={labelClass}>Fin de diffusion
            <input type="date" value={form.date_fin} onChange={(e) => setForm({ ...form, date_fin: e.target.value })} className={inputClass} />
          </label>
          <div className="flex items-center gap-3 rounded-[5px] bg-djassa-cloud px-4 py-3 sm:col-span-2">
            <Switch checked={form.actif} onChange={(v) => setForm({ ...form, actif: v })} label="Publicité active" />
            <div>
              <p className="font-sans text-[0.9375rem] font-bold text-djassa-black">{form.actif ? 'Active' : 'Inactive'}</p>
              <p className="text-[0.8125rem] text-djassa-black/55">Seules les publicités actives et dans leur période de diffusion apparaissent sur l'accueil.</p>
            </div>
          </div>
        </form>
      </Modal>

      <ConfirmModal
        open={Boolean(toDelete)}
        title="Supprimer la publicité"
        message={toDelete ? `Supprimer « ${toDelete.titre} » ? Cette action est irréversible.` : ''}
        confirmLabel="Supprimer"
        loading={deleting}
        onCancel={() => setToDelete(null)}
        onConfirm={confirmDelete}
      />
    </div>
  );
}
