import { Image, ScrollView, StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import { ChevronLeft, ShoppingCart, Trash2 } from 'lucide-react-native';
import { useCart } from '../context/CartContext';
import { useToast } from '../context/ToastContext';
import { formatFCFA } from '../lib/format';
import { Couleurs, Polices } from '../theme';
import ErrorState from '../components/ErrorState';

/**
 * Panier local : chaque article s'achète séparément via le flux existant de sa fiche produit.
 * Le sous-total n'est qu'un affichage local — le prix réel est celui confirmé au paiement.
 */
export default function CartScreen() {
  const navigation = useNavigation();
  const toast = useToast();
  const { items, count, subtotal, remove } = useCart();

  const commander = () => {
    if (items.length === 1) {
      navigation.navigate('Article', { id: items[0].id });
    } else if (items.length > 1) {
      toast.info('Chaque article s’achète séparément de façon sécurisée : touchez « Acheter » sur un article.');
    }
  };

  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.header}>
        <TouchableOpacity onPress={() => navigation.goBack()} style={styles.backButton} accessibilityRole="button" accessibilityLabel="Retour">
          <ChevronLeft size={24} color={Couleurs.black} />
        </TouchableOpacity>
        <Text style={styles.headerTitle}>Panier{count > 0 ? ` (${count})` : ''}</Text>
      </View>

      {items.length === 0 ? (
        <ErrorState
          icon={ShoppingCart}
          titre="Votre panier est vide"
          message="Ajoutez des articles depuis une fiche produit pour les retrouver ici."
          boutonLabel="Découvrir des articles"
          onPress={() => navigation.navigate('MainTabs', { screen: 'Accueil' })}
        />
      ) : (
        <>
          <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
            {items.map((item) => (
              <View key={item.id} style={styles.row}>
                {item.image ? (
                  <Image source={{ uri: item.image }} style={styles.thumb} />
                ) : (
                  <View style={[styles.thumb, styles.thumbPlaceholder]}><Text style={styles.thumbText}>Djassa</Text></View>
                )}
                <View style={styles.rowBody}>
                  <Text style={styles.rowTitle} numberOfLines={2}>{item.titre}</Text>
                  <Text style={styles.rowMeta} numberOfLines={1}>
                    {[item.boutique, item.quartier, item.ville].filter(Boolean).join(' · ')}
                  </Text>
                  <Text style={styles.rowPrice}>{formatFCFA(item.prix)}</Text>
                </View>
                <View style={styles.rowActions}>
                  <TouchableOpacity style={styles.buyButton} onPress={() => navigation.navigate('Article', { id: item.id })} accessibilityRole="button" accessibilityLabel={`Acheter ${item.titre}`}>
                    <Text style={styles.buyButtonText}>Acheter</Text>
                  </TouchableOpacity>
                  <TouchableOpacity style={styles.removeButton} onPress={() => remove(item.id)} accessibilityRole="button" accessibilityLabel={`Retirer ${item.titre} du panier`}>
                    <Trash2 size={20} color={Couleurs.slate} />
                  </TouchableOpacity>
                </View>
              </View>
            ))}
          </ScrollView>
          <View style={styles.footer}>
            <View style={styles.totalRow}>
              <Text style={styles.totalLabel}>Sous-total ({count} article{count > 1 ? 's' : ''})</Text>
              <Text style={styles.totalValue}>{formatFCFA(subtotal)}</Text>
            </View>
            <Text style={styles.mention}>Sous-total indicatif : le prix réel de chaque article est confirmé au paiement, de façon sécurisée.</Text>
            <TouchableOpacity style={styles.orderButton} onPress={commander} accessibilityRole="button">
              <Text style={styles.orderButtonText}>Commander</Text>
            </TouchableOpacity>
          </View>
        </>
      )}
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  header: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 8, paddingVertical: 6 },
  backButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  headerTitle: { fontFamily: Polices.jakartaBold, fontSize: 17, color: Couleurs.ink },
  scroll: { padding: 16, paddingBottom: 24, gap: 10 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 12 },
  thumb: { width: 64, height: 64, borderRadius: 12, backgroundColor: Couleurs.surface2 },
  thumbPlaceholder: { alignItems: 'center', justifyContent: 'center' },
  thumbText: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.slate },
  rowBody: { flex: 1, minWidth: 0 },
  rowTitle: { fontFamily: Polices.jakartaBold, fontSize: 13, lineHeight: 17, color: Couleurs.black },
  rowMeta: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 2 },
  rowPrice: { fontFamily: Polices.jakarta, fontSize: 14, color: Couleurs.black, marginTop: 4 },
  rowActions: { alignItems: 'flex-end', gap: 6 },
  buyButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 12, minHeight: 44, paddingHorizontal: 14 },
  buyButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  removeButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  footer: { backgroundColor: Couleurs.surface1, borderTopLeftRadius: 20, borderTopRightRadius: 20, paddingHorizontal: 20, paddingTop: 16, paddingBottom: 28 },
  totalRow: { flexDirection: 'row', alignItems: 'baseline', justifyContent: 'space-between' },
  totalLabel: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate },
  totalValue: { fontFamily: Polices.jakarta, fontSize: 20, color: Couleurs.ink },
  mention: { fontFamily: Polices.inter, fontSize: 12, lineHeight: 17, color: Couleurs.slate, marginTop: 6 },
  orderButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, marginTop: 14 },
  orderButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
});
