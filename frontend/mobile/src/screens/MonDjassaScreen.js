import { useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator, Animated, FlatList, Image, Modal, SafeAreaView, StyleSheet, Text,
  TouchableOpacity, View,
} from 'react-native';
import {
  Check, ChevronRight, CreditCard, LayoutDashboard, LifeBuoy, Lock, LogOut, Shield, ShieldCheck, ShoppingCart, Trash2, Truck, Wallet,
} from 'lucide-react-native';
import Svg, { Path, Circle } from 'react-native-svg';
import { useNavigation } from '@react-navigation/native';

import { api } from '../api';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { ARTICLE_STATUS, ESCROW_STATUS, formatFCFA, timeAgo } from '../lib/format';

import { Couleurs, Polices } from '../theme';
import PinInput from '../components/PinInput';
import CodActions from '../components/CodActions';
import { useCart } from '../context/CartContext';
import MissionSuivi from '../components/MissionSuivi';
import ConversionCod from '../components/ConversionCod';

export default function MonDjassaScreen() {
  const navigation = useNavigation();
  const { user, isPro, logout, isAuthenticated } = useAuth();
  const toast = useToast();
  const [tab, setTab] = useState('annonces');
  const [mine, setMine] = useState([]);
  const [transactions, setTransactions] = useState([]);
  const [loading, setLoading] = useState(true);
  const [pinFor, setPinFor] = useState(null);
  const [pinSuccess, setPinSuccess] = useState(null);
  const [livreurStatut, setLivreurStatut] = useState(null);
  const [aboMe, setAboMe] = useState(null);
  const [aboPrices, setAboPrices] = useState({});
  const { count: cartCount } = useCart();

  const load = async () => {
    if (!isAuthenticated) return;
    try {
      const [mineRes, txRes] = await Promise.all([
        api.get('/products/mine'),
        api.get('/transactions'),
      ]);
      setMine(mineRes.data?.data ?? []);
      setTransactions(txRes.data?.data ?? []);
    } catch {
      // silencieux
    } finally {
      setLoading(false);
    }
    try {
      const { data } = await api.get('/livreur/candidature');
      setLivreurStatut(data?.data?.statut ?? null);
    } catch {
      setLivreurStatut(null);
    }
    try {
      const [meRes, formulesRes] = await Promise.all([
        api.get('/abonnements/me'),
        api.get('/abonnements/formules').catch(() => null),
      ]);
      setAboMe(meRes.data ?? null);
      const prices = {};
      (formulesRes?.data?.formules ?? []).forEach((f) => { prices[f.formule] = Number(f.prix_fcfa); });
      setAboPrices(prices);
    } catch {
      setAboMe(null);
    }
  };

  useEffect(() => {
    setLoading(true);
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthenticated]);

  const archive = async (id) => {
    try {
      await api.delete(`/products/${id}`);
      toast.info('Annonce archivée.');
      load();
    } catch {
      toast.error('Archivage impossible.');
    }
  };

  const verifyPin = async (transactionId, pin) => {
    try {
      await api.post(`/transactions/${transactionId}/verify-pin`, { pin });
      const tx = transactions.find((t) => t.id === transactionId);
      setPinSuccess(tx ?? { montant: 0 });
      setPinFor(null);
      load();
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Code PIN incorrect.');
    }
  };

  if (!isAuthenticated) return null; // le navigateur d'auth s'affiche à la place

  const ventes = transactions.filter((t) => t.role_utilisateur === 'vendeur');
  const achats = transactions.filter((t) => t.role_utilisateur === 'acheteur');
  const listed = tab === 'annonces' ? mine : tab === 'ventes' ? ventes : achats;

  const aboDate = (iso) => (iso ? new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }) : null);
  const aboStatutText = (current) => {
    if (!current) return 'Non actif';
    if (current.statut === 'active') return `Actif jusqu’au ${aboDate(current.fin_at)}`;
    if (current.statut === 'cancelled') return `Résilié — accès jusqu’au ${aboDate(current.fin_at)}`;
    if (current.statut === 'pending') return 'Paiement en attente';
    return 'Non actif';
  };
  const aboRows = [
    { formule: 'pro', label: 'Formule Pro', current: aboMe?.abonnement_pro },
    { formule: 'livreur', label: 'Abonnement livreur', current: aboMe?.abonnement_livreur },
  ];

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <FlatList
        data={listed}
        keyExtractor={(item) => item.id}
        contentContainerStyle={styles.list}
        ListHeaderComponent={
          <>
            {/* En-tête profil */}
            <View style={styles.profileRow}>
              <View style={styles.profileAvatar}>
                <Text style={styles.profileInitials}>
                  {(user?.nom ?? '?')
                    .split(' ')
                    .filter(Boolean)
                    .slice(0, 2)
                    .map((p) => p[0]?.toUpperCase())
                    .join('')}
                </Text>
              </View>
              <View style={styles.profileBody}>
                <Text style={styles.profileName} numberOfLines={1}>{user?.nom}</Text>
                <Text style={styles.profileRole}>{isPro ? 'Vendeur Pro' : 'Particulier'}</Text>
                {user?.kyc_status === 'verified' && (
                  <View style={styles.verifiedRow}>
                    <Check size={16} color={Couleurs.success} strokeWidth={3} />
                    <Text style={styles.verifiedText}>Compte vérifié</Text>
                  </View>
                )}
                <Text style={styles.profileContact} numberOfLines={1}>{user?.email ?? user?.telephone} · {user?.ville}</Text>
                <View style={styles.scoreWrap}>
                  <Text style={styles.scoreLabel}>Confiance</Text>
                  <View style={styles.scoreTrack}><View style={[styles.scoreFill, { width: `${user?.score_confiance ?? 50}%` }]} /></View>
                  <Text style={styles.scoreValue}>{user?.score_confiance ?? 50}</Text>
                </View>
              </View>
              <TouchableOpacity style={styles.logoutButton} onPress={logout} accessibilityRole="button" accessibilityLabel="Se déconnecter">
                <LogOut size={20} color={Couleurs.slate} />
              </TouchableOpacity>
            </View>

            {/* Portefeuille — solde réel ; aucun bouton Retrait/Recharger : aucun handler n'existe dans cet écran */}
            <View style={styles.walletCard}>
              <View style={styles.walletLeft}>
                <Wallet size={20} color={Couleurs.red} />
                <View>
                  <Text style={styles.walletLabel}>Solde portefeuille</Text>
                  <Text style={styles.walletValue}>{formatFCFA(user?.solde_portefeuille ?? 0)}</Text>
                </View>
              </View>
              {isPro && (
                <TouchableOpacity style={styles.dashButton} onPress={() => navigation.navigate('ProDashboard')} accessibilityRole="button">
                  <LayoutDashboard size={16} color={Couleurs.white} />
                  <Text style={styles.dashButtonText}>Dashboard Pro</Text>
                </TouchableOpacity>
              )}
            </View>

            {/* Entrée livreur : espace si candidature approuvée, sinon candidature */}
            <TouchableOpacity
              style={styles.livreurEntry}
              onPress={() => navigation.navigate(livreurStatut === 'approved' ? 'LivreurEspace' : 'CandidatureLivreur')}
              accessibilityRole="button"
              accessibilityLabel={livreurStatut === 'approved' ? 'Ouvrir mon espace livreur' : 'Devenir livreur'}
            >
              <Truck size={20} color={Couleurs.red} />
              <Text style={styles.livreurEntryText}>{livreurStatut === 'approved' ? 'Espace livreur' : 'Devenir livreur'}</Text>
              <ChevronRight size={20} color={Couleurs.slate} />
            </TouchableOpacity>

            {/* Entrée panier */}
            <TouchableOpacity
              style={styles.livreurEntry}
              onPress={() => navigation.navigate('Panier')}
              accessibilityRole="button"
              accessibilityLabel="Ouvrir mon panier"
            >
              <ShoppingCart size={20} color={Couleurs.red} />
              <Text style={styles.livreurEntryText}>Panier{cartCount > 0 ? ` (${cartCount})` : ''}</Text>
              <ChevronRight size={20} color={Couleurs.slate} />
            </TouchableOpacity>

            {/* Service client — ouvert à particulier, vendeur Pro et livreur */}
            <TouchableOpacity
              style={styles.livreurEntry}
              onPress={() => navigation.navigate('Support')}
              accessibilityRole="button"
              accessibilityLabel="Contacter le service client"
            >
              <LifeBuoy size={20} color={Couleurs.red} />
              <Text style={styles.livreurEntryText}>Service client</Text>
              <ChevronRight size={20} color={Couleurs.slate} />
            </TouchableOpacity>

            {/* Abonnements Pro + Livreur */}
            <View style={styles.aboCard}>
              <View style={styles.aboHeader}>
                <CreditCard size={20} color={Couleurs.red} />
                <Text style={styles.aboTitle}>Abonnements</Text>
              </View>
              {aboRows.map(({ formule, label, current }) => (
                <TouchableOpacity
                  key={formule}
                  style={styles.aboRow}
                  onPress={() => navigation.navigate('Abonnement', { formule })}
                  accessibilityRole="button"
                  accessibilityLabel={`Voir ${label}`}
                >
                  <View style={styles.aboRowBody}>
                    <Text style={styles.aboRowLabel}>{label}</Text>
                    <Text style={styles.aboRowStatut}>{aboStatutText(current)}</Text>
                  </View>
                  <Text style={styles.aboRowPrice}>
                    {formatFCFA(aboPrices[formule] ?? current?.montant_fcfa ?? 0)} / mois
                  </Text>
                  <ChevronRight size={20} color={Couleurs.slate} />
                </TouchableOpacity>
              ))}
            </View>

            {/* Onglets */}
            <View style={styles.tabs}>
              {[
                { key: 'annonces', label: `Annonces (${mine.length})` },
                { key: 'ventes', label: `Ventes (${ventes.length})` },
                { key: 'achats', label: `Achats (${achats.length})` },
              ].map(({ key, label }) => (
                <TouchableOpacity key={key} onPress={() => setTab(key)} style={[styles.tab, tab === key && styles.tabActive]} accessibilityRole="tab" accessibilityState={{ selected: tab === key }}>
                  <Text style={[styles.tabText, tab === key && styles.tabTextActive]}>{label}</Text>
                </TouchableOpacity>
              ))}
            </View>
          </>
        }
        ListEmptyComponent={loading ? <ActivityIndicator color={Couleurs.red} style={{ marginTop: 32 }} /> : <Text style={styles.empty}>Rien ici pour l'instant.</Text>}
        renderItem={({ item }) =>
          tab === 'annonces' ? (
            <View style={styles.articleRow}>
              <Image source={{ uri: item.image_principale }} style={styles.articleImage} />
              <View style={styles.articleBody}>
                <Text style={styles.articleTitle} numberOfLines={2}>{item.titre}</Text>
                <Text style={styles.articlePrice}>{formatFCFA(item.prix_actuel ?? item.prix)}</Text>
                <View style={[styles.statusPill, { backgroundColor: ARTICLE_STATUS[item.statut]?.bg ?? Couleurs.surface1 }]}>
                  <Text style={[styles.statusPillText, { color: ARTICLE_STATUS[item.statut]?.text ?? Couleurs.slate }]}>{(ARTICLE_STATUS[item.statut]?.label ?? item.statut).toUpperCase()}</Text>
                </View>
              </View>
              <TouchableOpacity style={styles.archiveButton} onPress={() => archive(item.id)} accessibilityRole="button" accessibilityLabel="Archiver l'annonce">
                <Trash2 size={20} color={Couleurs.slate} />
              </TouchableOpacity>
            </View>
          ) : (
            <View style={styles.txCard}>
              <View style={styles.txRow}>
                <View style={styles.txBody}>
                  <Text style={styles.txTitle} numberOfLines={2}>{item.article?.titre ?? 'Article'}</Text>
                  <Text style={styles.txMeta}>{item.type === 'troc_mixte' ? 'Troc mixte' : 'Achat direct'}{item.mode_paiement === 'livraison' ? ' · Paiement à la livraison' : ''} · {timeAgo(item.created_at)}</Text>
                  <View style={[styles.statusPill, { backgroundColor: ESCROW_STATUS[item.escrow_status]?.bg ?? Couleurs.surface1, alignSelf: 'flex-start', marginTop: 5 }]}>
                    <Text style={[styles.statusPillText, { color: ESCROW_STATUS[item.escrow_status]?.text ?? Couleurs.slate }]}>{(ESCROW_STATUS[item.escrow_status]?.label ?? item.escrow_status).toUpperCase()}</Text>
                  </View>
                </View>
                <View style={styles.txRight}>
                  <Text style={styles.txAmount}>{formatFCFA(item.montant)}</Text>
                  {tab === 'ventes' && item.escrow_status === 'held' && (
                    <TouchableOpacity style={styles.pinButton} onPress={() => setPinFor(item)} accessibilityRole="button">
                      <ShieldCheck size={16} color={Couleurs.white} />
                      <Text style={styles.pinButtonText}>Valider PIN</Text>
                    </TouchableOpacity>
                  )}
                </View>
              </View>
              {item.mode_paiement === 'livraison' && (
                <CodActions transactionId={item.id} role={item.role_utilisateur} />
              )}
              {item.mode_paiement !== 'livraison' && item.escrow_status === 'initiated' && item.role_utilisateur === 'acheteur' && (
                <ConversionCod transactionId={item.id} onConverted={load} />
              )}
              <MissionSuivi transactionId={item.id} />
            </View>
          )
        }
      />

      {/* Modale PIN */}
      <Modal visible={Boolean(pinFor)} animationType="slide" presentationStyle="pageSheet" onRequestClose={() => setPinFor(null)}>
        {pinFor && (
          <View style={styles.sheet}>
            <View style={styles.sheetHandle} />
            <View style={styles.sheetShieldCircle}>
              <Shield size={36} color={Couleurs.ink} />
            </View>
            <Text style={styles.sheetTitle}>Valider la remise</Text>
            <Text style={styles.sheetSubtitle} numberOfLines={2}>{pinFor.article?.titre}</Text>
            <Text style={styles.sheetHint}>Demandez le code PIN à 4 chiffres à l'acheteur — saisissez-le pour libérer {formatFCFA(pinFor.montant)}.</Text>
            <PinInput onComplete={(pin) => verifyPin(pinFor.id, pin)} key={pinFor.id} />
            <View style={styles.pinLimitCard}>
              <Lock size={20} color={Couleurs.ink} />
              <Text style={styles.sheetLimit}>5 tentatives maximum avant blocage du séquestre.</Text>
            </View>
            <TouchableOpacity style={styles.cancelButton} onPress={() => setPinFor(null)} accessibilityRole="button">
              <Text style={styles.cancelButtonText}>Annuler</Text>
            </TouchableOpacity>
          </View>
        )}
      </Modal>

      {/* Overlay succès */}
      {pinSuccess && <PinSuccessOverlay amount={pinSuccess.montant} onClose={() => setPinSuccess(null)} />}
    </SafeAreaView>
  );
}

/** Overlay coche animée (react-native-svg + Animated RN) */
function PinSuccessOverlay({ amount, onClose }) {
  const scale = useRef(new Animated.Value(0.6)).current;
  const opacity = useRef(new Animated.Value(0)).current;

  useEffect(() => {
    Animated.parallel([
      Animated.spring(scale, { toValue: 1, friction: 6, tension: 90, useNativeDriver: true }),
      Animated.timing(opacity, { toValue: 1, duration: 280, useNativeDriver: true }),
    ]).start();
  }, [scale, opacity]);

  return (
    <View style={styles.overlay} accessibilityLiveRegion="polite">
      <Animated.View style={[styles.overlayCard, { transform: [{ scale }], opacity }]}>
        <Animated.View style={scale}>
          <Svg viewBox="0 0 200 200" width={150} height={150}>
            <Circle cx="100" cy="100" r="78" stroke={Couleurs.ink} strokeWidth="12" fill="none" />
            <Path d="M62 104 L92 134 L142 74" stroke={Couleurs.red} strokeWidth="13" fill="none" strokeLinecap="round" strokeLinejoin="round" />
          </Svg>
        </Animated.View>
        <Text style={styles.overlayTitle}>Fonds libérés !</Text>
        <Text style={styles.overlayHint}>Code PIN validé — les fonds sont crédités sur votre portefeuille Djassa.</Text>
        {amount != null && <Text style={styles.overlayAmount}>{formatFCFA(amount)}</Text>}
        <TouchableOpacity style={styles.overlayButton} onPress={onClose} accessibilityRole="button">
          <Text style={styles.overlayButtonText}>Parfait !</Text>
        </TouchableOpacity>
      </Animated.View>
    </View>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  list: { padding: 12, gap: 8, paddingBottom: 24 },

  profileRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, paddingHorizontal: 4, paddingTop: 8, paddingBottom: 16 },
  profileAvatar: { width: 56, height: 56, borderRadius: 28, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2 },
  profileInitials: { fontFamily: Polices.jakartaBold, fontSize: 19, color: Couleurs.ink },
  profileBody: { flex: 1, minWidth: 0 },
  profileName: { fontFamily: Polices.jakarta, fontSize: 19, lineHeight: 24, color: Couleurs.ink },
  profileRole: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate, marginTop: 1 },
  verifiedRow: { flexDirection: 'row', alignItems: 'center', gap: 4, marginTop: 3 },
  verifiedText: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.success },
  profileContact: { fontSize: 12, color: Couleurs.slate, marginTop: 3, fontFamily: Polices.inter },
  scoreWrap: { flexDirection: 'row', alignItems: 'center', gap: 5, marginTop: 8 },
  scoreLabel: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.inter },
  scoreTrack: { width: 72, height: 5, borderRadius: 3, backgroundColor: Couleurs.surface2, overflow: 'hidden' },
  scoreFill: { height: '100%', backgroundColor: Couleurs.red, borderRadius: 3 },
  scoreValue: { fontSize: 12, color: Couleurs.ink, fontFamily: Polices.interSemi },
  logoutButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },

  walletCard: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 20, padding: 16 },
  walletLeft: { flexDirection: 'row', alignItems: 'center', gap: 10, flexShrink: 1, minWidth: 0 },
  walletLabel: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.interSemi },
  walletValue: { fontFamily: Polices.jakarta, fontSize: 22, color: Couleurs.ink, marginTop: 2 },
  dashButton: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: Couleurs.red, borderRadius: 999, paddingHorizontal: 14, minHeight: 48, flexShrink: 0 },
  dashButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },

  tabs: { flexDirection: 'row', gap: 4, marginTop: 14, marginBottom: 4, backgroundColor: Couleurs.surface2, borderRadius: 999, padding: 4 },
  tab: { flex: 1, borderRadius: 999, minHeight: 44, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 8 },
  tabActive: { backgroundColor: Couleurs.black },
  tabText: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.slate },
  tabTextActive: { color: Couleurs.white },

  articleRow: { flexDirection: 'row', gap: 10, alignItems: 'center', backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 10 },
  articleImage: { width: 64, height: 64, borderRadius: 12, backgroundColor: Couleurs.surface2 },
  articleBody: { flex: 1, minWidth: 0 },
  articleTitle: { fontFamily: Polices.jakartaBold, fontSize: 13, lineHeight: 17, color: Couleurs.black },
  articlePrice: { fontFamily: Polices.jakarta, fontSize: 13, color: Couleurs.black, marginTop: 2 },
  archiveButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },

  livreurEntry: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 16, paddingHorizontal: 14, minHeight: 52, marginTop: 10 },
  livreurEntryText: { flex: 1, fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  aboCard: { backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 14, marginTop: 10 },
  aboHeader: { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 8 },
  aboTitle: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  aboRow: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: Couleurs.white, borderRadius: 14, paddingHorizontal: 12, minHeight: 56, marginTop: 8 },
  aboRowBody: { flex: 1, minWidth: 0 },
  aboRowLabel: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },
  aboRowStatut: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 2 },
  aboRowPrice: { fontFamily: Polices.jakartaBold, fontSize: 12, color: Couleurs.red, flexShrink: 0 },
  txCard: { backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 12 },
  txRow: { flexDirection: 'row', gap: 10, alignItems: 'center' },
  txBody: { flex: 1, minWidth: 0 },
  txTitle: { fontFamily: Polices.jakartaBold, fontSize: 13, lineHeight: 17, color: Couleurs.black },
  txMeta: { fontSize: 12, color: Couleurs.slate, marginTop: 2, fontFamily: Polices.inter },
  txRight: { alignItems: 'flex-end', gap: 6 },
  txAmount: { fontFamily: Polices.jakarta, fontSize: 14, color: Couleurs.black },

  statusPill: { borderRadius: 999, paddingHorizontal: 8, paddingVertical: 3 },
  statusPillText: { fontSize: 12, fontFamily: Polices.jakartaBold, letterSpacing: 0.6 },
  pinButton: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 4, backgroundColor: Couleurs.red, borderRadius: 999, paddingHorizontal: 12, minHeight: 44 },
  pinButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  empty: { textAlign: 'center', color: Couleurs.slate, fontFamily: Polices.inter, fontSize: 13, marginTop: 36 },

  sheet: { flex: 1, backgroundColor: Couleurs.white, paddingHorizontal: 22, paddingTop: 14, alignItems: 'center' },
  sheetHandle: { alignSelf: 'center', width: 42, height: 4.5, borderRadius: 3, backgroundColor: Couleurs.surface2, marginBottom: 18 },
  sheetShieldCircle: { width: 72, height: 72, borderRadius: 36, backgroundColor: Couleurs.surface1, alignItems: 'center', justifyContent: 'center', marginTop: 8 },
  sheetTitle: { fontFamily: Polices.jakarta, fontSize: 19, color: Couleurs.black, marginTop: 14 },
  sheetSubtitle: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.black, textAlign: 'center', marginTop: 6 },
  sheetHint: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate, textAlign: 'center', marginTop: 6, lineHeight: 19 },
  pinLimitCard: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 14, marginTop: 18, width: '100%' },
  sheetLimit: { flex: 1, fontSize: 12, lineHeight: 17, color: Couleurs.slate, fontFamily: Polices.inter },
  cancelButton: { marginTop: 'auto', marginBottom: 26, minHeight: 44, justifyContent: 'center', paddingHorizontal: 26 },
  cancelButtonText: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.slate },

  overlay: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(18,18,18,0.6)', alignItems: 'center', justifyContent: 'center', padding: 24 },
  overlayCard: { backgroundColor: Couleurs.white, borderRadius: 26, padding: 26, alignItems: 'center', width: '100%', maxWidth: 320 },
  overlayTitle: { fontFamily: Polices.jakarta, fontSize: 20, color: Couleurs.black, marginTop: 10 },
  overlayHint: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate, textAlign: 'center', marginTop: 4, lineHeight: 18 },
  overlayAmount: { fontFamily: Polices.jakarta, fontSize: 22, color: Couleurs.red, marginTop: 8 },
  overlayButton: { backgroundColor: Couleurs.red, borderRadius: 16, height: 52, width: '100%', alignItems: 'center', justifyContent: 'center', marginTop: 16 },
  overlayButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
});
