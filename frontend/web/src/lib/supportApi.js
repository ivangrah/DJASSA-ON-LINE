/**
 * Client du service client (tickets de support).
 *
 * Deux espaces distincts, deux endpoints distincts :
 *  - espace demandeur : particulier, vendeur_pro, livreur
 *  - back-office : rôle admin uniquement
 *
 * Le contrôle d'accès réel est fait côté service (notification-chat-service) :
 * l'API ne se fie jamais au rôle déclaré par le client. Le gateway injecte
 * X-User-Id / X-User-Role vérifiés.
 */
import { api } from './api';

/** Catégories communes — la liste fait foi dans le service (models/schemas/support_ticket.schema.json). */
export const SUPPORT_CATEGORIES = [
  { value: 'probleme_commande', label: 'Problème de commande' },
  { value: 'probleme_livraison', label: 'Problème de livraison' },
  { value: 'probleme_paiement', label: 'Problème de paiement' },
  { value: 'probleme_compte', label: 'Problème de compte' },
  { value: 'probleme_boutique', label: 'Problème de boutique' },
  { value: 'contestation_produit', label: 'Contestation produit' },
  { value: 'autre', label: 'Autre demande' },
];

export const SUPPORT_PRIORITIES = [
  { value: 'basse', label: 'Basse' },
  { value: 'normale', label: 'Normale' },
  { value: 'haute', label: 'Haute' },
];

export const SUPPORT_STATUS_LABELS = {
  ouvert: { label: 'Ouvert', tone: 'accent' },
  traite: { label: 'Traité', tone: 'neutral' },
  clos: { label: 'Clos', tone: 'muted' },
};

/* ---------- Espace demandeur ---------- */

export async function listMyTickets({ page = 1, statut } = {}) {
  const { data } = await api.get('/support/tickets', {
    params: { page, ...(statut ? { statut } : {}) },
  });
  return data;
}

export async function getMyTicket(id) {
  const { data } = await api.get(`/support/tickets/${id}`);
  return data;
}

export async function createTicket(payload) {
  const { data } = await api.post('/support/tickets', payload);
  return data;
}

export async function replyToMyTicket(id, message) {
  const { data } = await api.post(`/support/tickets/${id}/messages`, { message });
  return data;
}

/* ---------- Back-office admin ---------- */

export async function listAdminTickets({ page = 1, statut, categorie, role } = {}) {
  const { data } = await api.get('/admin/support/tickets', {
    params: {
      page,
      ...(statut ? { statut } : {}),
      ...(categorie ? { categorie } : {}),
      ...(role ? { role } : {}),
    },
  });
  return data;
}

export async function getAdminTicket(id) {
  const { data } = await api.get(`/admin/support/tickets/${id}`);
  return data;
}

export async function replyAsAdmin(id, message) {
  const { data } = await api.post(`/admin/support/tickets/${id}/messages`, { message });
  return data;
}

export async function updateTicketStatus(id, statut) {
  const { data } = await api.patch(`/admin/support/tickets/${id}/statut`, { statut });
  return data;
}

export async function getTicketAudit(id) {
  const { data } = await api.get(`/admin/support/tickets/${id}/audit`);
  return data;
}
