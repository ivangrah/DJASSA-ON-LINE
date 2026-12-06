import { useCallback, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator, Linking, Modal, ScrollView, StyleSheet, Text, TouchableOpacity, View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation, useRoute } from '@react-navigation/native';
import { AlertTriangle, Check, ChevronLeft, CreditCard } from 'lucide-react-native';
import { api } from '../../api';
import { useToast } from '../../context/ToastContext';
import { formatFCFA } from '../../lib/format';
import { Couleurs, Polices } from '../../theme';
import ErrorState from '../../components/ErrorState';

const TITRES = {
  pro: 'Formule Pro',
  livreur: 'Abonnement livreur',
};

function formatDate(iso) {
  if (!iso) return null;
  return new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' });
}

/** Abonnement payant (pro ou livreur) : état réel via /me, paiement GeniusPay en navigateur externe, vérification par polling. */
export default function AbonnementScreen() {
  const navigation = useNavigation();
  const route = useRoute();
  const toast = useToast();
  const formule = route?.params?.formule === 'livreur' ? 'livreur' : 'pro';
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [me, setMe] = useState(null);
  const [prix, setPrix] = useState(null);
  const [paying, setPaying] = useState(false);
  const [busy, setBusy] = useState(false);
  const [cancelOpen, setCancelOpen] = useState(false);
  const pollCount = useRef(0);

  const load = useCallback(async () => {
    try {
      const [meRes, formulesRes] = await Promise.all([
        api.get('/abonnements/me'),
        api.get('/abonnements/formules').catch(() => null),
      ]);
      const meData = meRes.data ?? null;
      setMe(meData);
      setLoadError(false);
      const ligne = (formulesRes?.data?.formules ?? []).find((f) => f.formule === formule);
      if (ligne) setPrix(Number(ligne.prix_fcfa));
      return meData;
    } catch {
      setLoadError(true);
      return null;
    } finally {
      setLoading(false);
    }
  }, [formule]);

  useEffect(() => { load(); }, [load]);

  const isActive = (data) => Boolean(
    formule === 'livreur' ? data?.has_active_livreur_plan : data?.has_active_pro_plan,
  );

  useEffect(() => {
    if (!paying) return undefined;
    pollCount.current = 0;
    const timer = setInterval(async () => {
      pollCount.current += 1;
      const fresh = await load();
      if (isActive(fresh)) {
        setPaying(false);
        toast.success('Abonnement activé. Merci !');
      } else if (pollCount.current >= 18) {
        setPaying(false);
        toast.info('Vérification terminée. Si le paiement est confirmé, l’abonnement apparaîtra ici.');
      }
    }, 5000);
    return () => clearInterval(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [paying]);

  const checkNow = async () => {
    const fresh = await load();
    if (isActive(fresh)) {
      setPaying(false);
      toast.success('Abonnement activé. Merci !');
    } else {
      toast.info('Le paiement n’est pas encore confirmé. Finalisez-le dans le navigateur puis réessayez.');
    }
  };

  const pay = async () => {
    if (busy) return;
    setBusy(true);
    try {
      const { data } = await api.post('/abonnements/upgrade', { formule });
      const url = data?.payment_url;
      if (url) {
        await Linking.openURL(url);
        setPaying(true);
      } else {
        toast.error('Lien de paiement indisponible pour le moment.');
      }
      load();
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Paiement impossible pour le moment.');
    } finally {
      setBusy(false);
    }
  };

  const cancel = async () => {
    if (busy) return;
    setBusy(true);
    try {
      await api.post('/abonnements/cancel', { formule });
      setCancelOpen(false);
      toast.success('Abonnement résilié. L’accès reste actif jusqu’à la fin de la période payée.');
      load();
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Résiliation impossible pour le moment.');
    } finally {
      setBusy(false);
    }
  };

  const header = (
    <View style={styles.header}>
      <TouchableOpacity onPress={() => navigation.goBack()} style={styles.backButton} accessibilityRole="button" accessibilityLabel="Retour">
        <ChevronLeft size={24} color={Couleurs.black} />
      </TouchableOpacity>
      <Text style={styles.headerTitle}>{TITRES[formule]}</Text>
    </View>
  );

  if (loading && !me) {
    return (
      <SafeAreaView style={styles.safe}>
        {header}
        <View style={styles.scroll}>
          <View style={[styles.skeleton, styles.skeletonTitle]} />
          <View style={[styles.skeleton, styles.skeletonPrice]} />
          <View style={[styles.skeleton, styles.skeletonLine]} />
          <View style={[styles.skeleton, styles.skeletonLine]} />
          <View style={[styles.skeleton, styles.skeletonButton]} />
        </View>
      </SafeAreaView>
    );
  }

  if (loadError) {
    return (
      <SafeAreaView style={styles.safe}>
        {header}
        <ErrorState
          icon={AlertTriangle}
          titre="Impossible de charger le contenu"
          message="Un problème est survenu. Merci de réessayer dans quelques instants."
          boutonLabel="Réessayer"
          onPress={load}
        />
      </SafeAreaView>
    );
  }

  const current = formule === 'livreur' ? me?.abonnement_livreur : me?.abonnement_pro;
  const active = isActive(me);
  const displayPrice = prix ?? (current?.montant_fcfa ? Number(current.montant_fcfa) : null);
  const livreurNonApprouve = formule === 'livreur' && me?.statut_livreur && me.statut_livreur !== 'approved';
  const finDate = formatDate(current?.fin_at);

  return (
    <SafeAreaView style={styles.safe}>
      {header}
      <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
        <View style={styles.priceCard}>
          <CreditCard size={28} color={Couleurs.red} />
          <Text style={styles.priceFormule}>{TITRES[formule]}</Text>
          <Text style={styles.priceValue}>{displayPrice !== null ? formatFCFA(displayPrice) : '—'}<Text style={styles.pricePeriod}> / mois</Text></Text>
          {active && current?.statut === 'active' && (
            <View style={styles.statusRow}>
              <Check size={16} color={Couleurs.success} />
              <Text style={styles.statusActive}>Plan actif{finDate ? ` jusqu’au ${finDate}` : ''}</Text>
            </View>
          )}
          {!active && current?.statut === 'cancelled' && (
            <Text style={styles.statusText}>Abonnement résilié{current.cancelled_at ? ` le ${formatDate(current.cancelled_at)}` : ''}{finDate ? ` — accès jusqu’au ${finDate}` : ''}.</Text>
          )}
          {!active && current?.statut === 'pending' && (
            <Text style={styles.statusText}>Un paiement est en attente de confirmation.</Text>
          )}
          {!active && !current && (
            <Text style={styles.statusText}>Aucun abonnement {formule === 'livreur' ? 'livreur' : 'Pro'} pour le moment.</Text>
          )}
        </View>

        {livreurNonApprouve && (
          <View style={styles.noticeCard}>
            <AlertTriangle size={20} color={Couleurs.red} />
            <Text style={styles.noticeText}>Votre candidature livreur doit être approuvée avant de pouvoir payer l’abonnement.</Text>
          </View>
        )}

        {paying && (
          <View style={styles.payingCard}>
            <ActivityIndicator color={Couleurs.red} />
            <Text style={styles.payingText}>Vérification du paiement en cours… Après avoir payé dans le navigateur, revenez ici : l’activation est détectée automatiquement.</Text>
          </View>
        )}

        {!active && !livreurNonApprouve && (
          <TouchableOpacity style={[styles.payButton, busy && styles.buttonDisabled]} onPress={pay} disabled={busy} accessibilityRole="button">
            {busy ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.payButtonText}>{current?.statut === 'pending' ? 'Reprendre le paiement' : 'Payer avec Mobile Money'}</Text>}
          </TouchableOpacity>
        )}

        {paying && (
          <TouchableOpacity style={styles.doneButton} onPress={checkNow} accessibilityRole="button">
            <Text style={styles.doneButtonText}>J’ai terminé le paiement</Text>
          </TouchableOpacity>
        )}

        {active && current?.statut === 'active' && (
          <TouchableOpacity style={styles.cancelButton} onPress={() => setCancelOpen(true)} accessibilityRole="button">
            <Text style={styles.cancelButtonText}>Résilier l’abonnement</Text>
          </TouchableOpacity>
        )}

        <Text style={styles.legalText}>Le paiement s’ouvre dans votre navigateur via GeniusPay. Aucun montant n’est débité par Djassa avant confirmation du paiement.</Text>
      </ScrollView>

      <Modal visible={cancelOpen} animationType="slide" presentationStyle="pageSheet" onRequestClose={() => setCancelOpen(false)}>
        <View style={styles.sheet}>
          <View style={styles.sheetHandle} />
          <Text style={styles.sheetTitle}>Résilier l’abonnement ?</Text>
          <Text style={styles.sheetBody}>
            Votre accès {formule === 'livreur' ? 'livreur' : 'Pro'} restera actif jusqu’à la fin de la période déjà payée{finDate ? ` (${finDate})` : ''}, puis l’abonnement s’arrêtera. Aucun remboursement n’est effectué.
          </Text>
          <View style={styles.sheetActions}>
            <TouchableOpacity style={styles.sheetCancel} onPress={() => setCancelOpen(false)} accessibilityRole="button">
              <Text style={styles.sheetCancelText}>Annuler</Text>
            </TouchableOpacity>
            <TouchableOpacity style={[styles.sheetConfirm, busy && styles.buttonDisabled]} onPress={cancel} disabled={busy} accessibilityRole="button">
              {busy ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.sheetConfirmText}>Résilier</Text>}
            </TouchableOpacity>
          </View>
        </View>
      </Modal>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  header: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 8, paddingVertical: 6 },
  backButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  headerTitle: { fontFamily: Polices.jakartaBold, fontSize: 17, color: Couleurs.ink },
  scroll: { padding: 20, paddingBottom: 40 },
  skeleton: { backgroundColor: Couleurs.surface1, borderRadius: 14 },
  skeletonTitle: { width: '45%', height: 22, marginBottom: 14 },
  skeletonPrice: { width: '70%', height: 44, borderRadius: 18, marginBottom: 14 },
  skeletonLine: { width: '100%', height: 16, marginBottom: 10 },
  skeletonButton: { width: '100%', height: 52, borderRadius: 16, marginTop: 16 },
  priceCard: { alignItems: 'flex-start', backgroundColor: Couleurs.surface1, borderRadius: 20, padding: 20 },
  priceFormule: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.slate, marginTop: 10 },
  priceValue: { fontFamily: Polices.jakarta, fontSize: 30, color: Couleurs.ink, marginTop: 4 },
  pricePeriod: { fontFamily: Polices.inter, fontSize: 14, color: Couleurs.slate },
  statusRow: { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 10 },
  statusActive: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.success },
  statusText: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate, marginTop: 10 },
  noticeCard: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 14, marginTop: 14 },
  noticeText: { flex: 1, fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.ink },
  payingCard: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 14, marginTop: 14 },
  payingText: { flex: 1, fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate },
  payButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, marginTop: 18 },
  payButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
  doneButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 16, height: 52, marginTop: 10 },
  doneButtonText: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  cancelButton: { alignItems: 'center', justifyContent: 'center', borderRadius: 16, minHeight: 44, marginTop: 14 },
  cancelButtonText: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.red },
  buttonDisabled: { opacity: 0.5 },
  legalText: { fontFamily: Polices.inter, fontSize: 12, lineHeight: 17, color: Couleurs.slate, textAlign: 'center', marginTop: 18 },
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
