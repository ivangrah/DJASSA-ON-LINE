import { useEffect, useState } from 'react';
import {
  ActivityIndicator, FlatList, Image, SafeAreaView, StyleSheet, Text, TouchableOpacity, View,
} from 'react-native';
import { useNavigation } from '@react-navigation/native';
import { MessageCircle } from 'lucide-react-native';
import { api } from '../api';
import { useAuth } from '../context/AuthContext';
import { timeAgo } from '../lib/format';
import { Couleurs, Polices } from '../theme';

/** Initiales d'un nom (même logique que le composant Avatar partagé, rendu surface2 local) */
const initialsOf = (name) => (name ?? '?')
  .split(' ')
  .filter(Boolean)
  .slice(0, 2)
  .map((p) => p[0]?.toUpperCase())
  .join('');

/** Inbox Djassa — conversations avec contexte article */
export default function MessagesScreen() {
  const navigation = useNavigation();
  const { isAuthenticated } = useAuth();
  const [conversations, setConversations] = useState([]);
  const [loading, setLoading] = useState(true);

  const load = async () => {
    try {
      const { data } = await api.get('/messages/conversations');
      setConversations(data?.conversations ?? []);
    } catch {
      // silencieux
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (!isAuthenticated) return;
    let alive = true;
    const poll = async () => {
      try {
        const { data } = await api.get('/messages/conversations');
        if (alive) setConversations(data?.conversations ?? []);
      } catch {
        /* silencieux */
      }
    };
    load();
    const t = setInterval(poll, 8000);
    return () => { alive = false; clearInterval(t); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthenticated]);

  if (!isAuthenticated) {
    return (
      <SafeAreaView style={styles.centered}>
        <Text style={styles.emptyTitle}>Connectez-vous pour négocier</Text>
        <Text style={styles.emptyHint}>Vos propositions de troc et discussions apparaîtront ici.</Text>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.header}>
        <Text style={styles.kicker}>Messages</Text>
        <Text style={styles.count}>{conversations.length} conversation{conversations.length !== 1 ? 's' : ''}</Text>
      </View>

      <FlatList
        data={conversations}
        keyExtractor={(item) => `${item.with?.id}-${item.article?.id ?? 'global'}`}
        contentContainerStyle={styles.list}
        ListEmptyComponent={loading ? <ActivityIndicator color={Couleurs.red} style={{ marginTop: 48 }} /> : (
          <View style={styles.centeredState}>
            <MessageCircle size={36} color={Couleurs.slate} />
            <Text style={styles.emptyTitle}>Aucune conversation</Text>
            <Text style={styles.emptyHint}>Proposez un troc depuis une fiche article, ou écrivez à un vendeur.</Text>
          </View>
        )}
        renderItem={({ item }) => (
          <TouchableOpacity
            style={[styles.row, item.non_lus > 0 && styles.rowUnread]}
            onPress={() => navigation.navigate('Thread', { partnerId: item.with?.id, articleId: item.article?.id ?? null })}
            accessibilityRole="button"
          >
            <View style={styles.avatar}>
              <Text style={styles.avatarInitials}>{initialsOf(item.with?.nom)}</Text>
            </View>
            <View style={styles.rowBody}>
              <Text style={styles.rowName} numberOfLines={1}>{item.with?.nom}</Text>
              {item.article && <Text style={styles.rowArticle} numberOfLines={1}>{item.article.titre}</Text>}
              <Text style={styles.rowPreview} numberOfLines={2}>{item.dernier_message?.contenu}</Text>
            </View>
            <View style={styles.rowRight}>
              {item.article && <Image source={{ uri: item.article.images?.[0] ?? item.article.image_principale }} style={styles.rowThumb} />}
              <Text style={styles.rowTime}>{timeAgo(item.dernier_message?.created_at)}</Text>
              {item.non_lus > 0 && (
                <View style={styles.unread}><Text style={styles.unreadText}>{item.non_lus}</Text></View>
              )}
            </View>
          </TouchableOpacity>
        )}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.cloud },
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 8, padding: 24, backgroundColor: Couleurs.cloud },
  centeredState: { alignItems: 'center', gap: 8, paddingVertical: 48 },
  header: { paddingHorizontal: 16, paddingTop: 12, paddingBottom: 10, backgroundColor: Couleurs.white },
  kicker: { fontFamily: Polices.jakarta, fontSize: 24, color: Couleurs.black },
  count: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.inter, marginTop: 2 },
  list: { padding: 12, gap: 8, paddingBottom: 24 },
  emptyTitle: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.black },
  emptyHint: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, textAlign: 'center', paddingHorizontal: 32 },
  row: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, backgroundColor: Couleurs.white, borderRadius: 18, padding: 12 },
  rowUnread: { backgroundColor: Couleurs.surface2 },
  avatar: { width: 48, height: 48, borderRadius: 24, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2 },
  avatarInitials: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.slate },
  rowBody: { flex: 1, minWidth: 0 },
  rowName: { fontFamily: Polices.jakartaBold, fontSize: 15, lineHeight: 19, color: Couleurs.black },
  rowArticle: { fontSize: 12, fontFamily: Polices.interSemi, color: Couleurs.slate, marginTop: 1 },
  rowPreview: { fontSize: 13, lineHeight: 18, color: Couleurs.slate, fontFamily: Polices.inter, marginTop: 2 },
  rowRight: { alignItems: 'flex-end', gap: 4, flexShrink: 0 },
  rowTime: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.inter },
  unread: { minWidth: 22, height: 22, borderRadius: 11, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 6 },
  unreadText: { color: Couleurs.white, fontSize: 12, fontFamily: Polices.jakartaBold },
  rowThumb: { width: 44, height: 44, borderRadius: 12, backgroundColor: Couleurs.surface2 },
});
