import { useEffect, useState } from 'react';
import {
  ActivityIndicator, FlatList, Image, SafeAreaView, StyleSheet, Text, TouchableOpacity, View,
} from 'react-native';
import { useNavigation } from '@react-navigation/native';
import {
  AlertTriangle, Check, ChevronLeft, Zap, X,
} from 'lucide-react-native';
import { api } from '../api';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { formatFCFA, formatNumberFR } from '../lib/format';
import { Couleurs, Polices } from '../theme';

/** Dashboard Boutique Pro (mobile) */
export default function ProDashboardScreen() {
  const navigation = useNavigation();
  const { isPro, boutique } = useAuth();
  const toast = useToast();
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);

  const load = async () => {
    try {
      const { data: d } = await api.get('/boutiques/me/dashboard');
      setData(d);
    } catch {
      /* silencieux */
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (isPro) load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isPro]);

  const stopFlash = async (id) => {
    try {
      await api.delete(`/products/${id}/flash`);
      toast.info('Vente Flash arrêtée.');
      load();
    } catch {
      toast.error('Impossible d’arrêter la vente flash.');
    }
  };

  if (!isPro) {
    return (
      <SafeAreaView style={styles.centered}>
        <Text style={styles.centeredTitle}>Espace Boutique Pro</Text>
        <Text style={styles.centeredHint}>Réservé aux vendeurs professionnels. Ouvrez votre boutique pour y accéder.</Text>
      </SafeAreaView>
    );
  }

  if (loading) return <SafeAreaView style={styles.centered}><ActivityIndicator color={Couleurs.red} size="large" /></SafeAreaView>;

  const stats = data?.stats;
  const stockCritique = data?.stock_critique ?? [];
  const flashActives = data?.ventes_flash_actives ?? [];

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <FlatList
        data={[]}
        renderItem={null}
        ListHeaderComponent={
          <>
            <TouchableOpacity style={styles.backButton} onPress={() => navigation.goBack()} accessibilityRole="button" accessibilityLabel="Retour">
              <ChevronLeft size={20} color={Couleurs.slate} />
              <Text style={styles.backText}>Mon Djassa</Text>
            </TouchableOpacity>

            {/* En-tête boutique + indicateurs réels */}
            <View style={styles.hero}>
              <View style={styles.heroRow}>
                <View style={styles.heroLogo}><Text style={styles.heroLogoText}>{boutique?.nom_boutique?.slice(0, 1)?.toUpperCase() ?? 'B'}</Text></View>
                <View style={styles.heroBody}>
                  <View style={styles.heroNameRow}>
                    <Text style={styles.heroName} numberOfLines={1}>{boutique?.nom_boutique}</Text>
                    {boutique?.verifie && <Check size={16} color={Couleurs.success} strokeWidth={3} />}
                  </View>
                  <Text style={styles.heroLink} numberOfLines={1}>/boutique/{boutique?.slug}</Text>
                </View>
              </View>

              <View style={styles.kpiGrid}>
                {[
                  { label: 'CA LIBÉRÉ', value: formatFCFA(stats?.chiffre_affaires_fcfa ?? 0), accent: true },
                  { label: 'ENCAISSÉ SÉQUESTRÉ', value: formatFCFA(stats?.encaisse_securise_fcfa ?? 0) },
                  { label: 'VENTES TOTALES', value: formatNumberFR(stats?.ventes_total ?? 0) },
                ].map((kpi) => (
                  <View key={kpi.label} style={styles.kpiCell}>
                    <Text style={styles.kpiLabel} numberOfLines={2}>{kpi.label}</Text>
                    <Text style={[styles.kpiValue, kpi.accent && styles.kpiAccent]} numberOfLines={2}>{kpi.value}</Text>
                  </View>
                ))}
              </View>
            </View>

            {/* Stock critique */}
            <View style={styles.section}>
              <View style={styles.sectionHeader}>
                <AlertTriangle size={16} color={Couleurs.red} />
                <Text style={styles.sectionTitleRed}>STOCK CRITIQUE (≤ 2)</Text>
              </View>
              {stockCritique.length === 0 ? (
                <Text style={styles.okText}>Aucun article en stock critique.</Text>
              ) : (
                stockCritique.map((a) => (
                  <View key={a.id} style={styles.stockRow}>
                    <View style={styles.stockBadge}><Text style={styles.stockBadgeText}>{a.stock}</Text></View>
                    <View style={styles.stockBody}>
                      <Text style={styles.stockTitle} numberOfLines={2}>{a.titre}</Text>
                      <Text style={styles.stockPrice}>{formatFCFA(a.prix)}</Text>
                    </View>
                  </View>
                ))
              )}
            </View>
          </>
        }
        ListFooterComponent={
          <>
            {/* Ventes flash actives */}
            <View style={styles.flashPanel}>
              <View style={styles.flashPanelHeader}>
                <Zap size={16} color={Couleurs.red} />
                <Text style={styles.flashPanelTitle}>VENTES FLASH ACTIVES</Text>
              </View>
              {flashActives.length === 0 ? (
                <Text style={styles.flashEmpty}>Aucune vente flash active — lancez-en une pour écouler votre stock.</Text>
              ) : (
                flashActives.map((a) => (
                  <View key={a.id} style={styles.flashRow}>
                    <Image source={{ uri: a.image_principale }} style={styles.flashImage} />
                    <View style={styles.flashBody}>
                      <Text style={styles.flashTitle} numberOfLines={2}>{a.titre}</Text>
                      <Text style={styles.flashPriceRow}>
                        <Text style={styles.flashPrice}>{formatFCFA(a.prix_flash)}</Text>
                        <Text style={styles.flashPriceOld}>{'  '}{formatFCFA(a.prix)}</Text>
                      </Text>
                    </View>
                    <TouchableOpacity onPress={() => stopFlash(a.id)} style={styles.flashStop} accessibilityRole="button" accessibilityLabel="Arrêter la vente flash">
                      <X size={20} color={Couleurs.slate} />
                    </TouchableOpacity>
                  </View>
                ))
              )}
            </View>
            <View style={{ height: 24 }} />
          </>
        }
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 8, padding: 24, backgroundColor: Couleurs.white },
  centeredTitle: { fontFamily: Polices.jakartaBold, fontSize: 17, color: Couleurs.black },
  centeredHint: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate, textAlign: 'center' },

  backButton: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 12, minHeight: 44 },
  backText: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.slate },

  hero: { marginHorizontal: 12, marginTop: 4 },
  heroRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 4, paddingVertical: 8 },
  heroLogo: { width: 56, height: 56, borderRadius: 18, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center' },
  heroLogoText: { fontFamily: Polices.jakarta, fontSize: 24, color: Couleurs.white },
  heroBody: { flex: 1, minWidth: 0 },
  heroNameRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  heroName: { fontFamily: Polices.jakarta, fontSize: 18, color: Couleurs.ink, flexShrink: 1 },
  heroLink: { fontSize: 12, color: Couleurs.slate, marginTop: 2, fontFamily: Polices.inter },

  kpiGrid: { flexDirection: 'row', gap: 8, marginTop: 8 },
  kpiCell: { flex: 1, backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 12 },
  kpiLabel: { fontSize: 12, color: Couleurs.slate, letterSpacing: 0.4, fontFamily: Polices.interSemi },
  kpiValue: { fontFamily: Polices.jakarta, fontSize: 15, color: Couleurs.ink, marginTop: 4, lineHeight: 20 },
  kpiAccent: { color: Couleurs.red },

  section: { backgroundColor: Couleurs.surface1, borderRadius: 20, marginHorizontal: 12, marginTop: 12, padding: 14 },
  sectionHeader: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  sectionTitleRed: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.red, letterSpacing: 0.4 },
  okText: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 8 },
  stockRow: { flexDirection: 'row', gap: 10, alignItems: 'center', backgroundColor: Couleurs.white, borderRadius: 14, padding: 10, marginTop: 8 },
  stockBadge: { width: 34, height: 34, borderRadius: 10, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center' },
  stockBadgeText: { color: Couleurs.white, fontFamily: Polices.jakarta, fontSize: 14 },
  stockBody: { flex: 1, minWidth: 0 },
  stockTitle: { fontFamily: Polices.interSemi, fontSize: 13, lineHeight: 17, color: Couleurs.black },
  stockPrice: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate, marginTop: 1 },

  flashPanel: { backgroundColor: Couleurs.surface1, borderRadius: 20, marginHorizontal: 12, marginTop: 12, padding: 14 },
  flashPanelHeader: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  flashPanelTitle: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, letterSpacing: 0.4 },
  flashEmpty: { fontFamily: Polices.inter, fontSize: 12, lineHeight: 17, color: Couleurs.slate, marginTop: 8 },
  flashRow: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: Couleurs.white, borderRadius: 16, padding: 10, marginTop: 10 },
  flashImage: { width: 52, height: 52, borderRadius: 12, backgroundColor: Couleurs.surface2 },
  flashBody: { flex: 1, minWidth: 0 },
  flashTitle: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.ink, lineHeight: 17 },
  flashPriceRow: { marginTop: 2 },
  flashPrice: { fontFamily: Polices.jakarta, fontSize: 13, color: Couleurs.red },
  flashPriceOld: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, textDecorationLine: 'line-through' },
  flashStop: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
});
