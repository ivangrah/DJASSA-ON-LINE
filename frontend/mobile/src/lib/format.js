/** Helpers FCFA / dates — version mobile */
import { Couleurs } from '../theme';

const FCFA = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 });

export function formatFCFA(value) {
  return `${FCFA.format(Math.round(Number(value ?? 0)))} FCFA`;
}

export function formatNumberFR(value) {
  return FCFA.format(Math.round(Number(value ?? 0)));
}

export function timeAgo(iso) {
  if (!iso) return '';
  const then = new Date(iso).getTime();
  const diff = Math.max(0, Date.now() - then);
  const min = 60000, h = 3600000, d = 86400000;
  if (diff < min) return "à l'instant";
  if (diff < h) return `il y a ${Math.floor(diff / min)} min`;
  if (diff < d) return `il y a ${Math.floor(diff / h)} h`;
  if (diff < 7 * d) return `il y a ${Math.floor(diff / d)} j`;
  return new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' });
}

export const CONDITION_LABELS = {
  neuf: 'Neuf',
  comme_neuf: 'Comme neuf',
  bon_etat: 'Bon état',
  usage: 'Usagé',
};

export const CONDITION_STYLES = {
  neuf: { bg: Couleurs.surface2, text: Couleurs.ink },
  comme_neuf: { bg: Couleurs.surface1, text: Couleurs.ink },
  bon_etat: { bg: Couleurs.surface1, text: Couleurs.ink },
  usage: { bg: Couleurs.surface1, text: Couleurs.slate },
};

export const CATEGORIES = [
  { key: '', label: 'Tous' },
  { key: 'Outillage', label: 'Outillage' },
  { key: 'High-Tech', label: 'High-Tech' },
  { key: 'Mode', label: 'Mode' },
  { key: 'Électroménager', label: 'Électroménager' },
  { key: 'Maison', label: 'Maison' },
  { key: 'Auto/Moto', label: 'Auto/Moto' },
];

export function flashCountdownLabel(iso) {
  if (!iso) return 'Terminée';
  const total = Math.max(0, Math.floor((new Date(iso).getTime() - Date.now()) / 1000));
  const h = String(Math.floor(total / 3600)).padStart(2, '0');
  const m = String(Math.floor((total % 3600) / 60)).padStart(2, '0');
  const s = String(total % 60).padStart(2, '0');
  return `${h}:${m}:${s}`;
}

export const ARTICLE_STATUS = {
  published: { label: 'En ligne', bg: Couleurs.surface1, text: Couleurs.success },
  reserved: { label: 'Réservé', bg: Couleurs.surface2, text: Couleurs.ink },
  sold: { label: 'Vendu', bg: Couleurs.black, text: Couleurs.white },
  archived: { label: 'Archivé', bg: Couleurs.surface1, text: Couleurs.slate },
  draft: { label: 'Brouillon', bg: Couleurs.surface1, text: Couleurs.slate },
};

/** Téléphone CI : chiffres après préfixe +225 (tolère espaces, points, tirets et préfixe tapé). */
export function phoneCIDigits(value) {
  let d = String(value ?? '').replace(/[\s.\-]/g, '');
  if (d.startsWith('+225')) d = d.slice(4);
  else if (d.startsWith('00225')) d = d.slice(5);
  else if (d.startsWith('225') && d.length === 13) d = d.slice(3);
  return d;
}

export function isValidPhoneCI(value) {
  return /^0[1-9]\d{8}$/.test(phoneCIDigits(value));
}

export function toPhoneCI(value) {
  const d = phoneCIDigits(value);
  return /^0[1-9]\d{8}$/.test(d) ? `+225${d}` : null;
}

export const ESCROW_STATUS = {
  initiated: { label: 'Initiée', bg: Couleurs.surface2, text: Couleurs.ink },
  held: { label: 'Fonds bloqués', bg: Couleurs.surface1, text: Couleurs.success },
  released: { label: 'Fonds libérés', bg: Couleurs.surface1, text: Couleurs.success },
  failed: { label: 'Échec', bg: Couleurs.surface1, text: Couleurs.red },
  refunded: { label: 'Remboursée', bg: Couleurs.surface1, text: Couleurs.slate },
};
