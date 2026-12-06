import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator, Modal, StyleSheet, Text, TextInput, TouchableOpacity, View,
} from 'react-native';
import { api } from '../api';
import { useToast } from '../context/ToastContext';
import { formatFCFA } from '../lib/format';
import { Couleurs, Polices } from '../theme';

const OPERATEURS = [
  { key: 'wave', label: 'Wave' },
  { key: 'orange', label: 'Orange Money' },
  { key: 'mtn', label: 'MTN MoMo' },
  { key: 'moov', label: 'Moov' },
];

const MOTIFS_REFUS = [
  { key: 'acheteur_absent', label: 'Acheteur absent' },
  { key: 'article_non_conforme', label: 'Article non conforme' },
  { key: 'paiement_refuse', label: 'Paiement refusé' },
  { key: 'prix_divergent', label: 'Prix divergent' },
  { key: 'autre', label: 'Autre' },
];

const STATUT_LABELS = {
  initiee: 'Encaissement initié',
  assignee: 'En attente de présentation par le livreur',
  presentee: 'Présentée au livreur — en attente',
  confirmee_acheteur: 'Réception confirmée par l’acheteur',
  payee: 'Paiement confirmé',
  echouee: 'Présentation échouée',
  refusee_porte: 'Livraison refusée à la porte',
  litige: 'Litige',
};

/**
 * Actions paiement à la livraison d'une transaction (acheteur/vendeur).
 * L'état vient de GET /escrow/transactions/{id}/cod ; chaque bouton POST
 * l'endpoint COD correspondant, confirmé par une modale charte.
 */
export default function CodActions({ transactionId, role }) {
  const toast = useToast();
  const [cod, setCod] = useState(null);
  const [loading, setLoading] = useState(true);
  const [reference, setReference] = useState('');
  const [operateur, setOperateur] = useState('wave');
  const [motif, setMotif] = useState('acheteur_absent');
  const [motifLibre, setMotifLibre] = useState('');
  const [montant, setMontant] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirmKind, setConfirmKind] = useState(null);

  const load = useCallback(async () => {
    try {
      const { data } = await api.get(`/escrow/transactions/${transactionId}/cod`);
      const resume = data?.data ?? null;
      setCod(resume);
      if (resume?.montant_attendu) setMontant(String(Math.round(Number(resume.montant_attendu))));
    } catch {
      setCod(null);
    } finally {
      setLoading(false);
    }
  }, [transactionId]);

  useEffect(() => {
    if (transactionId) load();
  }, [load, transactionId]);

  const call = async (path, body, successMessage) => {
    setBusy(true);
    try {
      await api.post(path, body);
      toast.success(successMessage);
      setConfirmKind(null);
      load();
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Action impossible pour le moment.');
    } finally {
      setBusy(false);
    }
  };

  const submitReception = () => {
    const ref = reference.trim();
    if (!ref) {
      toast.error('Saisissez la référence Mobile Money reçue.');
      return;
    }
    call(
      `/escrow/transactions/${transactionId}/cod/confirmer-reception`,
      { reference_mobile_money: ref, operateur },
      'Réception confirmée.',
    );
  };

  const submitRefus = () => {
    call(
      `/escrow/transactions/${transactionId}/cod/refuser-porte`,
      { motif, motif_refus_libre: motifLibre.trim() || undefined },
      'Refus enregistré.',
    );
  };

  const submitPaiement = () => {
    const montantRecu = Number(String(montant).replace(/\s/g, ''));
    if (!montantRecu || montantRecu <= 0) {
      toast.error('Saisissez le montant exact reçu.');
      return;
    }
    call(
      `/escrow/transactions/${transactionId}/cod/confirmer-paiement`,
      { montant_recue: montantRecu },
      'Paiement confirmé.',
    );
  };

  if (!transactionId || (!loading && !cod)) return null;

  const confirmTexts = {
    reception: {
      titre: 'Confirmer la réception',
      corps: `Vous confirmez avoir payé ${formatFCFA(cod?.montant_attendu ?? 0)} au vendeur (référence ${reference.trim()}).`,
      action: submitReception,
    },
    refus: {
      titre: 'Refuser la livraison',
      corps: 'Le refus à la porte sera transmis au vendeur et au livreur.',
      action: submitRefus,
    },
    paiement: {
      titre: 'Confirmer le paiement',
      corps: `Vous confirmez avoir reçu ${formatFCFA(String(montant).replace(/\s/g, '') || 0)} de l’acheteur.`,
      action: submitPaiement,
    },
  };

  return (
    <View style={styles.container}>
      <Text style={styles.kicker}>PAIEMENT À LA LIVRAISON</Text>
      {loading ? (
        <ActivityIndicator color={Couleurs.red} style={{ marginVertical: 10 }} />
      ) : (
        <>
          <Text style={styles.statut}>{STATUT_LABELS[cod.statut] ?? cod.statut}</Text>
          {cod.montant_attendu && (
            <Text style={styles.montant}>Montant attendu : {formatFCFA(cod.montant_attendu)}</Text>
          )}
          {cod.reference_presentee && (
            <Text style={styles.meta}>Référence acheteur : {cod.reference_presentee}</Text>
          )}

          {role === 'acheteur' && cod.statut === 'presentee' && (
            <>
              <Text style={styles.label}>Référence Mobile Money</Text>
              <TextInput
                style={styles.input}
                value={reference}
                onChangeText={setReference}
                placeholder="Ex : 1234567890"
                placeholderTextColor={Couleurs.slate}
                autoCapitalize="none"
                accessibilityLabel="Référence Mobile Money"
              />
              <Text style={styles.label}>Opérateur</Text>
              <View style={styles.chipRow}>
                {OPERATEURS.map((op) => (
                  <TouchableOpacity
                    key={op.key}
                    style={[styles.chip, operateur === op.key && styles.chipActive]}
                    onPress={() => setOperateur(op.key)}
                    accessibilityRole="button"
                    accessibilityState={{ selected: operateur === op.key }}
                  >
                    <Text style={[styles.chipText, operateur === op.key && styles.chipTextActive]}>{op.label}</Text>
                  </TouchableOpacity>
                ))}
              </View>
              <TouchableOpacity style={styles.primaryButton} onPress={() => setConfirmKind('reception')} accessibilityRole="button">
                <Text style={styles.primaryButtonText}>Confirmer la réception</Text>
              </TouchableOpacity>
              <Text style={styles.label}>Motif en cas de refus</Text>
              <View style={styles.chipRow}>
                {MOTIFS_REFUS.map((m) => (
                  <TouchableOpacity
                    key={m.key}
                    style={[styles.chip, motif === m.key && styles.chipActive]}
                    onPress={() => setMotif(m.key)}
                    accessibilityRole="button"
                    accessibilityState={{ selected: motif === m.key }}
                  >
                    <Text style={[styles.chipText, motif === m.key && styles.chipTextActive]}>{m.label}</Text>
                  </TouchableOpacity>
                ))}
              </View>
              <TextInput
                style={styles.input}
                value={motifLibre}
                onChangeText={setMotifLibre}
                placeholder="Précision (optionnel)"
                placeholderTextColor={Couleurs.slate}
                accessibilityLabel="Précision sur le refus"
              />
              <TouchableOpacity style={styles.dangerButton} onPress={() => setConfirmKind('refus')} accessibilityRole="button">
                <Text style={styles.dangerButtonText}>Refuser à la porte</Text>
              </TouchableOpacity>
            </>
          )}

          {role === 'vendeur' && cod.statut === 'confirmee_acheteur' && (
            <>
              <Text style={styles.label}>Montant reçu (FCFA)</Text>
              <TextInput
                style={styles.input}
                value={montant}
                onChangeText={setMontant}
                keyboardType="number-pad"
                placeholder={cod.montant_attendu ? String(Math.round(Number(cod.montant_attendu))) : '0'}
                placeholderTextColor={Couleurs.slate}
                accessibilityLabel="Montant reçu en FCFA"
              />
              <TouchableOpacity style={styles.primaryButton} onPress={() => setConfirmKind('paiement')} accessibilityRole="button">
                <Text style={styles.primaryButtonText}>Confirmer le paiement</Text>
              </TouchableOpacity>
            </>
          )}
        </>
      )}

      <Modal visible={Boolean(confirmKind)} animationType="slide" presentationStyle="pageSheet" onRequestClose={() => setConfirmKind(null)}>
        <View style={styles.sheet}>
          <View style={styles.sheetHandle} />
          <Text style={styles.sheetTitle}>{confirmKind ? confirmTexts[confirmKind].titre : ''}</Text>
          <Text style={styles.sheetBody}>{confirmKind ? confirmTexts[confirmKind].corps : ''}</Text>
          <View style={styles.sheetActions}>
            <TouchableOpacity style={styles.sheetCancel} onPress={() => setConfirmKind(null)} accessibilityRole="button">
              <Text style={styles.sheetCancelText}>Annuler</Text>
            </TouchableOpacity>
            <TouchableOpacity
              style={[styles.sheetConfirm, busy && styles.buttonDisabled]}
              disabled={busy}
              onPress={() => confirmKind && confirmTexts[confirmKind].action()}
              accessibilityRole="button"
            >
              {busy ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.sheetConfirmText}>Confirmer</Text>}
            </TouchableOpacity>
          </View>
        </View>
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  container: { backgroundColor: Couleurs.white, borderRadius: 16, padding: 12, marginTop: 10 },
  kicker: { fontFamily: Polices.interSemi, fontSize: 12, letterSpacing: 0.6, color: Couleurs.slate },
  statut: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink, marginTop: 4 },
  montant: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.red, marginTop: 2 },
  meta: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 2 },
  label: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, marginTop: 12, marginBottom: 6 },
  input: { backgroundColor: Couleurs.surface1, borderRadius: 12, paddingHorizontal: 12, minHeight: 48, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: { backgroundColor: Couleurs.surface2, borderRadius: 999, paddingHorizontal: 12, minHeight: 44, justifyContent: 'center' },
  chipActive: { backgroundColor: Couleurs.black },
  chipText: { fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black },
  chipTextActive: { color: Couleurs.white },
  primaryButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 14, height: 48, marginTop: 14 },
  primaryButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  dangerButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 14, height: 48, marginTop: 10 },
  dangerButtonText: { color: Couleurs.red, fontFamily: Polices.jakartaBold, fontSize: 13 },
  buttonDisabled: { opacity: 0.5 },
  sheet: { flex: 1, backgroundColor: Couleurs.white, paddingHorizontal: 20, paddingTop: 12 },
  sheetHandle: { alignSelf: 'center', width: 42, height: 4.5, borderRadius: 3, backgroundColor: Couleurs.surface2, marginBottom: 14 },
  sheetTitle: { fontFamily: Polices.jakarta, fontSize: 19, color: Couleurs.black },
  sheetBody: { fontFamily: Polices.inter, fontSize: 14, lineHeight: 20, color: Couleurs.slate, marginTop: 8 },
  sheetActions: { flexDirection: 'row', gap: 10, marginTop: 22 },
  sheetCancel: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 14, height: 52 },
  sheetCancelText: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  sheetConfirm: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 14, height: 52 },
  sheetConfirmText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
});
