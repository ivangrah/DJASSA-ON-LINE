import { useState } from 'react';
import {
  ActivityIndicator, Modal, StyleSheet, Text, TouchableOpacity, View,
} from 'react-native';
import { Truck } from 'lucide-react-native';
import { api } from '../api';
import { useToast } from '../context/ToastContext';
import { Couleurs, Polices } from '../theme';

const COMMUNES = [
  'Plateau', 'Cocody', 'Yopougon', 'Abobo', 'Koumassi',
  'Marcory', 'Treichville', 'Port-Bouët', 'Bingerville', 'Anyama',
];

/** Messages FR par code métier backend — jamais d'info financière d'autrui. */
const ERREUR_MESSAGES = {
  livreur_non_assigne: 'Aucun livreur disponible pour cette destination pour le moment.',
  tarif_livreur_introuvable: 'Aucun tarif n’est publié pour cette commune pour le moment.',
  tarif_livreur_indisponible: 'Service de livraison momentanément indisponible. Réessayez dans quelques instants.',
  livreur_indisponible: 'Service de livraison momentanément indisponible. Réessayez dans quelques instants.',
};
const ERREUR_GENERIQUE = 'Conversion impossible pour le moment.';

/**
 * Conversion d'une transaction plateforme (initiée) en paiement à la livraison,
 * après attribution du livreur côté backend. Acheteur uniquement (parent).
 */
export default function ConversionCod({ transactionId, onConverted }) {
  const toast = useToast();
  const [open, setOpen] = useState(false);
  const [commune, setCommune] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    if (!commune || busy) return;
    setBusy(true);
    try {
      await api.post(`/escrow/transactions/${transactionId}/cod/convertir`, { commune_destination: commune });
      setOpen(false);
      toast.success('Paiement à la livraison activé.');
      onConverted?.();
    } catch (e) {
      const code = e.response?.data?.code;
      toast.error(ERREUR_MESSAGES[code] ?? ERREUR_GENERIQUE);
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <TouchableOpacity style={styles.button} onPress={() => setOpen(true)} accessibilityRole="button">
        <Truck size={20} color={Couleurs.white} />
        <Text style={styles.buttonText}>Payer à la livraison</Text>
      </TouchableOpacity>
      <Modal visible={open} animationType="slide" presentationStyle="pageSheet" onRequestClose={() => setOpen(false)}>
        <View style={styles.sheet}>
          <View style={styles.sheetHandle} />
          <Text style={styles.sheetTitle}>Payer à la livraison</Text>
          <Text style={styles.sheetBody}>
            Le livreur est assigné par Djassa selon sa zone. Vous paierez le vendeur en Mobile Money à la remise, avec une référence tracée. Djassa ne séquestre pas ce paiement.
          </Text>
          <Text style={styles.label}>Commune de destination</Text>
          <View style={styles.chipRow}>
            {COMMUNES.map((c) => {
              const active = commune === c;
              return (
                <TouchableOpacity
                  key={c}
                  style={[styles.chip, active && styles.chipActive]}
                  onPress={() => setCommune(active ? '' : c)}
                  accessibilityRole="button"
                  accessibilityState={{ selected: active }}
                >
                  <Text style={[styles.chipText, active && styles.chipTextActive]}>{c}</Text>
                </TouchableOpacity>
              );
            })}
          </View>
          <View style={styles.sheetActions}>
            <TouchableOpacity style={styles.sheetCancel} onPress={() => setOpen(false)} accessibilityRole="button">
              <Text style={styles.sheetCancelText}>Annuler</Text>
            </TouchableOpacity>
            <TouchableOpacity
              style={[styles.sheetConfirm, (!commune || busy) && styles.buttonDisabled]}
              disabled={!commune || busy}
              onPress={submit}
              accessibilityRole="button"
            >
              {busy ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.sheetConfirmText}>Convertir</Text>}
            </TouchableOpacity>
          </View>
        </View>
      </Modal>
    </>
  );
}

const styles = StyleSheet.create({
  button: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: Couleurs.red, borderRadius: 14, minHeight: 48, marginTop: 10 },
  buttonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  buttonDisabled: { opacity: 0.5 },
  sheet: { flex: 1, backgroundColor: Couleurs.white, paddingHorizontal: 20, paddingTop: 12 },
  sheetHandle: { alignSelf: 'center', width: 42, height: 4.5, borderRadius: 3, backgroundColor: Couleurs.surface2, marginBottom: 14 },
  sheetTitle: { fontFamily: Polices.jakarta, fontSize: 19, color: Couleurs.black },
  sheetBody: { fontFamily: Polices.inter, fontSize: 14, lineHeight: 20, color: Couleurs.slate, marginTop: 8 },
  label: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, marginTop: 18, marginBottom: 8 },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: { backgroundColor: Couleurs.surface2, borderRadius: 999, paddingHorizontal: 14, minHeight: 44, justifyContent: 'center' },
  chipActive: { backgroundColor: Couleurs.black },
  chipText: { fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black },
  chipTextActive: { color: Couleurs.white },
  sheetActions: { flexDirection: 'row', gap: 10, marginTop: 22 },
  sheetCancel: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 14, height: 52 },
  sheetCancelText: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  sheetConfirm: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 14, height: 52 },
  sheetConfirmText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
});
