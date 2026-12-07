import { useEffect, useState } from 'react';
import {
  ActivityIndicator, Image, Linking, Modal, ScrollView, StyleSheet, Text,
  TextInput, TouchableOpacity, View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation, useRoute } from '@react-navigation/native';
import {
  ArrowLeftRight, Check, ChevronLeft, Eye, MapPin, MessageCircle,
  SearchX, ShieldCheck, Truck, Zap,
} from 'lucide-react-native';
import { api } from '../api';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { CONDITION_LABELS, formatFCFA, timeAgo } from '../lib/format';
import { useCart } from '../context/CartContext';
import { Couleurs, Polices } from '../theme';
import FlashCountdown from '../components/FlashCountdown';

/** Branche démo paiement : dev uniquement, jamais dans un build de production. */
const SHOW_MOCK_DEV = typeof __DEV__ !== 'undefined' && __DEV__;

const COMMUNES_LIVRAISON = [
  'Plateau', 'Cocody', 'Yopougon', 'Abobo', 'Koumassi',
  'Marcory', 'Treichville', 'Port-Bouët', 'Bingerville', 'Anyama',
];

export default function ProductDetailScreen() {
  const route = useRoute();
  const navigation = useNavigation();
  const { id } = route.params;
  const toast = useToast();
  const { isAuthenticated } = useAuth();

  const [article, setArticle] = useState(null);
  const [error, setError] = useState(null);
  const [activeImage, setActiveImage] = useState(0);
  const [trocOpen, setTrocOpen] = useState(false);
  const [checkoutOpen, setCheckoutOpen] = useState(false);

  useEffect(() => {
    (async () => {
      try {
        const { data } = await api.get(`/products/${id}`);
        setArticle(data.data);
      } catch (e) {
        setError(e.response?.data?.message ?? 'Article introuvable.');
      }
    })();
  }, [id]);

  const requireAuth = () => {
    if (!isAuthenticated) {
      toast.info('Connectez-vous pour continuer.');
      return false;
    }
    return true;
  };

  if (error) {
    return (
      <View style={styles.centered}>
        <View style={styles.errorIconCircle}>
          <SearchX size={36} color={Couleurs.ink} />
        </View>
        <Text style={styles.errorTitle}>Article introuvable</Text>
        <Text style={styles.errorHint}>{error}</Text>
        <TouchableOpacity style={styles.errorButton} onPress={() => navigation.goBack()} accessibilityRole="button">
          <Text style={styles.errorButtonText}>Retour</Text>
        </TouchableOpacity>
      </View>
    );
  }

  if (!article) {
    return <View style={styles.centered}><ActivityIndicator color={Couleurs.red} size="large" /></View>;
  }

  const images = article.images?.length ? article.images : (article.image_principale ? [article.image_principale] : []);
  const trocable = article.est_trocable || ['troc', 'mixte'].includes(article.mode_transaction);
  const isFlash = Boolean(article.vente_flash && article.prix_flash);
  const prixActuel = Number(article.prix_actuel ?? article.prix);
  const isPro = Boolean(article.boutique);
  const isVerified = isPro && Boolean(article.boutique?.verifie);
  const sellerName = article.boutique?.nom_boutique ?? article.proprietaire?.nom;
  const sellerInitials = (sellerName ?? '?')
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('');
  const conditionLabelRaw = CONDITION_LABELS[article.condition] ?? article.condition ?? '';
  const conditionLabel = conditionLabelRaw.charAt(0).toLowerCase() + conditionLabelRaw.slice(1);
  const deliveryText = article.ville
    ? `Remise en main propre ou livraison à ${article.ville}. Paiement sécurisé lors de la remise.`
    : 'Remise en main propre ou livraison possible. Paiement sécurisé lors de la remise.';

  return (
    <SafeAreaView style={styles.safe}>
      {/* Barre haute */}
      <View style={styles.topBar}>
        <TouchableOpacity onPress={() => navigation.goBack()} style={styles.topButton} accessibilityLabel="Retour" accessibilityRole="button">
          <ChevronLeft size={24} color={Couleurs.black} />
        </TouchableOpacity>
        <Text style={styles.topTitle} numberOfLines={1}>{article.categorie}</Text>
        <View style={styles.topSpacer} />
      </View>

      <ScrollView contentContainerStyle={styles.scroll}>
        {/* Galerie */}
        <View style={styles.gallery}>
          {images[activeImage] ? (
            <Image source={{ uri: images[activeImage] }} style={styles.hero} resizeMode="cover" />
          ) : (
            <View style={[styles.hero, styles.heroPlaceholder]}><Text style={styles.heroLogo}>Djassa</Text></View>
          )}
          {isFlash && (
            <View style={styles.flashChip}>
              <Zap size={16} color={Couleurs.white} />
              <Text style={styles.flashChipText}>VENTE FLASH</Text>
              <FlashCountdown iso={article.flash_fin_at} style={{ fontSize: 12 }} />
            </View>
          )}
        </View>
        {images.length > 1 && (
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.thumbs}>
            {images.map((img, i) => (
              <TouchableOpacity key={i} onPress={() => setActiveImage(i)} style={[styles.thumb, i === activeImage && styles.thumbActive]} accessibilityRole="button" accessibilityLabel={`Photo ${i + 1}`}>
                <Image source={{ uri: img }} style={styles.thumbImage} />
              </TouchableOpacity>
            ))}
          </ScrollView>
        )}

        {/* Badges neutres surface2 — le badge troc conserve l'action d'ouverture de la modale troc */}
        <View style={styles.badgesRow}>
          <View style={styles.neutralBadge}>
            <Text style={styles.neutralBadgeText}>Condition {conditionLabel}</Text>
          </View>
          {trocable && (
            <TouchableOpacity
              style={styles.neutralBadge}
              onPress={() => requireAuth() && setTrocOpen(true)}
              accessibilityRole="button"
              accessibilityLabel="Proposer un troc"
            >
              <Text style={styles.neutralBadgeText}>Troc possible</Text>
            </TouchableOpacity>
          )}
          {isPro && (
            <View style={styles.neutralBadge}>
              <Text style={styles.neutralBadgeText}>Boutique Pro</Text>
            </View>
          )}
        </View>

        {/* Titre + prix */}
        <Text style={styles.title}>{article.titre}</Text>
        <View style={styles.priceRow}>
          <Text style={styles.price}>{formatFCFA(prixActuel)}</Text>
          {isFlash && <Text style={styles.priceOld}>{formatFCFA(article.prix)}</Text>}
        </View>

        {/* Méta */}
        <View style={styles.metaRow}>
          <View style={styles.metaItem}>
            <MapPin size={16} color={Couleurs.slate} />
            <Text style={styles.metaText}>{article.quartier ? `${article.quartier}, ` : ''}{article.ville}</Text>
          </View>
          <View style={styles.metaItem}>
            <Eye size={16} color={Couleurs.slate} />
            <Text style={styles.metaText}>{article.vues} vue{article.vues > 1 ? 's' : ''}</Text>
          </View>
          <Text style={styles.metaText}>{timeAgo(article.created_at)}</Text>
        </View>

        {/* Vendeur / Boutique */}
        <View style={styles.sellerCard}>
          <View style={styles.sellerAvatar}>
            <Text style={styles.sellerInitials}>{sellerInitials}</Text>
          </View>
          <View style={styles.sellerBody}>
            <View style={styles.sellerNameRow}>
              <Text style={styles.sellerName} numberOfLines={1}>{sellerName}</Text>
              {isVerified && (
                <View style={styles.verifiedBadge}>
                  <ShieldCheck size={16} color={Couleurs.success} />
                  <Text style={styles.verifiedText}>Vérifié</Text>
                </View>
              )}
            </View>
            <Text style={styles.sellerHint}>{isPro ? 'Boutique Pro vérifiée · Neuf garanti' : 'Particulier · Remise en main propre'}</Text>
          </View>
          <TouchableOpacity style={styles.messageButton} onPress={() => { if (requireAuth()) navigation.navigate('Thread', { partnerId: article.proprietaire?.id, articleId: article.id }); }} accessibilityRole="button" accessibilityLabel="Envoyer un message">
            <MessageCircle size={20} color={Couleurs.black} />
          </TouchableOpacity>
        </View>

        {/* Description */}
        <Text style={styles.sectionLabel}>Description</Text>
        <Text style={styles.description}>{article.description || 'Aucune description fournie par le vendeur.'}</Text>

        {/* Livraison & Paiement */}
        <View style={styles.deliveryCard}>
          <View style={styles.deliveryTitleRow}>
            <Text style={styles.deliveryTitle}>Livraison & Paiement</Text>
            <Truck size={20} color={Couleurs.ink} />
          </View>
          <Text style={styles.deliveryText}>{deliveryText}</Text>
        </View>

        {/* Specs */}
        {article.specs && Object.keys(article.specs).length > 0 && (
          <>
            <Text style={styles.sectionLabel}>Caractéristiques</Text>
            <View style={styles.specsGrid}>
              {Object.entries(article.specs).slice(0, 6).map(([key, value]) => (
                <View key={key} style={styles.specCell}>
                  <Text style={styles.specKey}>{String(key).replaceAll('_', ' ').toUpperCase()}</Text>
                  <Text style={styles.specValue} numberOfLines={1}>{String(value)}</Text>
                </View>
              ))}
            </View>
          </>
        )}

      </ScrollView>

      {/* CTA fixe bas : message (outline) + achat sécurisé. Le troc reste accessible via le badge « Troc possible ». */}
      <View style={styles.ctaBar}>
        <TouchableOpacity
          style={styles.messageCta}
          onPress={() => { if (requireAuth()) navigation.navigate('Thread', { partnerId: article.proprietaire?.id, articleId: article.id }); }}
          accessibilityRole="button"
          accessibilityLabel="Envoyer un message"
        >
          <MessageCircle size={24} color={Couleurs.ink} />
        </TouchableOpacity>
        <TouchableOpacity style={styles.buyButton} onPress={() => requireAuth() && setCheckoutOpen(true)} accessibilityRole="button">
          <Text style={styles.buyButtonText}>Acheter en toute sécurité</Text>
        </TouchableOpacity>
      </View>

      {/* Modale troc */}
      <TrocModal visible={trocOpen} article={article} onClose={() => setTrocOpen(false)} onSubmitted={() => {
        setTrocOpen(false);
        navigation.navigate('Thread', { partnerId: article.proprietaire?.id, articleId: article.id });
      }} />

      {/* Modale checkout */}
      <CheckoutModal visible={checkoutOpen} article={article} onClose={() => setCheckoutOpen(false)} />
    </SafeAreaView>
  );
}

/* ============ Modale Proposer un troc ============ */

function TrocModal({ visible, article, onClose, onSubmitted }) {
  const toast = useToast();
  const [mine, setMine] = useState([]);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState([]);
  const [soulte, setSoulte] = useState('');
  const [message, setMessage] = useState('');
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    if (!visible) return;
    setLoading(true);
    api.get('/products/mine')
      .then(({ data }) => setMine((data?.data ?? []).filter((a) => a.statut === 'published' && a.id !== article.id)))
      .catch(() => setMine([]))
      .finally(() => setLoading(false));
  }, [visible, article.id]);

  const toggle = (id) => setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
  const targetPrice = Number(article?.prix_actuel ?? article?.prix ?? 0);
  const selectedTotal = mine.filter((a) => selected.includes(a.id)).reduce((acc, a) => acc + Number(a.prix), 0);
  const soulteNum = Number(soulte || 0);

  const submit = async () => {
    if (selected.length === 0 || submitting) return;
    setSubmitting(true);
    try {
      await api.post('/barter-offers', {
        article_cible_id: article.id,
        articles_offerts: selected,
        montant_soulte_fcfa: soulteNum,
        message: message || undefined,
      });
      toast.success('Proposition de troc envoyée au vendeur.');
      setSelected([]); setSoulte(''); setMessage('');
      onSubmitted();
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Impossible d’envoyer la proposition.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Modal visible={visible} animationType="slide" presentationStyle="pageSheet" onRequestClose={onClose}>
      <View style={styles.sheet}>
        <View style={styles.sheetHandle} />
        <View style={styles.sheetHeader}>
          <Text style={styles.sheetTitle}>Proposer un troc</Text>
          <TouchableOpacity onPress={onClose} accessibilityRole="button" accessibilityLabel="Fermer">
            <Text style={styles.sheetClose}>Fermer</Text>
          </TouchableOpacity>
        </View>

        <ScrollView contentContainerStyle={styles.sheetBody}>
          <View style={styles.targetRow}>
            <Image source={{ uri: article.image_principale }} style={styles.targetImage} />
            <View style={styles.targetBody}>
              <Text style={styles.targetKicker}>Vous voulez obtenir</Text>
              <Text style={styles.targetTitle} numberOfLines={2}>{article.titre}</Text>
              <Text style={styles.targetPrice}>{formatFCFA(targetPrice)}</Text>
            </View>
          </View>

          <Text style={styles.sectionLabel}>Choisissez vos articles</Text>
          {loading ? (
            <ActivityIndicator color={Couleurs.red} style={{ marginVertical: 20 }} />
          ) : mine.length === 0 ? (
            <Text style={styles.mineEmpty}>Aucune annonce publiée — publiez d'abord un article à troquer.</Text>
          ) : (
            mine.map((a) => {
              const checked = selected.includes(a.id);
              return (
                <TouchableOpacity key={a.id} style={[styles.mineRow, checked && styles.mineRowActive]} onPress={() => toggle(a.id)} accessibilityRole="checkbox" accessibilityState={{ checked }}>
                  <Image source={{ uri: a.image_principale }} style={styles.mineImage} />
                  <View style={styles.mineBody}>
                    <Text style={styles.mineTitle} numberOfLines={2}>{a.titre}</Text>
                    <Text style={styles.minePrice}>{formatFCFA(a.prix)}</Text>
                  </View>
                  <View style={[styles.checkbox, checked && styles.checkboxActive]}>
                    {checked && <Check size={16} color={Couleurs.white} strokeWidth={3} />}
                  </View>
                </TouchableOpacity>
              );
            })
          )}

          <Text style={styles.sectionLabel}>Soulte (FCFA) — optionnelle</Text>
          <TextInput
            style={styles.soulteInput}
            value={soulte}
            onChangeText={setSoulte}
            keyboardType="number-pad"
            placeholder="Ex : 15 000"
            placeholderTextColor={Couleurs.slate}
            accessibilityLabel="Montant de la soulte"
          />
          <Text style={styles.soulteHint}>La soulte est bloquée en séquestre GeniusPay jusqu'à la remise physique (code PIN).</Text>

          <Text style={styles.sectionLabel}>Petit mot au vendeur (facultatif)</Text>
          <TextInput
            style={[styles.soulteInput, styles.messageInput]}
            value={message}
            onChangeText={setMessage}
            placeholder="État réel, emplacement pour la remise…"
            placeholderTextColor={Couleurs.slate}
            multiline
            maxLength={1000}
          />
        </ScrollView>

        <View style={styles.sheetFooter}>
          <View>
            <Text style={styles.footerKicker}>VOTRE OFFRE</Text>
            <Text style={styles.footerTotal}>{formatFCFA(selectedTotal + soulteNum)}</Text>
          </View>
          <TouchableOpacity style={[styles.sendButton, (selected.length === 0 || submitting) && styles.sendButtonDisabled]} disabled={selected.length === 0 || submitting} onPress={submit} accessibilityRole="button">
            {submitting ? <ActivityIndicator color={Couleurs.white} /> : <ArrowLeftRight size={17} color={Couleurs.white} />}
            <Text style={styles.sendButtonText}>Envoyer</Text>
          </TouchableOpacity>
        </View>
      </View>
    </Modal>
  );
}

/* ============ Modale Checkout (achat) ============ */

{/*
 * Pas de choix de mode COD ici : les données article ne portent aucun livreur
 * assigné avant validation (ProductResource sans livreur_id), donc aucun choix
 * « paiement à la livraison » trompeur n'est affiché — séquestre plateforme seul.
 */}
function CheckoutModal({ visible, article, onClose }) {
  const toast = useToast();
  const { add: addToCart } = useCart();
  const [step, setStep] = useState('recap'); // recap → paying → held
  const [busy, setBusy] = useState(false);
  const [session, setSession] = useState(null);
  const [commune, setCommune] = useState('');

  useEffect(() => {
    if (!visible) {
      setStep('recap');
      setSession(null);
      setBusy(false);
      setCommune('');
    }
  }, [visible]);

  const prix = Number(article?.prix_actuel ?? article?.prix ?? 0);
  const frais = Math.round(prix * 0.03);
  const total = prix + frais;

  const startPayment = async () => {
    setBusy(true);
    try {
      const { data } = await api.post('/payments/geniuspay/init', {
        type: 'achat',
        article_id: article.id,
        ...(commune ? { commune_destination: commune } : {}),
      });
      setSession(data);
      setStep('paying');
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Impossible d’initialiser le paiement.');
    } finally {
      setBusy(false);
    }
  };

  const simulateWebhook = async () => {
    setBusy(true);
    try {
      await api.post('/webhooks/geniuspay', { reference: session.geniuspay_ref, status: 'success' });
      setStep('held');
      toast.success('Paiement confirmé — fonds bloqués en séquestre.');
    } catch {
      toast.error('Échec de la simulation du paiement.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal visible={visible} animationType="slide" presentationStyle="pageSheet" onRequestClose={onClose}>
      <View style={styles.sheet}>
        <View style={styles.sheetHandle} />
        <Text style={styles.sheetTitle}>{step === 'held' ? 'Paiement sécurisé' : 'Récapitulatif'}</Text>

        {step === 'recap' && (
          <>
            <View style={styles.checkoutRow}>
              <Image source={{ uri: article.image_principale }} style={styles.checkoutImage} />
              <Text style={styles.checkoutTitle} numberOfLines={2}>{article.titre}</Text>
            </View>
            <View style={styles.priceDetails}>
              <View style={styles.priceDetailRow}><Text style={styles.priceDetailLabel}>Prix article</Text><Text style={styles.priceDetailValue}>{formatFCFA(prix)}</Text></View>
              <View style={styles.priceDetailRow}><Text style={styles.priceDetailLabel}>Frais sécurisation (3%)</Text><Text style={styles.priceDetailValue}>{formatFCFA(frais)}</Text></View>
              <View style={styles.divider} />
              <View style={styles.priceDetailRow}><Text style={styles.totalLabel}>Total</Text><Text style={styles.totalValue}>{formatFCFA(total)}</Text></View>
            </View>
            <View style={styles.escrowHint}>
              <ShieldCheck size={16} color={Couleurs.black} />
              <Text style={styles.escrowHintText}><Text style={{ fontWeight: '700' }}>Séquestre Djassa</Text> — le vendeur ne reçoit rien tant que le code PIN n'est pas validé à la remise.</Text>
            </View>
            <TouchableOpacity
              style={styles.addCartButton}
              onPress={() => {
                if (addToCart(article)) {
                  toast.success('Article ajouté au panier.');
                  onClose();
                } else {
                  toast.info('Cet article est déjà dans votre panier.');
                }
              }}
              accessibilityRole="button"
            >
              <Text style={styles.addCartButtonText}>Ajouter au panier</Text>
            </TouchableOpacity>
            <Text style={styles.communeLabel}>Commune de livraison (optionnel)</Text>
            <View style={styles.communeRow}>
              {COMMUNES_LIVRAISON.map((c) => {
                const active = commune === c;
                return (
                  <TouchableOpacity
                    key={c}
                    style={[styles.communeChip, active && styles.communeChipActive]}
                    onPress={() => setCommune(active ? '' : c)}
                    accessibilityRole="button"
                    accessibilityState={{ selected: active }}
                  >
                    <Text style={[styles.communeChipText, active && styles.communeChipTextActive]}>{c}</Text>
                  </TouchableOpacity>
                );
              })}
            </View>
            <TouchableOpacity style={styles.momoButton} onPress={startPayment} disabled={busy} accessibilityRole="button">
              {busy ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.momoButtonText}>Payer via Mobile Money</Text>}
            </TouchableOpacity>
            <Text style={styles.momoBrands}>WAVE · ORANGE MONEY · MTN MOMO · MOOV</Text>
          </>
        )}

        {step === 'paying' && session && (
          <>
            {session.mock && SHOW_MOCK_DEV && (
              <>
                <Text style={styles.mockTitle}>Mode démonstration (sans clés GeniusPay)</Text>
                <Text style={styles.mockBody}>Sur un vrai appareil, vous seriez redirigé vers le widget Mobile Money. Ici, simulez la confirmation :</Text>
                <TouchableOpacity style={styles.momoButton} onPress={simulateWebhook} disabled={busy} accessibilityRole="button">
                  {busy ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.momoButtonText}>Simuler le paiement réussi</Text>}
                </TouchableOpacity>
              </>
            )}
            {!session.mock && (
              <>
                <Text style={styles.mockBody}>Ouvrez le widget GeniusPay pour finaliser votre paiement Mobile Money :</Text>
                <TouchableOpacity style={styles.momoButton} onPress={() => session.payment_url && Linking.openURL(session.payment_url)} accessibilityRole="button">
                  <Text style={styles.momoButtonText}>Ouvrir le paiement</Text>
                </TouchableOpacity>
              </>
            )}
          </>
        )}

        {step === 'held' && (
          <>
            <View style={styles.heldIcon}><ShieldCheck size={44} color={Couleurs.success} /></View>
            <Text style={styles.heldTitle}>Fonds bloqués en séquestre</Text>
            <Text style={styles.mockBody}>Votre code PIN à 4 chiffres vous a été envoyé par e-mail (Mailpit en local). Communiquez-le au vendeur à la remise — c'est lui qui le saisit.</Text>
            <TouchableOpacity style={styles.blackButton} onPress={onClose} accessibilityRole="button">
              <Text style={styles.blackButtonText}>C'est compris</Text>
            </TouchableOpacity>
          </>
        )}
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 8, padding: 24, backgroundColor: Couleurs.white },
  errorIconCircle: { width: 84, height: 84, borderRadius: 42, backgroundColor: Couleurs.surface1, alignItems: 'center', justifyContent: 'center', marginBottom: 4 },
  errorTitle: { fontFamily: Polices.jakartaBold, fontSize: 20, color: Couleurs.ink, textAlign: 'center' },
  errorHint: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate, textAlign: 'center' },
  errorButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, paddingHorizontal: 28, marginTop: 8 },
  errorButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
  scroll: { paddingBottom: 128 },

  topBar: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 8, paddingTop: 4, paddingBottom: 6 },
  topButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  topSpacer: { width: 44 },
  topTitle: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.slate, textTransform: 'uppercase', letterSpacing: 1, flexShrink: 1 },

  gallery: { marginHorizontal: 12, borderRadius: 20, overflow: 'hidden', backgroundColor: Couleurs.cloud },
  hero: { width: '100%', aspectRatio: 1, backgroundColor: Couleurs.mist },
  heroPlaceholder: { alignItems: 'center', justifyContent: 'center' },
  heroLogo: { fontFamily: Polices.jakarta, fontSize: 40, color: Couleurs.slate },
  flashChip: {
    position: 'absolute', top: 12, left: 12, flexDirection: 'row', alignItems: 'center', gap: 5,
    backgroundColor: Couleurs.red, borderRadius: 999, paddingHorizontal: 12, paddingVertical: 7,
  },
  flashChipText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 12, letterSpacing: 0.8 },
  thumbs: { gap: 8, paddingHorizontal: 12, paddingTop: 8 },
  thumb: { width: 56, height: 56, borderRadius: 14, overflow: 'hidden', borderWidth: 2, borderColor: 'transparent', opacity: 0.7 },
  thumbActive: { borderColor: Couleurs.red, opacity: 1 },
  thumbImage: { width: '100%', height: '100%' },

  badgesRow: { flexDirection: 'row', gap: 8, paddingHorizontal: 14, paddingTop: 12, flexWrap: 'wrap' },
  neutralBadge: { borderRadius: 999, paddingHorizontal: 12, minHeight: 44, justifyContent: 'center', backgroundColor: Couleurs.surface2 },
  neutralBadgeText: { fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.ink },

  title: { fontFamily: Polices.jakarta, fontSize: 24, lineHeight: 31, color: Couleurs.black, paddingHorizontal: 14, paddingTop: 12 },
  priceRow: { flexDirection: 'row', alignItems: 'baseline', gap: 10, paddingHorizontal: 14, paddingTop: 6 },
  price: { fontFamily: Polices.jakarta, fontSize: 30, color: Couleurs.black },
  priceOld: { fontFamily: Polices.inter, fontSize: 15, color: Couleurs.slate, textDecorationLine: 'line-through' },
  metaRow: { flexDirection: 'row', gap: 14, paddingHorizontal: 14, paddingTop: 4 },
  metaItem: { flexDirection: 'row', alignItems: 'center', gap: 4 },
  metaText: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.inter },

  sellerCard: { flexDirection: 'row', alignItems: 'center', gap: 12, marginHorizontal: 14, marginTop: 16, padding: 12, borderRadius: 18, backgroundColor: Couleurs.surface1 },
  sellerAvatar: { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2 },
  sellerInitials: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  sellerBody: { flex: 1, minWidth: 0 },
  sellerNameRow: { flexDirection: 'row', alignItems: 'center', gap: 6, flexWrap: 'wrap' },
  sellerName: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.black, flexShrink: 1 },
  verifiedBadge: { flexDirection: 'row', alignItems: 'center', gap: 4, backgroundColor: Couleurs.white, borderRadius: 999, paddingHorizontal: 8, paddingVertical: 3 },
  verifiedText: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.success },
  sellerHint: { fontSize: 12, color: Couleurs.slate, marginTop: 2, fontFamily: Polices.inter },
  messageButton: { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.white },

  sectionLabel: { fontFamily: Polices.jakartaBold, fontSize: 17, color: Couleurs.ink, paddingHorizontal: 14, marginTop: 20 },
  description: { fontFamily: Polices.inter, fontSize: 15, lineHeight: 22, color: Couleurs.ink, paddingHorizontal: 14, marginTop: 6 },

  deliveryCard: { marginHorizontal: 14, marginTop: 16, padding: 16, borderRadius: 18, backgroundColor: Couleurs.surface1 },
  deliveryTitleRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  deliveryTitle: { fontFamily: Polices.jakartaBold, fontSize: 16, color: Couleurs.ink },
  deliveryText: { fontFamily: Polices.inter, fontSize: 14, lineHeight: 20, color: Couleurs.ink, marginTop: 6 },
  specsGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, paddingHorizontal: 14, marginTop: 6 },
  specCell: { backgroundColor: Couleurs.mist, borderRadius: 12, paddingHorizontal: 10, paddingVertical: 8, minWidth: '45%' },
  specKey: { fontSize: 12, color: Couleurs.slate, letterSpacing: 0.6, fontFamily: Polices.interSemi },
  specValue: { fontSize: 12, fontFamily: Polices.jakartaBold, color: Couleurs.black, marginTop: 2 },

  ctaBar: { position: 'absolute', bottom: 0, left: 0, right: 0, flexDirection: 'row', gap: 10, paddingHorizontal: 14, paddingTop: 10, paddingBottom: 18, backgroundColor: Couleurs.white },
  messageCta: { width: 56, height: 56, borderRadius: 16, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2 },
  buyButton: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 56 },
  buyButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 15 },

  /* Modales (sheets) */
  sheet: { flex: 1, backgroundColor: Couleurs.white, borderTopLeftRadius: 24, borderTopRightRadius: 24, paddingHorizontal: 16, paddingTop: 10 },
  sheetHandle: { alignSelf: 'center', width: 42, height: 4.5, borderRadius: 3, backgroundColor: Couleurs.surface2, marginBottom: 10 },
  sheetHeader: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 },
  sheetTitle: { fontFamily: Polices.jakarta, fontSize: 18, color: Couleurs.black },
  sheetClose: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.red },
  sheetBody: { paddingBottom: 12 },

  targetRow: { flexDirection: 'row', gap: 12, alignItems: 'center', backgroundColor: Couleurs.mist, borderRadius: 18, padding: 10 },
  targetImage: { width: 64, height: 64, borderRadius: 14, backgroundColor: Couleurs.cloud },
  targetBody: { flex: 1, minWidth: 0 },
  targetKicker: { fontSize: 12, color: Couleurs.slate, textTransform: 'uppercase', letterSpacing: 0.8, fontFamily: Polices.interSemi },
  targetTitle: { fontFamily: Polices.jakartaBold, fontSize: 12, color: Couleurs.black, marginTop: 2 },
  targetPrice: { fontFamily: Polices.jakarta, fontSize: 15, color: Couleurs.red, marginTop: 2 },

  mineEmpty: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, textAlign: 'center', marginVertical: 16 },
  mineRow: { flexDirection: 'row', alignItems: 'center', gap: 10, borderRadius: 16, backgroundColor: Couleurs.surface1, padding: 8, marginBottom: 8 },
  mineRowActive: { backgroundColor: Couleurs.surface2 },
  mineImage: { width: 56, height: 56, borderRadius: 12, backgroundColor: Couleurs.cloud },
  mineBody: { flex: 1, minWidth: 0 },
  mineTitle: { fontFamily: Polices.jakartaBold, fontSize: 12, color: Couleurs.black },
  minePrice: { fontFamily: Polices.jakarta, fontSize: 12, color: Couleurs.black, marginTop: 2 },
  checkbox: { width: 24, height: 24, borderRadius: 12, borderWidth: 2, borderColor: Couleurs.slate, alignItems: 'center', justifyContent: 'center' },
  checkboxActive: { borderColor: Couleurs.red, backgroundColor: Couleurs.red },

  soulteInput: { backgroundColor: Couleurs.surface1, borderRadius: 14, paddingHorizontal: 14, height: 48, fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.black, marginTop: 6 },
  messageInput: { height: 72, textAlignVertical: 'top', paddingTop: 10, fontFamily: Polices.inter, fontSize: 12 },
  soulteHint: { fontSize: 12, color: Couleurs.slate, marginTop: 4, fontFamily: Polices.inter },

  sheetFooter: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 12, backgroundColor: Couleurs.surface1, borderRadius: 16, paddingHorizontal: 12, paddingVertical: 12, marginTop: 8 },
  footerKicker: { fontSize: 12, color: Couleurs.slate, letterSpacing: 1, fontFamily: Polices.interSemi },
  footerTotal: { fontFamily: Polices.jakarta, fontSize: 16, color: Couleurs.black },
  sendButton: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: Couleurs.red, borderRadius: 14, paddingHorizontal: 18, height: 48 },
  sendButtonDisabled: { opacity: 0.4 },
  sendButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },

  checkoutRow: { flexDirection: 'row', gap: 12, alignItems: 'center', backgroundColor: Couleurs.mist, borderRadius: 18, padding: 10, marginTop: 6 },
  checkoutImage: { width: 64, height: 64, borderRadius: 14, backgroundColor: Couleurs.cloud },
  checkoutTitle: { flex: 1, fontFamily: Polices.jakartaBold, fontSize: 12, color: Couleurs.black },
  priceDetails: { marginTop: 14, gap: 6 },
  priceDetailRow: { flexDirection: 'row', justifyContent: 'space-between' },
  priceDetailLabel: { fontFamily: Polices.inter, fontSize: 12.5, color: Couleurs.slate },
  priceDetailValue: { fontFamily: Polices.interSemi, fontSize: 12.5, color: Couleurs.black },
  divider: { height: 1, backgroundColor: Couleurs.surface2, marginVertical: 6 },
  totalLabel: { fontFamily: Polices.jakarta, fontSize: 14, color: Couleurs.black },
  totalValue: { fontFamily: Polices.jakarta, fontSize: 17, color: Couleurs.red },
  addCartButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 14, height: 48, marginTop: 12 },
  addCartButtonText: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },
  communeLabel: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, marginTop: 16, marginBottom: 8 },
  communeRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  communeChip: { backgroundColor: Couleurs.surface2, borderRadius: 999, paddingHorizontal: 12, minHeight: 44, justifyContent: 'center' },
  communeChipActive: { backgroundColor: Couleurs.black },
  communeChipText: { fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black },
  communeChipTextActive: { color: Couleurs.white },
  escrowHint: { flexDirection: 'row', gap: 8, alignItems: 'flex-start', backgroundColor: Couleurs.cloud, borderRadius: 14, padding: 12, marginTop: 12 },
  escrowHintText: { flex: 1, fontFamily: Polices.inter, fontSize: 12, lineHeight: 15, color: Couleurs.slate },
  momoButton: { flexDirection: 'row', gap: 8, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, marginTop: 16 },
  momoButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  momoBrands: { textAlign: 'center', fontSize: 12, color: Couleurs.slate, letterSpacing: 1.4, marginTop: 12, fontFamily: Polices.interSemi },
  mockTitle: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, backgroundColor: Couleurs.surface1, borderRadius: 14, padding: 12, marginTop: 6, overflow: 'hidden' },
  mockBody: { fontFamily: Polices.inter, fontSize: 12, lineHeight: 17, color: Couleurs.slate, marginTop: 8 },
  heldIcon: { alignItems: 'center', marginTop: 8 },
  heldTitle: { textAlign: 'center', fontFamily: Polices.jakarta, fontSize: 17, color: Couleurs.black, marginTop: 10 },
  blackButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.black, borderRadius: 14, height: 48, marginTop: 16 },
  blackButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
});
