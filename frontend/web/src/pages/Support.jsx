import { useCallback, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle, CheckCircle2, ChevronRight, Clock, Headset, Inbox, LifeBuoy,
  Loader2, Lock, MessageSquare, Send, ShieldAlert, Ticket,
} from 'lucide-react';
import {
  SUPPORT_CATEGORIES, SUPPORT_PRIORITIES, SUPPORT_STATUS_LABELS,
  createTicket, getMyTicket, listMyTickets, replyToMyTicket,
} from '../lib/supportApi';
import { useAuth } from '../context/AuthContext';
import { supportContactParts } from '../lib/supportContact';
import { EmptyState } from '../components/ui';

/* ---------- Petits composants de présentation ---------- */

const STATUT_TONES = {
  ouvert: 'bg-djassa-red text-white',
  traite: 'bg-djassa-black text-white',
  clos: 'bg-djassa-gray/30 text-djassa-black/70',
};

function StatutBadge({ statut }) {
  const meta = SUPPORT_STATUS_LABELS[statut] ?? { label: statut };
  return (
    <span className={`inline-flex items-center gap-1 rounded-[5px] px-2.5 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide ${STATUT_TONES[statut] ?? STATUT_TONES.clos}`}>
      {statut === 'clos' ? <CheckCircle2 size={14} aria-hidden="true" /> : <Clock size={14} aria-hidden="true" />}
      {meta.label}
    </span>
  );
}

function PrioriteBadge({ priorite }) {
  if (priorite !== 'haute') return null;
  return (
    <span className="inline-flex items-center gap-1 rounded-[5px] bg-djassa-red/10 px-2.5 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-djassa-red">
      <ShieldAlert size={14} aria-hidden="true" /> Priorité haute
    </span>
  );
}

function formatDate(iso) {
  if (!iso) return '—';
  try {
    return new Intl.DateTimeFormat('fr-FR', {
      day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    }).format(new Date(iso));
  } catch {
    return '—';
  }
}

/* ---------- Squelettes (jamais de spinner nu) ---------- */

function TicketListSkeleton() {
  return (
    <div className="space-y-3" aria-hidden="true">
      {[0, 1, 2].map((i) => (
        <div key={i} className="rounded-[5px] bg-white p-4 shadow-card">
          <div className="skeleton h-4 w-2/3" />
          <div className="mt-3 flex gap-2">
            <div className="skeleton h-6 w-20 rounded-[5px]" />
            <div className="skeleton h-6 w-24 rounded-[5px]" />
          </div>
          <div className="mt-3 skeleton h-3 w-1/2" />
        </div>
      ))}
      <span className="sr-only">Chargement des tickets…</span>
    </div>
  );
}

function ConversationSkeleton() {
  return (
    <div className="space-y-4 py-4" aria-hidden="true">
      <div className="flex gap-3">
        <div className="skeleton h-9 w-9 shrink-0 rounded-full" />
        <div className="flex-1 space-y-2">
          <div className="skeleton h-3 w-1/4" />
          <div className="skeleton h-3 w-4/5" />
        </div>
      </div>
      <div className="flex gap-3">
        <div className="skeleton h-9 w-9 shrink-0 rounded-full" />
        <div className="flex-1 space-y-2">
          <div className="skeleton h-3 w-1/4" />
          <div className="skeleton h-3 w-3/5" />
        </div>
      </div>
      <span className="sr-only">Chargement de la conversation…</span>
    </div>
  );
}

/* ---------- Formulaire de création ---------- */

function NouveauTicketForm({ onCreated }) {
  const [categorie, setCategorie] = useState('probleme_commande');
  const [sujet, setSujet] = useState('');
  const [message, setMessage] = useState('');
  const [priorite, setPriorite] = useState('normale');
  const [reference, setReference] = useState('');
  const [erreur, setErreur] = useState(null);

  const mutation = useMutation({
    mutationFn: createTicket,
    onSuccess: (payload) => {
      setErreur(null);
      setSujet('');
      setMessage('');
      setReference('');
      setPriorite('normale');
      onCreated?.(payload?.data ?? null);
    },
    onError: (e) => {
      const champs = e?.response?.data?.errors;
      if (champs) {
        const premier = Object.values(champs).flat?.()[0] ?? Object.values(champs)[0];
        setErreur(String(premier));
      } else {
        setErreur(e?.response?.data?.message ?? "Votre demande n'a pas pu être envoyée. Réessayez.");
      }
    },
  });

  const envoyer = (e) => {
    e.preventDefault();
    setErreur(null);
    mutation.mutate({
      categorie,
      sujet: sujet.trim(),
      message: message.trim(),
      priorite,
      ...(reference.trim() ? { reference_metier: reference.trim() } : {}),
    });
  };

  return (
    <form onSubmit={envoyer} className="rounded-[5px] bg-white p-5 shadow-card sm:p-6" noValidate>
      <h2 className="font-spacegrotesk text-xl font-extrabold tracking-tight text-djassa-black">Ouvrir une demande</h2>
      <p className="mt-1 text-sm leading-relaxed text-djassa-black/60">
        Notre équipe répond dans le fil de la demande. Vous recevez aussi un accusé de réception par e-mail.
      </p>

      {erreur && (
        <div role="alert" className="mt-4 flex items-start gap-2.5 rounded-[5px] bg-djassa-red/10 px-4 py-3">
          <AlertTriangle size={20} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
          <p className="text-sm font-semibold text-djassa-black">{erreur}</p>
        </div>
      )}

      <div className="mt-5 grid gap-4 sm:grid-cols-2">
        <div>
          <label htmlFor="support-categorie" className="label">Catégorie</label>
          <select id="support-categorie" value={categorie} onChange={(e) => setCategorie(e.target.value)} className="input">
            {SUPPORT_CATEGORIES.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
          </select>
        </div>
        <div>
          <label htmlFor="support-priorite" className="label">Priorité</label>
          <select id="support-priorite" value={priorite} onChange={(e) => setPriorite(e.target.value)} className="input">
            {SUPPORT_PRIORITIES.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
          </select>
        </div>
      </div>

      <div className="mt-4">
        <label htmlFor="support-sujet" className="label">Sujet</label>
        <input
          id="support-sujet"
          value={sujet}
          onChange={(e) => setSujet(e.target.value)}
          required
          minLength={3}
          maxLength={180}
          placeholder="Résumez votre problème en une phrase"
          className="input"
        />
      </div>

      <div className="mt-4">
        <label htmlFor="support-message" className="label">Message</label>
        <textarea
          id="support-message"
          value={message}
          onChange={(e) => setMessage(e.target.value)}
          required
          minLength={10}
          maxLength={5000}
          rows={5}
          placeholder="Décrivez la situation : date, article concerné, ce que vous avez déjà essayé."
          className="input resize-y"
        />
        <p className="mt-1.5 text-xs text-djassa-black/50">
          Ne communiquez jamais votre code PIN ni vos informations de paiement.
        </p>
      </div>

      <div className="mt-4">
        <label htmlFor="support-reference" className="label">Référence (facultatif)</label>
        <input
          id="support-reference"
          value={reference}
          onChange={(e) => setReference(e.target.value)}
          maxLength={191}
          placeholder="N° de commande, de transaction ou de livraison"
          className="input"
        />
      </div>

      <button
        type="submit"
        disabled={mutation.isPending}
        className="btn-red mt-6 w-full sm:w-auto"
      >
        {mutation.isPending
          ? <><Loader2 size={18} className="animate-spin" aria-hidden="true" /> Envoi…</>
          : <><Send size={18} aria-hidden="true" /> Envoyer la demande</>}
      </button>
    </form>
  );
}

/* ---------- Fil de conversation d'un ticket ---------- */

function TicketConversation({ ticketId, onClose }) {
  const queryClient = useQueryClient();

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['support', 'ticket', ticketId],
    queryFn: () => getMyTicket(ticketId),
    retry: false,
  });

  const ticket = data?.data ?? null;
  const messages = ticket?.messages ?? [];

  const reponse = useMutation({
    mutationFn: (message) => replyToMyTicket(ticketId, message),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['support', 'ticket', ticketId] });
      queryClient.invalidateQueries({ queryKey: ['support', 'tickets'] });
    },
  });

  const [texte, setTexte] = useState('');
  const clos = ticket?.statut === 'clos';

  const envoyer = (e) => {
    e.preventDefault();
    const contenu = texte.trim();
    if (!contenu) return;
    reponse.mutate(contenu, {
      onSuccess: () => setTexte(''),
    });
  };

  if (isLoading) return <div className="rounded-[5px] bg-white p-5 shadow-card"><ConversationSkeleton /></div>;

  if (isError) {
    const statut = error?.response?.status;
    const message = statut === 404
      ? "Ce ticket n'existe pas ou n'est pas le vôtre."
      : statut === 403
        ? "Ce ticket ne vous appartient pas."
        : "Le service client est momentanément indisponible. Réessayez.";
    return (
      <div role="alert" className="rounded-[5px] bg-white p-6 shadow-card">
        <div className="flex items-start gap-3">
          <AlertTriangle size={24} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
          <div>
            <p className="font-spacegrotesk font-extrabold text-djassa-black">{message}</p>
            <button type="button" onClick={onClose} className="btn-outline btn-sm mt-4">Revenir à la liste</button>
          </div>
        </div>
      </div>
    );
  }

  return (
    <section className="rounded-[5px] bg-white shadow-card" aria-label="Conversation du ticket">
      <header className="flex flex-wrap items-start justify-between gap-3 border-b border-[rgba(18,18,18,0.08)] px-5 py-4">
        <div className="min-w-0">
          <h2 className="font-spacegrotesk text-lg font-extrabold leading-tight text-djassa-black">{ticket?.sujet}</h2>
          <p className="mt-1 text-xs text-djassa-black/55">Ouvert le {formatDate(ticket?.created_at)}</p>
        </div>
        <div className="flex shrink-0 items-center gap-2">
          <StatutBadge statut={ticket?.statut} />
          <button type="button" onClick={onClose} className="btn-ghost text-sm">Fermer</button>
        </div>
      </header>

      {ticket?.reference_metier && (
        <p className="border-b border-[rgba(18,18,18,0.08)] bg-djassa-cloud px-5 py-2.5 text-xs text-djassa-black/70">
          Référence : <span className="font-semibold text-djassa-black">{ticket.reference_metier}</span>
        </p>
      )}

      <div className="max-h-[52vh] space-y-4 overflow-y-auto px-5 py-4">
        {messages.map((m) => {
          const estMoi = m.auteur_type === 'demandeur';
          return (
            <div key={m.id} className={`flex gap-3 ${estMoi ? 'flex-row-reverse' : ''}`}>
              <span
                className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-white ${estMoi ? 'bg-djassa-red' : 'bg-djassa-black'}`}
                aria-hidden="true"
              >
                {estMoi ? <UserGlyph /> : <Headset size={18} />}
              </span>
              <div className={`max-w-[85%] ${estMoi ? 'text-right' : ''}`}>
                <p className="text-xs font-bold uppercase tracking-wide text-djassa-black/50">
                  {estMoi ? 'Vous' : 'Service client'} · {formatDate(m.created_at)}
                </p>
                <div className={`mt-1 inline-block rounded-[5px] px-4 py-3 text-left text-sm leading-relaxed ${
                  estMoi ? 'bg-djassa-red text-white' : 'bg-djassa-cloud text-djassa-black'
                }`}>
                  {m.contenu}
                </div>
              </div>
            </div>
          );
        })}
      </div>

      <div className="border-t border-[rgba(18,18,18,0.08)] px-5 py-4">
        {clos ? (
          <p className="flex items-center gap-2 rounded-[5px] bg-djassa-cloud px-4 py-3 text-sm text-djassa-black/70">
            <Lock size={18} className="shrink-0" aria-hidden="true" />
            Ce ticket est clos. Ouvrez une nouvelle demande si besoin.
          </p>
        ) : (
          <form onSubmit={envoyer}>
            <label htmlFor="support-reponse" className="sr-only">Votre réponse</label>
            <textarea
              id="support-reponse"
              value={texte}
              onChange={(e) => setTexte(e.target.value)}
              rows={3}
              maxLength={5000}
              placeholder="Répondez au service client…"
              className="input resize-y"
            />
            {reponse.isError && (
              <p role="alert" className="mt-2 flex items-center gap-1.5 text-sm font-semibold text-djassa-black">
                <AlertTriangle size={16} className="shrink-0 text-djassa-red" aria-hidden="true" />
                Votre réponse n'a pas pu être envoyée.
              </p>
            )}
            <button type="submit" disabled={reponse.isPending || !texte.trim()} className="btn-red mt-3">
              {reponse.isPending
                ? <><Loader2 size={18} className="animate-spin" aria-hidden="true" /> Envoi…</>
                : <><Send size={18} aria-hidden="true" /> Envoyer</>}
            </button>
          </form>
        )}
      </div>
    </section>
  );
}

/** Glyphé utilisateur (pas d'icône Lucide pour un avatar générique). */
function UserGlyph() {
  return (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
      <circle cx="12" cy="8" r="4" />
      <path d="M4 20a8 8 0 0 1 16 0" />
    </svg>
  );
}

/* ---------- Page ---------- */

export default function Support() {
  const { user } = useAuth();
  const queryClient = useQueryClient();
  const [ticketOuvert, setTicketOuvert] = useState(null);

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['support', 'tickets'],
    queryFn: () => listMyTickets({ page: 1 }),
    retry: false,
  });

  const tickets = useMemo(() => data?.data ?? [], [data]);
  const contacts = useMemo(() => supportContactParts(), []);

  const apresCreation = useCallback(() => {
    queryClient.invalidateQueries({ queryKey: ['support', 'tickets'] });
  }, [queryClient]);

  const statutErreur = error?.response?.status;
  const messageErreur = statutErreur === 403
    ? "Vous n'avez pas accès à l'espace service client."
    : statutErreur === 401
      ? 'Votre session a expiré. Reconnectez-vous.'
      : 'Le service client est momentanément indisponible. Réessayez dans un instant.';

  return (
    <div className="mx-auto w-full max-w-5xl px-4 pb-16 pt-6 sm:px-6 lg:pt-8">
      <header className="flex items-start gap-3">
        <span className="flex h-12 w-12 shrink-0 items-center justify-center rounded-[5px] bg-djassa-red text-white" aria-hidden="true">
          <LifeBuoy size={24} />
        </span>
        <div className="min-w-0">
          <h1 className="font-spacegrotesk text-2xl font-extrabold tracking-tight text-djassa-black sm:text-3xl">
            Service client
          </h1>
          <p className="mt-1 text-sm leading-relaxed text-djassa-black/65">
            {user?.role === 'vendeur_pro'
              ? 'Une question sur votre boutique, une commande ou un paiement ? Écrivez-nous.'
              : user?.role === 'livreur'
                ? 'Un problème de livraison ou de mission ? Écrivez-nous.'
                : 'Un problème avec une commande, une livraison ou un paiement ? Écrivez-nous.'}
          </p>
        </div>
      </header>

      {ticketOuvert ? (
        <div className="mt-6">
          <TicketConversation ticketId={ticketOuvert} onClose={() => setTicketOuvert(null)} />
        </div>
      ) : (
        <div className="mt-6 grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
          <section aria-label="Mes demandes">
            <h2 className="section-title">Mes demandes</h2>
            <div className="mt-3">
              {isLoading && <TicketListSkeleton />}

              {isError && (
                <div role="alert" className="rounded-[5px] bg-white p-5 shadow-card">
                  <div className="flex items-start gap-3">
                    <AlertTriangle size={24} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
                    <div>
                      <p className="font-spacegrotesk font-extrabold text-djassa-black">{messageErreur}</p>
                      <button
                        type="button"
                        onClick={() => queryClient.invalidateQueries({ queryKey: ['support', 'tickets'] })}
                        className="btn-outline btn-sm mt-4"
                      >
                        Réessayer
                      </button>
                    </div>
                  </div>
                </div>
              )}

              {!isLoading && !isError && tickets.length === 0 && (
                <div className="rounded-[5px] bg-white shadow-card">
                  <EmptyState
                    art="message"
                    title="Aucune demande pour l'instant"
                    hint="Ouvrez une demande, notre équipe vous répondra dans le fil de la conversation."
                    action={(
                      <button type="button" onClick={() => document.getElementById('support-sujet')?.focus()} className="btn-red btn-sm">
                        <MessageSquare size={18} aria-hidden="true" /> Ouvrir une demande
                      </button>
                    )}
                  />
                </div>
              )}

              {!isLoading && !isError && tickets.length > 0 && (
                <ul className="space-y-3">
                  {tickets.map((t) => (
                    <li key={t.id}>
                      <button
                        type="button"
                        onClick={() => setTicketOuvert(t.id)}
                        className="flex w-full items-center gap-3 rounded-[5px] bg-white p-4 text-left shadow-card transition hover:bg-djassa-cloud"
                      >
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-[5px] bg-djassa-cloud text-djassa-black/70" aria-hidden="true">
                          <Ticket size={20} />
                        </span>
                        <span className="min-w-0 flex-1">
                          <span className="block truncate font-spacegrotesk font-extrabold text-djassa-black">{t.sujet}</span>
                          <span className="mt-1 flex flex-wrap items-center gap-2">
                            <StatutBadge statut={t.statut} />
                            <PrioriteBadge priorite={t.priorite} />
                            <span className="text-xs text-djassa-black/50">{formatDate(t.created_at)}</span>
                          </span>
                        </span>
                        <ChevronRight size={20} className="shrink-0 text-djassa-black/40" aria-hidden="true" />
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </section>

          <section aria-label="Nouvelle demande">
            <NouveauTicketForm onCreated={apresCreation} />
          </section>
        </div>
      )}

      <p className="mt-10 flex items-start gap-2 text-xs leading-relaxed text-djassa-black/50">
        <Inbox size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
        Une demande concerne votre compte Djassa Online. Pour tout paiement, nos fonds restent protégés par le séquestre
        jusqu'à la remise effective de l'objet.
        {' '}
        <Link to="/cgu" className="font-semibold text-djassa-black/70 underline">Consulter les CGU</Link>
      </p>

      {/* Coordonnées publiées : affichées uniquement si l'équipe les a renseignées
          dans VITE_SUPPORT_EMAIL / VITE_SUPPORT_PHONE / VITE_SUPPORT_ADDRESS. */}
      {contacts.length > 0 && (
        <section className="mt-6 rounded-[5px] bg-white p-5 shadow-card" aria-label="Coordonnées du service client">
          <h2 className="font-spacegrotesk text-base font-extrabold text-djassa-black">Joindre le service client</h2>
          <ul className="mt-3 space-y-2">
            {contacts.map((c) => (
              <li key={c.type} className="flex items-center gap-2 text-sm text-djassa-black/75">
                {c.href ? (
                  <a href={c.href} className="font-semibold text-djassa-black underline underline-offset-2 hover:text-djassa-red">{c.value}</a>
                ) : (
                  <span className="font-semibold text-djassa-black">{c.value}</span>
                )}
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  );
}
