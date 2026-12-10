import { api } from './api';

/** Endpoints du Super Dashboard Admin (gateway :8080, role admin vérifié côté backend). */
export const adminApi = {
  users: (params) => api.get('/admin/users', { params }),
  createUser: (payload) => api.post('/admin/users', payload),
  grantAbonnement: (id, payload) => api.post(`/admin/users/${id}/abonnement`, payload),
  updateUser: (id, payload) => api.put(`/admin/users/${id}`, payload),
  deleteUser: (id) => api.delete(`/admin/users/${id}`),
  resetPassword: (id) => api.post(`/admin/users/${id}/reset-password`),
  profile: () => api.get('/admin/profile'),
  updateProfile: (payload) => api.patch('/admin/profile', payload),
  audit: (params) => api.get('/admin/audit', { params }),
  maintenance: () => api.get('/admin/maintenance'),
  setMaintenance: (payload) => api.post('/admin/maintenance', payload),
  offres: () => api.get('/admin/offres'),
  createOffre: (payload) => api.post('/admin/offres', payload),
  updateOffre: (id, payload) => api.put(`/admin/offres/${id}`, payload),
  deleteOffre: (id) => api.delete(`/admin/offres/${id}`),
  boutiques: (params) => api.get('/admin/catalog/boutiques', { params }),
  createBoutique: (payload) => api.post('/admin/catalog/boutiques', payload),
  updateBoutique: (id, payload) => api.put(`/admin/catalog/boutiques/${id}`, payload),
  deleteBoutique: (id) => api.delete(`/admin/catalog/boutiques/${id}`),
  finances: () => api.get('/admin/catalog/boutiques/finances'),
  campaigns: (params) => api.get('/admin/campaigns', { params }),
  estimateCampaign: (payload) => api.post('/admin/campaigns/estimate', payload),
  broadcast: (payload) => api.post('/admin/campaigns', payload),
  publicites: (params) => api.get('/admin/publicites', { params }),
  createPublicite: (payload) => api.post('/admin/publicites', payload),
  updatePublicite: (id, payload) => api.put(`/admin/publicites/${id}`, payload),
  deletePublicite: (id) => api.delete(`/admin/publicites/${id}`),
  togglePublicite: (id) => api.post(`/admin/publicites/${id}/toggle`),
  // Candidatures livreur (KYC) — auth admin vérifié par la gateway + service.
  // Les champs *_path ne sont jamais exposés ; les documents passent uniquement
  // par le stream privé document() ci-dessous (chaque consultation est auditée).
  livreurCandidatures: (params) => api.get('/admin/livreur/candidatures', { params }),
  livreurCandidature: (id) => api.get(`/admin/livreur/candidatures/${id}`),
  livreurCandidatureHistorique: (id) => api.get(`/admin/livreur/candidatures/${id}/historique`),
  approveLivreurCandidature: (id, payload = {}) => api.post(`/admin/livreur/candidatures/${id}/approve`, payload),
  rejectLivreurCandidature: (id, payload) => api.post(`/admin/livreur/candidatures/${id}/reject`, payload),
  livreurCandidatureDocument: (id, type) =>
    api.get(`/admin/livreur/candidatures/${id}/documents/${type}`, { responseType: 'blob' }),
  // Missions livreur — supervision admin (attribution automatique par le système).
  // Contrat gelé Lot 2 : GET paginé ?statut=, enveloppe {data, meta} des listes admin voisines.
  livreurMissions: (params) => api.get('/admin/livreur/missions', { params }),
  // Override exceptionnel journalisé (mission proposee uniquement, 409 sinon).
  assignerMission: (id, livreurId) => api.post(`/admin/livreur/missions/${id}/assigner`, { livreur_id: livreurId }),
  // Candidats classés résidence > zone > aucune (panneau override).
  livreurMissionCandidats: (params) => api.get('/admin/livreur/missions/candidats', { params }),
  createLivreurMission: (payload) => api.post('/admin/livreur/missions', payload),
};
