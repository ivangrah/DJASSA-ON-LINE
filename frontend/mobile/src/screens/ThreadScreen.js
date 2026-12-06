import { useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator, FlatList, Image, KeyboardAvoidingView, Platform, SafeAreaView,
  StyleSheet, Text, TextInput, TouchableOpacity, View,
} from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import {
  ArrowLeft, ArrowLeftRight, ArrowRight, Check, Shield, Tag, X, Zap,
} from 'lucide-react-native';
import { api } from '../api';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { formatFCFA, timeAgo } from '../lib/format';
import { Couleurs, Polices } from '../theme';

export default function ThreadScreen() {
  const route = useRoute();
  const navigation = useNavigation();
  const { partnerId, articleId } = route.params;
  const { user } = useAuth();
  const toast = useToast();
  const flatListRef = useRef(null);

  const [messages, setMessages] = useState([]);
  const [loading, setLoading] = useState(true);
  const [text, setText] = useState('');
  const [offerMode, setOfferMode] = useState(false);
  const [offerAmount, setOfferAmount] = useState('');

  const [article, setArticle] = useState(null);

  useEffect(() => {
    if (!articleId) return;
    api.get(`/products/${articleId}`).then(({ data }) => setArticle(data.data)).catch(() => {});
  }, [articleId]);

  const load = async () => {
    try {
      const { data } = await api.get('/messages/thread', { params: { with: partnerId, article_id: articleId || undefined } });
      setMessages(data?.data ?? []);
    } catch {
      /* silencieux */
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    let alive = true;
    const poll = async () => {
      try {
        const { data } = await api.get('/messages/thread', { params: { with: partnerId, article_id: articleId || undefined } });
        if (alive) setMessages(data?.data ?? []);
      } catch {
        /* silencieux */
      }
    };
    load();
    const t = setInterval(poll, 4000);
    return () => { alive = false; clearInterval(t); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [partnerId, articleId]);

  const send = async (payload) => {
    try {
      await api.post('/messages', payload);
      setText('');
      setOfferAmount('');
      setOfferMode(false);
      load();
    } catch {
      toast.error('Message non envoyé.');
    }
  };

  const submitText = () => {
    const value = text.trim();
    if (!value) return;
    send({ destinataire_id: partnerId, article_id: articleId || undefined, type: 'texte', contenu: value });
  };

  const submitOffer = () => {
    const amount = Number(offerAmount);
    if (!amount || amount <= 0) return;
    send({
      destinataire_id: partnerId,
      article_id: articleId || undefined,
      type: 'offre_prix',
      contenu: `Offre de prix : ${formatFCFA(amount)}`,
      payload: { montant_fcfa: amount },
    });
  };

  const trocable = article && (article.est_trocable || ['troc', 'mixte'].includes(article.mode_transaction));
  // Nom du partenaire seulement s'il est le propriétaire de l'article (donnée déjà chargée, aucun nouvel appel).
  const partnerName = article?.proprietaire?.id === partnerId
    ? (article.boutique?.nom_boutique ?? article.proprietaire?.nom)
    : null;
  const headerTitle = partnerName ?? 'Négociation';
  const headerInitials = headerTitle
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('');
  const pinnedImage = article ? (article.image_principale ?? article.images?.[0]) : null;

  return (
    <SafeAreaView style={styles.safe} edges={['top', 'left', 'right']}>
      <KeyboardAvoidingView style={styles.flex} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={Platform.OS === 'ios' ? 0 : 0}>
        {/* En-tête */}
        <View style={styles.header}>
          <TouchableOpacity onPress={() => navigation.goBack()} style={styles.backButton} accessibilityRole="button" accessibilityLabel="Retour">
            <ArrowLeft size={24} color={Couleurs.black} />
          </TouchableOpacity>
          <View style={styles.headerAvatar}>
            <Text style={styles.headerInitials}>{headerInitials}</Text>
          </View>
          <View style={styles.headerBody}>
            <Text style={styles.headerName} numberOfLines={1}>{headerTitle}</Text>
            {article && <Text style={styles.headerArticle} numberOfLines={1}>{article.titre}</Text>}
          </View>
          {article && trocable && (
            <TouchableOpacity style={styles.trocButton} onPress={() => navigation.navigate('Article', { id: article.id })} accessibilityRole="button" accessibilityLabel="Ouvrir l'article">
              <ArrowLeftRight size={20} color={Couleurs.white} />
              <Text style={styles.trocButtonText}>Troc</Text>
            </TouchableOpacity>
          )}
        </View>

        {/* Carte produit épinglée (données article déjà chargées) */}
        {article && (
          <TouchableOpacity
            style={styles.pinned}
            onPress={() => navigation.navigate('Article', { id: article.id })}
            accessibilityRole="button"
            accessibilityLabel="Ouvrir l'article"
          >
            {pinnedImage ? (
              <Image source={{ uri: pinnedImage }} style={styles.pinnedImage} />
            ) : (
              <View style={[styles.pinnedImage, styles.pinnedPlaceholder]}><Text style={styles.pinnedPlaceholderText}>Djassa</Text></View>
            )}
            <View style={styles.pinnedBody}>
              <Text style={styles.pinnedTitle} numberOfLines={1}>{article.titre}</Text>
              <Text style={styles.pinnedPrice}>{formatFCFA(article.prix_actuel ?? article.prix)}</Text>
            </View>
          </TouchableOpacity>
        )}

        {/* Bannière séquestre */}
        {article && (
          <View style={styles.escrowBanner}>
            <Shield size={24} color={Couleurs.ink} />
            <Text style={styles.escrowText}>
              <Text style={styles.escrowStrong}>Transaction sécurisée : </Text>
              Utilisez le paiement sécurisé Djassa pour finaliser en toute sécurité.
            </Text>
          </View>
        )}

        {/* Messages */}
        <FlatList
          ref={flatListRef}
          data={messages}
          keyExtractor={(item) => item.id}
          contentContainerStyle={styles.messagesList}
          onContentSizeChange={() => flatListRef.current?.scrollToEnd({ animated: false })}
          renderItem={({ item }) => (
            <MessageRow
              message={item}
              myId={user?.id}
              articlePrice={article ? Number(article.prix_actuel ?? article.prix) : null}
            />
          )}
          ListEmptyComponent={loading ? <ActivityIndicator color={Couleurs.red} style={{ marginTop: 40 }} /> : null}
        />

        {/* Bandeau offre de prix */}
        {offerMode && (
          <View style={styles.offerBar}>
            <Tag size={20} color={Couleurs.ink} />
            <TextInput
              autoFocus
              style={styles.offerInput}
              value={offerAmount}
              onChangeText={setOfferAmount}
              onSubmitEditing={submitOffer}
              keyboardType="number-pad"
              placeholder="Montant en FCFA"
              placeholderTextColor={Couleurs.slate}
            />
            <TouchableOpacity onPress={submitOffer} style={styles.offerSend} accessibilityRole="button" accessibilityLabel="Envoyer l'offre">
              <Check size={20} color={Couleurs.white} strokeWidth={3} />
            </TouchableOpacity>
            <TouchableOpacity onPress={() => setOfferMode(false)} style={styles.offerCancel} accessibilityLabel="Annuler" accessibilityRole="button">
              <X size={20} color={Couleurs.ink} />
            </TouchableOpacity>
          </View>
        )}

        {/* Composer */}
        <View style={styles.composer}>
          <TouchableOpacity onPress={() => setOfferMode((v) => !v)} style={styles.tagButton} accessibilityRole="button" accessibilityLabel="Faire une offre de prix">
            <Tag size={20} color={Couleurs.ink} />
          </TouchableOpacity>
          <TextInput
            style={styles.composerInput}
            value={text}
            onChangeText={setText}
            onSubmitEditing={submitText}
            placeholder="Écrire un message…"
            placeholderTextColor={Couleurs.slate}
            returnKeyType="send"
            accessibilityLabel="Votre message"
          />
          <TouchableOpacity onPress={submitText} style={[styles.sendButton, !text.trim() && styles.sendButtonDisabled]} disabled={!text.trim()} accessibilityRole="button" accessibilityLabel="Envoyer">
            <ArrowRight size={20} color={Couleurs.white} />
          </TouchableOpacity>
        </View>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const BARTER_STATUS_STYLES = {
  pending: { label: 'En attente', bg: Couleurs.surface2, text: Couleurs.ink },
  accepted: { label: 'Acceptée', bg: Couleurs.surface1, text: Couleurs.success },
  countered: { label: 'Contre-offre', bg: Couleurs.surface2, text: Couleurs.ink },
  rejected: { label: 'Refusée', bg: Couleurs.surface1, text: Couleurs.red },
  completed: { label: 'Terminée', bg: Couleurs.black, text: Couleurs.white },
  cancelled: { label: 'Annulée', bg: Couleurs.surface1, text: Couleurs.slate },
};

function MessageRow({ message, myId, articlePrice }) {
  const mine = message.expediteur_id === myId;

  if (message.type === 'systeme') {
    return (
      <View style={styles.systemRow}>
        <Text style={styles.systemText}>{message.contenu}</Text>
      </View>
    );
  }

  if (message.type === 'carte_troc') {
    return <TrocCard message={message} myId={myId} />;
  }

  if (message.type === 'offre_prix') {
    const amount = Number(message.payload?.montant_fcfa ?? 0);
    const showOldPrice = Boolean(articlePrice) && articlePrice !== amount;
    return (
      <View style={[styles.offerCard, mine ? styles.offerCardMine : styles.offerCardTheirs]}>
        <Text style={styles.offerKicker}>Offre de négociation</Text>
        <View style={styles.offerAmountRow}>
          <Text style={styles.offerAmount}>{formatFCFA(amount)}</Text>
          {showOldPrice && <Text style={styles.offerOld}>{formatFCFA(articlePrice)}</Text>}
        </View>
        <Text style={styles.offerHint}>{mine ? 'En attente de la réponse du vendeur.' : 'Le vendeur peut accepter ou décliner depuis sa fiche.'}</Text>
      </View>
    );
  }

  return (
    <View style={[styles.bubbleRow, mine && styles.bubbleRowMine]}>
      <View style={[styles.bubble, mine ? styles.bubbleMine : styles.bubbleTheirs]}>
        <Text style={[styles.bubbleText, mine && styles.bubbleTextMine]}>{message.contenu}</Text>
      </View>
      <Text style={styles.bubbleTime}>{timeAgo(message.created_at)}</Text>
    </View>
  );
}

/** Carte de troc interactive dans le fil (accepter / refuser / contre-offre) */
function TrocCard({ message }) {
  const toast = useToast();
  const { user } = useAuth();
  const [offer, setOffer] = useState(null);
  const [counter, setCounter] = useState('');
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!message.offre_troc_id) return;
    let alive = true;
    const load = async () => {
      try {
        const { data } = await api.get(`/barter-offers/${message.offre_troc_id}`);
        if (alive) setOffer(data?.data ?? null);
      } catch {
        /* silencieux */
      }
    };
    load();
    const t = setInterval(load, 5000);
    return () => { alive = false; clearInterval(t); };
  }, [message.offre_troc_id]);

  const payload = message.payload ?? {};
  const status = offer?.statut ?? payload.statut_offre ?? 'pending';
  const statusMeta = BARTER_STATUS_STYLES[status] ?? BARTER_STATUS_STYLES.pending;
  const iAmSeller = offer ? offer.vendeur?.id === user?.id : false;
  const canAct = iAmSeller && ['pending', 'countered'].includes(status);
  const soulte = offer?.soulte_effective ?? payload.montant_soulte_fcfa ?? 0;

  const respond = async (action, montant) => {
    setPending(true);
    try {
      await api.patch(`/barter-offers/${message.offre_troc_id}/respond`, {
        action,
        montant_contre_offre_fcfa: montant,
      });
      toast.success(action === 'accept' ? 'Offre acceptée — articles verrouillés.' : action === 'reject' ? 'Offre refusée.' : 'Contre-offre envoyée.');
      const { data } = await api.get(`/barter-offers/${message.offre_troc_id}`);
      setOffer(data?.data ?? null);
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Action impossible.');
    } finally {
      setPending(false);
    }
  };

  return (
    <View style={styles.trocCard}>
      <View style={styles.trocHeader}>
        <ArrowLeftRight size={16} color={Couleurs.red} />
        <Text style={styles.trocKicker}>Proposition de troc</Text>
        <View style={[styles.statusPill, { backgroundColor: statusMeta.bg }]}>
          <Text style={[styles.statusPillText, { color: statusMeta.text }]}>{statusMeta.label.toUpperCase()}</Text>
        </View>
      </View>
      <View style={styles.trocBody}>
        {(payload.articles_offerts ?? []).map((a, i) => (
          <View key={i} style={styles.trocItem}>
            <Zap size={16} color={Couleurs.red} />
            <Text style={styles.trocItemText}>{a.titre ?? a}</Text>
          </View>
        ))}
        <View style={styles.soulteRow}>
          <View>
            <Text style={styles.soulteLabel}>SOULTE{Number(soulte) > 0 ? ' (TROC MIXTE)' : ' (TROC PUR)'}</Text>
            <Text style={styles.soulteValue}>{formatFCFA(soulte)}</Text>
          </View>
        </View>

        {canAct && (
          <>
            <View style={styles.trocActions}>
              <TouchableOpacity style={styles.trocReject} disabled={pending} onPress={() => respond('reject')} accessibilityRole="button">
                <X size={16} color={Couleurs.ink} strokeWidth={3} />
                <Text style={styles.trocRejectText}>Refuser</Text>
              </TouchableOpacity>
              <TouchableOpacity style={styles.trocAccept} disabled={pending} onPress={() => respond('accept')} accessibilityRole="button">
                <Check size={16} color={Couleurs.white} strokeWidth={3} />
                <Text style={styles.trocAcceptText}>Accepter</Text>
              </TouchableOpacity>
            </View>
            <View style={styles.counterRow}>
              <TextInput
                style={styles.counterInput}
                value={counter}
                onChangeText={setCounter}
                keyboardType="number-pad"
                placeholder="Contre-offre FCFA…"
                placeholderTextColor={Couleurs.slate}
              />
              <TouchableOpacity style={[styles.counterButton, !counter && styles.sendButtonDisabled]} disabled={!counter || pending} onPress={() => respond('counter', Number(counter))} accessibilityRole="button">
                <Text style={styles.counterButtonText}>Contre-offrir</Text>
              </TouchableOpacity>
            </View>
          </>
        )}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  flex: { flex: 1 },
  header: {
    flexDirection: 'row', alignItems: 'center', gap: 8,
    backgroundColor: Couleurs.white,
    paddingHorizontal: 8, paddingVertical: 6,
  },
  backButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  headerAvatar: { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2 },
  headerInitials: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  headerBody: { flex: 1, minWidth: 0 },
  headerName: { fontFamily: Polices.jakartaBold, fontSize: 16, color: Couleurs.black },
  headerArticle: { fontSize: 12, fontFamily: Polices.inter, color: Couleurs.slate, marginTop: 1 },
  trocButton: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 5, backgroundColor: Couleurs.red, borderRadius: 999, paddingHorizontal: 14, minHeight: 44 },
  trocButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },

  pinned: { flexDirection: 'row', alignItems: 'center', gap: 12, marginHorizontal: 12, marginTop: 8, padding: 10, borderRadius: 18, backgroundColor: Couleurs.surface1 },
  pinnedImage: { width: 52, height: 52, borderRadius: 12, backgroundColor: Couleurs.surface2 },
  pinnedPlaceholder: { alignItems: 'center', justifyContent: 'center' },
  pinnedPlaceholderText: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.slate },
  pinnedBody: { flex: 1, minWidth: 0 },
  pinnedTitle: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  pinnedPrice: { fontFamily: Polices.jakarta, fontSize: 15, color: Couleurs.ink, marginTop: 2 },

  escrowBanner: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, marginHorizontal: 12, marginTop: 10, padding: 12, borderRadius: 16, backgroundColor: Couleurs.surface1 },
  escrowText: { flex: 1, fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.ink },
  escrowStrong: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },

  messagesList: { padding: 16, gap: 10, paddingBottom: 20 },

  systemRow: { alignItems: 'center', marginVertical: 4 },
  systemText: { backgroundColor: Couleurs.surface2, color: Couleurs.ink, borderRadius: 999, paddingHorizontal: 14, paddingVertical: 8, fontSize: 12, fontFamily: Polices.interMedium, maxWidth: '88%', textAlign: 'center', overflow: 'hidden' },

  bubbleRow: { alignItems: 'flex-start', marginVertical: 1 },
  bubbleRowMine: { alignItems: 'flex-end' },
  bubble: { maxWidth: '78%', borderRadius: 18, paddingHorizontal: 14, paddingVertical: 10 },
  bubbleMine: { backgroundColor: Couleurs.red, borderBottomRightRadius: 6 },
  bubbleTheirs: { backgroundColor: Couleurs.surface2, borderBottomLeftRadius: 6 },
  bubbleText: { fontFamily: Polices.inter, fontSize: 14, lineHeight: 20, color: Couleurs.ink },
  bubbleTextMine: { color: Couleurs.white },
  bubbleTime: { fontSize: 12, color: Couleurs.slate, marginTop: 4, fontFamily: Polices.inter },

  offerCard: { maxWidth: '88%', borderRadius: 18, paddingHorizontal: 16, paddingVertical: 14, marginVertical: 2, backgroundColor: Couleurs.surface1 },
  offerCardMine: { alignSelf: 'flex-end' },
  offerCardTheirs: { alignSelf: 'flex-start' },
  offerKicker: { fontSize: 16, fontFamily: Polices.jakartaBold, color: Couleurs.ink },
  offerAmountRow: { flexDirection: 'row', alignItems: 'baseline', gap: 8, flexWrap: 'wrap', marginTop: 6 },
  offerAmount: { fontFamily: Polices.jakarta, fontSize: 22, color: Couleurs.red },
  offerOld: { fontFamily: Polices.inter, fontSize: 14, color: Couleurs.slate, textDecorationLine: 'line-through' },
  offerHint: { fontSize: 12, lineHeight: 17, color: Couleurs.slate, marginTop: 6, fontFamily: Polices.inter },

  trocCard: { maxWidth: '92%', alignSelf: 'flex-start', borderRadius: 18, backgroundColor: Couleurs.surface1, overflow: 'hidden', marginVertical: 2 },
  trocHeader: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 14, paddingTop: 12 },
  trocKicker: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  statusPill: { marginLeft: 'auto', borderRadius: 999, paddingHorizontal: 8, paddingVertical: 2 },
  statusPillText: { fontSize: 12, fontFamily: Polices.jakartaBold, letterSpacing: 0.8 },
  trocBody: { padding: 14, gap: 6 },
  trocItem: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  trocItemText: { fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black, flexShrink: 1 },
  soulteRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', backgroundColor: Couleurs.white, borderRadius: 12, padding: 10, marginTop: 4 },
  soulteLabel: { fontSize: 12, color: Couleurs.slate, letterSpacing: 0.6, fontFamily: Polices.interSemi },
  soulteValue: { fontFamily: Polices.jakarta, fontSize: 16, color: Couleurs.black, marginTop: 1 },
  trocActions: { flexDirection: 'row', gap: 8, marginTop: 8 },
  trocReject: { flex: 1, flexDirection: 'row', gap: 5, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 999, height: 48 },
  trocRejectText: { color: Couleurs.ink, fontFamily: Polices.jakartaBold, fontSize: 13 },
  trocAccept: { flex: 1, flexDirection: 'row', gap: 5, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 999, height: 48 },
  trocAcceptText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  counterRow: { flexDirection: 'row', gap: 6, marginTop: 8 },
  counterInput: { flex: 1, height: 48, backgroundColor: Couleurs.white, borderRadius: 12, paddingHorizontal: 12, fontFamily: Polices.inter, fontSize: 13, color: Couleurs.black },
  counterButton: { justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 12, paddingHorizontal: 14, minHeight: 48 },
  counterButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },

  offerBar: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: Couleurs.surface1, paddingHorizontal: 12, paddingVertical: 10 },
  offerInput: { flex: 1, height: 48, backgroundColor: Couleurs.white, borderRadius: 12, paddingHorizontal: 12, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.ink },
  offerSend: { width: 44, height: 44, borderRadius: 22, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center' },
  offerCancel: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },

  composer: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: Couleurs.white, paddingHorizontal: 10, paddingVertical: 8 },
  tagButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  composerInput: { flex: 1, minHeight: 48, backgroundColor: Couleurs.surface2, borderRadius: 24, paddingHorizontal: 16, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black },
  sendButton: { width: 48, height: 48, borderRadius: 24, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center' },
  sendButtonDisabled: { opacity: 0.35 },
});
