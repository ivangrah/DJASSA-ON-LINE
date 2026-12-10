import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, ChevronRight, Clock, Headset, Inbox, Loader2,
  Lock, MessageSquare, Send, ShieldAlert, Ticket, UserRound,
} from 'lucide-react';
import {
  SUPPORT_CATEGORIES, SUPPORT_STATUS_LABELS,
  getAdminTicket, getTicketAudit, listAdminTickets, replyAsAdmin, updateTicketStatus,
} from '../../lib/supportApi';
import { useToast } from '../../context/ToastContext';
import { ConfirmModal, EmptyState } from '../../components/ui';
import { PageHead, Panel, TinyBadge } from '../pro/ui';

/* ---------- Constantes d'affichage ---------- */

const FILTRES_STATUT = [
  { id: '', label: 'Tous' },
  { id: 'ouvert', label: 'Ouverts' },
  { id: 'traite', label: 'Traités' },
  { id: 'clos', label: 'Clos' },
];

const FILTRES_ROLE = [
  { id: '', label: 'Tous les rôles' },
  { id: 'particulier', label: 'Particuliers' },
  { id: 'vendeur_pro', label: 'Vendeurs Pro' },
  { id: 'livreur', label: 'Livreurs' },
];

const ROLES_LABEL = {
  particulier: 'Particulier',
  vendeur_pro: 'Vendeur Pro',
  livreur: 'Livreur',
};

/** Transitions autorisées côté service (SupportService::changerStatut). */
const TRANSITIONS = {
  ouvert: ['traite', 'clos'],
  traite: ['clos', 'ouvert'],
  clos: [],
};

function categorieLabel(value) {
  return SUPPORT_CATEGORIES.find((c) => c.value === value)?.label ?? value;
}

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '—';
  return new Intl.DateTimeFormat('fr-FR', {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
  }).format(d);
}

function backendMessage(err, fallback) {
  const payload = err?.response?.data;
  if (payload?.errors) return Object.values(payload.errors).flat().join(' · ');
  return payload?.message ?? fallback;
}

/* ---------- Badges ---------- */

function StatutBadge({ statut }) {
  const tones = { ouvert: 'dark', traite: 'amber', clos: 'gray' };
  const meta = SUPPORT_STATUS_LABELS[statut] ?? { label: statut };
  return <TinyBadge tone={tones[statut] ?? 'gray'}>{meta.label}</TinyBadge>;
}

function PrioriteBadge({ priorite }) {
  if (priorite !== 'haute') return null;
  return <TinyBadge tone="red"><ShieldAlert size={14} aria-hidden="true" /> Haute</TinyBadge>;
}

/* ---------- Squelettes ---------- */

function TicketsSkeleton() {
  return (
    <div className="space-y-2" aria-hidden="true">
      {[0, 1, 2, 3].map((i) => (
        <div key={i} className="rounded-[5px] bg-djassa-cloud p-4">
          <div className="skeleton h-4 w-1/2" />
          <div className="mt-2 flex gap-2">
            <div className="skeleton h-5 w-16 rounded-[5px]" />
            <div className="skeleton h-5 w-20 rounded-[5px]" />
          </div>
        </div>
      ))}
      <span className="sr-only">Chargement des tickets…</span>
    </div>
  );
}

/* ---------- Détail d'un ticket ---------- */

function TicketDetail({ ticketId, onClose }) {
  const queryClient = useQueryClient();
  const toast = useToast();
  const [texte, setTexte] = useState('');
  const [confirmation, setConfirmation] = useState(null);

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['support', 'admin', 'ticket', ticketId],
    queryFn: () => getAdminTicket(ticketId),
    retry: false,
  });

  const { data: auditData } = useQuery({
    queryKey: ['support', 'admin', 'audit', ticketId],
    queryFn: () => getTicketAudit(ticketId),
    retry: false,
  });

  const ticket = data?.data ?? null;
  const messages = ticket?.messages ?? [];
  const audit = auditData?.data ?? [];

  const invalider = () => {
    queryClient.invalidateQueries({ queryKey: ['support', 'admin'] });
  };

  const reponse = useMutation({
    mutationFn: (message) => replyAsAdmin(ticketId, message),
    onSuccess: () => {
      setTexte('');
      invalider();
      queryClient.invalidateQueries({ queryKey: ['support', 'admin', 'ticket', ticketId] });
      queryClient.invalidateQueries({ queryKey: ['support', 'admin', 'audit', ticketId] });
      toast.success('Réponse envoyée au demandeur');
    },
    onError: (e) => toast.error(backendMessage(e, "La réponse n'a pas pu être envoyée.")),
  });

  const changementStatut = useMutation({
    mutationFn: (statut) => updateTicketStatus(ticketId, statut),
    onSuccess: (payload) => {
      invalider();
      queryClient.invalidateQueries({ queryKey: ['support', 'admin', 'ticket', ticketId] });
      queryClient.invalidateQueries({ queryKey: ['support', 'admin', 'audit', ticketId] });
      toast.success(`Ticket ${payload?.data?.statut ?? ''}`);
    },
    onError: (e) => toast.error(backendMessage(e, "Le statut n'a pas pu être changé.")),
  });

  const transitions = TRANSITIONS[ticket?.statut] ?? [];

  if (isLoading) {
    return <Panel title="Ticket"><div className="skeleton h-40 w-full rounded-[5px]" /></Panel>;
  }

  if (isError) {
    return (
      <Panel title="Ticket">
        <div role="alert" className="flex items-start gap-3">
          <AlertTriangle size={24} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
          <div>
            <p className="font-display font-bold text-neutral-900">
              {error?.response?.status === 404 ? "Ce ticket n'existe pas." : 'Le service client est indisponible.'}
            </p>
            <button type="button" onClick={onClose} className="btn-outline btn-sm mt-4">Revenir à la file</button>
          </div>
        </div>
      </Panel>
    );
  }

  return (
    <div className="space-y-4">
      <Panel>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h2 className="font-display text-lg font-bold tracking-tight text-neutral-900">{ticket?.sujet}</h2>
            <p className="mt-1 font-sans text-sm text-neutral-500">
              {ROLES_LABEL[ticket?.demandeur_role] ?? ticket?.demandeur_role} · {categorieLabel(ticket?.categorie)}
              {' · '}Demandé le {formatDate(ticket?.created_at)}
            </p>
          </div>
          <div className="flex shrink-0 items-center gap-2">
            <StatutBadge statut={ticket?.statut} />
            <PrioriteBadge priorite={ticket?.priorite} />
            <button type="button" onClick={onClose} className="btn-ghost text-sm">Fermer</button>
          </div>
        </div>

        {ticket?.reference_metier && (
          <p className="mt-3 rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-sans text-sm text-neutral-700">
            Référence : <span className="font-bold">{ticket.reference_metier}</span>
          </p>
        )}

        {/* Marqueur d'arbitrage : le support ne bouge jamais les fonds, l'admin tranche. */}
        {ticket?.marqueur_arbitrage && (
          <div role="status" className="mt-3 flex items-start gap-2.5 rounded-[5px] bg-amber-50 px-4 py-3">
            <ShieldAlert size={20} className="mt-0.5 shrink-0 text-amber-700" aria-hidden="true" />
            <p className="font-sans text-sm leading-relaxed text-amber-900">{ticket.marqueur_arbitrage}</p>
          </div>
        )}

        {transitions.length > 0 && (
          <div className="mt-4 flex flex-wrap gap-2">
            {transitions.map((statut) => (
              <button
                key={statut}
                type="button"
                onClick={() => setConfirmation(statut)}
                disabled={changementStatut.isPending}
                className="btn-outline btn-sm"
              >
                {statut === 'clos' ? 'Clore le ticket' : statut === 'traite' ? 'Marquer comme traité' : 'Rouvrir le ticket'}
              </button>
            ))}
          </div>
        )}
      </Panel>

      <Panel title="Fil de la demande" hint={`${messages.length} message${messages.length > 1 ? 's' : ''}`}>
        {messages.length === 0 ? (
          <p className="font-sans text-sm text-neutral-500">Aucun message.</p>
        ) : (
          <ul className="space-y-4">
            {messages.map((m) => {
              const estAdmin = m.auteur_type === 'admin';
              return (
                <li key={m.id} className={`flex gap-3 ${estAdmin ? '' : 'flex-row-reverse'}`}>
                  <span
                    className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-white ${estAdmin ? 'bg-djassa-black' : 'bg-djassa-red'}`}
                    aria-hidden="true"
                  >
                    {estAdmin ? <Headset size={18} /> : <UserRound size={18} />}
                  </span>
                  <div className={`max-w-[85%] ${estAdmin ? '' : 'text-right'}`}>
                    <p className="font-sans text-xs font-bold uppercase tracking-wide text-neutral-500">
                      {estAdmin ? 'Service client' : ROLES_LABEL[m.auteur_role] ?? m.auteur_role} · {formatDate(m.created_at)}
                    </p>
                    <p className={`mt-1 inline-block rounded-[5px] px-4 py-3 text-left font-sans text-sm leading-relaxed ${
                      estAdmin ? 'bg-djassa-cloud text-neutral-900' : 'bg-djassa-red text-white'
                    }`}>
                      {m.contenu}
                    </p>
                  </div>
                </li>
              );
            })}
          </ul>
        )}

        {ticket?.statut === 'clos' ? (
          <p className="mt-5 flex items-center gap-2 rounded-[5px] bg-djassa-cloud px-4 py-3 font-sans text-sm text-neutral-600">
            <Lock size={18} className="shrink-0" aria-hidden="true" />
            Ticket clos : rouvrez-le pour répondre.
          </p>
        ) : (
          <form
            className="mt-5 border-t border-[rgba(18,18,18,0.08)] pt-5"
            onSubmit={(e) => {
              e.preventDefault();
              const contenu = texte.trim();
              if (contenu) reponse.mutate(contenu);
            }}
          >
            <label htmlFor="admin-support-reponse" className="label">Répondre au demandeur</label>
            <textarea
              id="admin-support-reponse"
              value={texte}
              onChange={(e) => setTexte(e.target.value)}
              rows={4}
              maxLength={5000}
              placeholder="Votre réponse est envoyée au demandeur (e-mail + notification in-app)."
              className="input resize-y"
            />
            <button type="submit" disabled={reponse.isPending || !texte.trim()} className="btn-red mt-3">
              {reponse.isPending
                ? <><Loader2 size={18} className="animate-spin" aria-hidden="true" /> Envoi…</>
                : <><Send size={18} aria-hidden="true" /> Envoyer la réponse</>}
            </button>
          </form>
        )}
      </Panel>

      <Panel title="Journal d'audit" hint="Actions tracées, non modifiables">
        {audit.length === 0 ? (
          <p className="font-sans text-sm text-neutral-500">Aucune action journalisée.</p>
        ) : (
          <ul className="space-y-2">
            {audit.map((a) => (
              <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 rounded-[5px] bg-djassa-cloud px-3 py-2">
                <span className="font-sans text-sm font-semibold text-neutral-800">{a.action}</span>
                <span className="font-sans text-xs text-neutral-500">{a.actor_role} · {formatDate(a.created_at)}</span>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      <ConfirmModal
        open={confirmation !== null}
        title={confirmation === 'clos' ? 'Clore ce ticket ?' : 'Changer le statut du ticket ?'}
        message={
          confirmation === 'clos'
            ? 'Le demandeur ne pourra plus répondre dans ce fil. Vous pourrez le rouvrir si nécessaire.'
            : 'Le demandeur sera informé du nouveau statut.'
        }
        confirmLabel={confirmation === 'clos' ? 'Clore le ticket' : 'Confirmer'}
        tone={confirmation === 'clos' ? 'danger' : 'normal'}
        loading={changementStatut.isPending}
        onCancel={() => setConfirmation(null)}
        onConfirm={() => {
          const cible = confirmation;
          setConfirmation(null);
          if (cible) changementStatut.mutate(cible);
        }}
      />
    </div>
  );
}

/* ---------- Page ---------- */

export default function AdminSupport() {
  const [statut, setStatut] = useState('');
  const [categorie, setCategorie] = useState('');
  const [role, setRole] = useState('');
  const [ticketOuvert, setTicketOuvert] = useState(null);

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['support', 'admin', 'tickets', { statut, categorie, role }],
    queryFn: () => listAdminTickets({ page: 1, statut, categorie, role }),
    retry: false,
  });

  const tickets = useMemo(() => data?.data ?? [], [data]);

  if (ticketOuvert) {
    return (
      <div className="space-y-4">
        <button type="button" onClick={() => setTicketOuvert(null)} className="btn-ghost text-sm">
          ← Retour à la file des tickets
        </button>
        <TicketDetail ticketId={ticketOuvert} onClose={() => setTicketOuvert(null)} />
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <PageHead
        eyebrow="Service client"
        title="Tickets de support"
        subtitle="Demandes ouvertes par les particuliers, vendeurs Pro et livreurs. Chaque action est journalisée."
      />

      <Panel title="File des tickets" hint={`${tickets.length} ticket${tickets.length > 1 ? 's' : ''} sur cette page`}>
        <div className="mb-4 flex flex-wrap gap-2">
          {FILTRES_STATUT.map((f) => (
            <button
              key={f.id || 'tous'}
              type="button"
              onClick={() => setStatut(f.id)}
              className={statut === f.id ? 'pill-active' : 'pill-idle'}
            >
              {f.label}
            </button>
          ))}
        </div>

        <div className="grid gap-3 sm:grid-cols-2">
          <div>
            <label htmlFor="admin-support-categorie" className="label">Catégorie</label>
            <select id="admin-support-categorie" value={categorie} onChange={(e) => setCategorie(e.target.value)} className="input">
              <option value="">Toutes</option>
              {SUPPORT_CATEGORIES.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="admin-support-role" className="label">Rôle du demandeur</label>
            <select id="admin-support-role" value={role} onChange={(e) => setRole(e.target.value)} className="input">
              {FILTRES_ROLE.map((r) => <option key={r.id || 'tous'} value={r.id}>{r.label}</option>)}
            </select>
          </div>
        </div>

        <div className="mt-5">
          {isLoading && <TicketsSkeleton />}

          {isError && (
            <div role="alert" className="flex items-start gap-3 rounded-[5px] bg-djassa-red/10 px-4 py-3">
              <AlertTriangle size={20} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
              <p className="font-sans text-sm font-semibold text-neutral-900">
                {error?.response?.status === 403
                  ? "Accès réservé aux administrateurs."
                  : 'La file des tickets est momentanément indisponible.'}
              </p>
            </div>
          )}

          {!isLoading && !isError && tickets.length === 0 && (
            <EmptyState
              art="message"
              title="Aucun ticket"
              hint="Aucune demande ne correspond à ces filtres."
              icon={Inbox}
            />
          )}

          {!isLoading && !isError && tickets.length > 0 && (
            <ul className="space-y-2">
              {tickets.map((t) => (
                <li key={t.id}>
                  <button
                    type="button"
                    onClick={() => setTicketOuvert(t.id)}
                    className="flex w-full items-center gap-3 rounded-[5px] bg-djassa-cloud p-4 text-left transition hover:bg-djassa-gray/20"
                  >
                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-[5px] bg-white text-djassa-black/60" aria-hidden="true">
                      <Ticket size={20} />
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-display font-bold text-neutral-900">{t.sujet}</span>
                      <span className="mt-1 flex flex-wrap items-center gap-2">
                        <StatutBadge statut={t.statut} />
                        <PrioriteBadge priorite={t.priorite} />
                        <TinyBadge tone="outline">{ROLES_LABEL[t.demandeur_role] ?? t.demandeur_role}</TinyBadge>
                        <span className="font-sans text-xs text-neutral-500">{categorieLabel(t.categorie)}</span>
                      </span>
                    </span>
                    <span className="hidden shrink-0 font-sans text-xs text-neutral-500 sm:block">{formatDate(t.created_at)}</span>
                    <ChevronRight size={20} className="shrink-0 text-neutral-400" aria-hidden="true" />
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      </Panel>

      <p className="flex items-start gap-2 font-sans text-xs leading-relaxed text-neutral-500">
        <Clock size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
        Une réponse admin fait passer le ticket de « Ouvert » à « Traité » et notifie le demandeur par e-mail et dans l'application.
        {' '}
        <MessageSquare size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
        Le support ne déplace jamais de fonds : tout arbitrage financier passe par le workflow escrow de l'administration.
      </p>
    </div>
  );
}
