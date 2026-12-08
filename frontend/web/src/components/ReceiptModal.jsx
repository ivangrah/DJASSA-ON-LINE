import { useState } from 'react';
import { Download, LockKeyhole, Printer, ShieldCheck } from 'lucide-react';
import { Modal } from './ui';
import { downloadAuthenticated } from '../lib/api';
import { ESCROW_STATUS, formatFCFA } from '../lib/format';

/**
 * Reçu de transaction imprimable (web).
 *
 * Lit les champs réellement exposés par l'API escrow (montant_fcfa, statut,
 * geniuspay_ref, dates, mode_paiement, type) et, s'ils existent, les
 * enrichissements déjà consommés par le web (article, vendeur, acheteur,
 * boutique, frais…). Aucune donnée n'est inventée : une ligne n'apparaît que si
 * la valeur existe. Le PIN n'est jamais affiché.
 */

const TYPE_LABELS = { achat: 'Achat', troc_mixte: 'Troc avec soulte' };
const MODE_LABELS = { plateforme: 'Paiement en ligne (séquestre)', cod: 'Paiement à la remise' };

function amount(value) {
  if (value === null || value === undefined || value === '') return null;
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
}

function frDate(iso, withTime = false) {
  if (!iso) return null;
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return null;
  return d.toLocaleDateString('fr-FR', withTime
    ? { day: '2-digit', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }
    : { day: '2-digit', month: 'long', year: 'numeric' });
}

function Row({ label, children, mono = false }) {
  return (
    <div className="flex flex-wrap items-baseline gap-x-2">
      <dt className="text-xs uppercase tracking-wide text-djassa-black/55">{label}</dt>
      <dd className={`min-w-0 font-semibold text-djassa-black ${mono ? 'font-mono text-xs [overflow-wrap:anywhere]' : 'text-sm'}`}>{children}</dd>
    </div>
  );
}

export default function ReceiptModal({ open, onClose, tx }) {
  const [downloading, setDownloading] = useState(false);
  const [error, setError] = useState('');

  if (!tx) return null;

  const status = ESCROW_STATUS[tx.escrow_status ?? tx.statut] ?? {
    label: tx.escrow_status ?? tx.statut ?? 'Statut inconnu',
    cls: 'bg-djassa-cloud text-djassa-black/70',
  };
  const mainAmount = amount(tx.montant) ?? amount(tx.montant_fcfa) ?? amount(tx.montant_total);
  const prixProduit = amount(tx.prix_produit);
  const fraisEscrow = amount(tx.frais_escrow);
  const fraisOperateur = amount(tx.frais_operateur);
  const commission = amount(tx.commission);
  const total = amount(tx.montant_total);
  const hasBreakdown = [prixProduit, fraisEscrow, fraisOperateur, commission, total].some((v) => v !== null);
  const articleTitle = tx.article?.titre ?? tx.article_titre ?? null;
  const boutique = tx.boutique?.nom_boutique ?? null;
  const acheteur = tx.acheteur?.nom ?? tx.acheteur_nom ?? null;
  const vendeur = tx.vendeur?.nom ?? tx.vendeur_nom ?? null;
  const ref = tx.id ? String(tx.id) : null;
  const courteRef = ref ? `DJ-${ref.slice(0, 8).toUpperCase()}` : null;
  const type = tx.type ? TYPE_LABELS[tx.type] ?? tx.type : null;
  const mode = tx.mode_paiement ? MODE_LABELS[tx.mode_paiement] ?? tx.mode_paiement : null;
  const emis = frDate(tx.created_at, true);
  const bloque = frDate(tx.held_at);
  const libere = frDate(tx.released_at);
  const litige = frDate(tx.disputed_at);
  const remise = frDate(tx.rendez_vous_at, true);
  const canDownload = Boolean(tx.can_view_receipt && ref);

  const download = async () => {
    if (!canDownload || downloading) return;
    setError('');
    setDownloading(true);
    try {
      const kind = tx.role_utilisateur === 'vendeur' ? 'facture' : 'recu';
      await downloadAuthenticated(`/api/v1/transactions/${ref}/receipt`, `${kind}-djassa-${ref.slice(0, 8)}.pdf`);
    } catch {
      setError('Téléchargement indisponible pour cette transaction.');
    } finally {
      setDownloading(false);
    }
  };

  const footer = (
    <div className="receipt-no-print flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
      <button
        type="button"
        onClick={onClose}
        className="inline-flex min-h-[44px] items-center justify-center rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-xs font-extrabold text-djassa-black transition hover:bg-djassa-gray/40"
      >
        Fermer
      </button>
      <button
        type="button"
        onClick={() => window.print()}
        className="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-[5px] bg-djassa-black px-4 py-2.5 font-spacegrotesk text-xs font-extrabold text-white transition hover:bg-black"
      >
        <Printer size={16} aria-hidden="true" /> Imprimer
      </button>
      {canDownload && (
        <button
          type="button"
          onClick={download}
          disabled={downloading}
          className="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] px-4 py-2.5 font-spacegrotesk text-xs font-extrabold text-white transition hover:bg-[#5c0000] disabled:opacity-60"
        >
          <Download size={16} aria-hidden="true" /> {downloading ? 'Préparation…' : 'Télécharger le PDF'}
        </button>
      )}
    </div>
  );

  return (
    <Modal open={open} onClose={onClose} title="Reçu de transaction" footer={footer}>
      <div className="receipt-paper space-y-5">
        {/* En-tête marque + statut */}
        <header className="flex flex-wrap items-start justify-between gap-3">
          <div className="flex items-center gap-2.5">
            <img src="/images/logo-mark.svg" alt="" className="h-10 w-10 rounded-[5px] object-contain" />
            <div>
              <p className="font-spacegrotesk text-base font-extrabold tracking-tight text-djassa-black">Djassa Online</p>
              <p className="font-DM-Sans text-xs uppercase tracking-[0.16em] text-djassa-black/55">Reçu de transaction</p>
            </div>
          </div>
          <span className={`inline-flex items-center rounded-[5px] px-2.5 py-1 text-xs font-extrabold uppercase tracking-wide ${status.cls}`}>
            {status.label}
          </span>
        </header>

        {/* Références */}
        <dl className="grid grid-cols-1 gap-x-6 gap-y-1.5 rounded-[5px] bg-djassa-cloud px-3.5 py-3 sm:grid-cols-2">
          {courteRef && <Row label="Référence" mono>{courteRef}</Row>}
          {tx.geniuspay_ref && <Row label="Paiement" mono>{tx.geniuspay_ref}</Row>}
          {type && <Row label="Type">{type}</Row>}
          {mode && <Row label="Mode">{mode}</Row>}
          {emis && <Row label="Émis le">{emis}</Row>}
          {boutique && <Row label="Boutique">{boutique}</Row>}
        </dl>

        {/* Lignes de montant */}
        <table className="w-full border-collapse text-left">
          <caption className="sr-only">Détail des montants du reçu</caption>
          <thead>
            <tr className="font-spacegrotesk text-xs uppercase tracking-wide text-djassa-black/55">
              <th scope="col" className="py-2 pr-3 font-bold">Désignation</th>
              <th scope="col" className="py-2 text-right font-bold">Montant</th>
            </tr>
          </thead>
          <tbody className="font-DM-Sans text-sm text-djassa-black">
            {articleTitle && (
              <tr className="align-top">
                <th scope="row" className="py-2 pr-3 text-left font-normal">{articleTitle}</th>
                <td className="py-2 text-right tabular-nums">{prixProduit !== null ? formatFCFA(prixProduit) : ''}</td>
              </tr>
            )}
            {fraisEscrow !== null && (
              <tr className="align-top">
                <th scope="row" className="py-2 pr-3 text-left font-normal">Frais de sécurisation Djassa</th>
                <td className="py-2 text-right tabular-nums">{formatFCFA(fraisEscrow)}</td>
              </tr>
            )}
            {fraisOperateur !== null && (
              <tr className="align-top">
                <th scope="row" className="py-2 pr-3 text-left font-normal">Frais opérateur Mobile Money</th>
                <td className="py-2 text-right tabular-nums">{formatFCFA(fraisOperateur)}</td>
              </tr>
            )}
            {commission !== null && (
              <tr className="align-top">
                <th scope="row" className="py-2 pr-3 text-left font-normal">Commission Djassa</th>
                <td className="py-2 text-right tabular-nums">{formatFCFA(commission)}</td>
              </tr>
            )}
            {!hasBreakdown && (
              <tr className="align-top">
                <th scope="row" className="py-2 pr-3 text-left font-normal">Montant de la transaction</th>
                <td className="py-2 text-right tabular-nums">{mainAmount !== null ? formatFCFA(mainAmount) : 'Non communiqué'}</td>
              </tr>
            )}
          </tbody>
          {total !== null && (
            <tfoot>
              <tr className="font-spacegrotesk text-sm font-extrabold text-djassa-black">
                <th scope="row" className="py-2.5 pr-3 text-left">Total</th>
                <td className="py-2.5 text-right tabular-nums">{formatFCFA(total)}</td>
              </tr>
            </tfoot>
          )}
        </table>

        {/* Parties et remise */}
        {(acheteur || vendeur || tx.point_rendez_vous || remise) && (
          <dl className="space-y-1.5">
            {acheteur && <Row label="Acheteur">{acheteur}</Row>}
            {vendeur && <Row label="Vendeur">{vendeur}</Row>}
            {tx.point_rendez_vous && <Row label="Point de remise">{tx.point_rendez_vous}</Row>}
            {remise && <Row label="Remise prévue">{remise}</Row>}
          </dl>
        )}

        {/* Suivi du séquestre (dates réelles uniquement) */}
        {(bloque || libere || litige) && (
          <dl className="space-y-1.5">
            {bloque && <Row label="Fonds bloqués le">{bloque}</Row>}
            {libere && <Row label="Fonds libérés le">{libere}</Row>}
            {litige && <Row label="Litige ouvert le">{litige}</Row>}
          </dl>
        )}

        {/* Mentions légales */}
        <footer className="space-y-2 rounded-[5px] bg-djassa-cloud px-3.5 py-3 font-DM-Sans text-xs leading-relaxed text-djassa-black/70">
          <p className="flex items-start gap-2">
            <ShieldCheck size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
            <span>
              Reçu récapitulatif d’une transaction sécurisée par séquestre Mobile Money. Les fonds sont bloqués
              jusqu’à la remise validée, puis libérés au vendeur.
            </span>
          </p>
          <p className="flex items-start gap-2">
            <LockKeyhole size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
            <span>
              Le code PIN à 4 chiffres n’apparaît jamais sur un reçu. Ne le communiquez à personne avant la remise.
            </span>
          </p>
          <p>
            En cas de désaccord, ouvrez un litige depuis la transaction. Ce document est un justificatif de
            paiement, pas une facture fiscale.
          </p>
        </footer>

        {error && <p role="alert" className="font-DM-Sans text-xs font-semibold text-djassa-black">{error}</p>}
      </div>

      <style>{`
        @media print {
          @page { margin: 12mm; }
          body * { visibility: hidden; }
          .receipt-paper, .receipt-paper * { visibility: visible; }
          .receipt-paper { position: fixed; left: 0; top: 0; width: 100%; max-height: none; overflow: visible; background: #fff; }
          .receipt-no-print { display: none !important; }
        }
      `}</style>
    </Modal>
  );
}
