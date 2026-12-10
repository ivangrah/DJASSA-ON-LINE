import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator, FlatList, SafeAreaView, ScrollView, StyleSheet,
  Text, TextInput, TouchableOpacity, View,
} from 'react-native';
import {
  ChevronRight, LifeBuoy, Lock, Send, Ticket,
} from 'lucide-react-native';
import { useNavigation } from '@react-navigation/native';

import { api } from '../api';
import { useToast } from '../context/ToastContext';
import { Couleurs, Ombres, Polices } from '../theme';

/** Catégories — la liste fait foi dans le service (models/schemas/support_ticket.schema.json). */
const CATEGORIES = [
  { value: 'probleme_commande', label: 'Problème de commande' },
  { value: 'probleme_livraison', label: 'Problème de livraison' },
  { value: 'probleme_paiement', label: 'Problème de paiement' },
  { value: 'probleme_compte', label: 'Problème de compte' },
  { value: 'probleme_boutique', label: 'Problème de boutique' },
  { value: 'contestation_produit', label: 'Contestation produit' },
  { value: 'autre', label: 'Autre demande' },
];

const PRIORITES = [
  { value: 'basse', label: 'Basse' },
  { value: 'normale', label: 'Normale' },
  { value: 'haute', label: 'Haute' },
];

const STATUTS = {
  ouvert: { label: 'Ouvert', bg: Couleurs.red, fg: Couleurs.white },
  traite: { label: 'Traité', bg: Couleurs.black, fg: Couleurs.white },
  clos: { label: 'Clos', bg: Couleurs.surface2, fg: Couleurs.slate },
};

function formatDate(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '—';
  return d.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });
}

function StatutPill({ statut }) {
  const meta = STATUTS[statut] ?? STATUTS.clos;
  return (
    <View style={[styles.pill, { backgroundColor: meta.bg }]}>
      <Text style={[styles.pillText, { color: meta.fg }]}>{meta.label.toUpperCase()}</Text>
    </View>
  );
}

/** Écran principal : liste des tickets du demandeur + ouverture d'un ticket. */
export default function SupportScreen() {
  const toast = useToast();
  const navigation = useNavigation();
  const [tickets, setTickets] = useState([]);
  const [loading, setLoading] = useState(true);
  const [envoi, setEnvoi] = useState(false);
  const [categorie, setCategorie] = useState('probleme_commande');
  const [priorite, setPriorite] = useState('normale');
  const [sujet, setSujet] = useState('');
  const [message, setMessage] = useState('');

  const charger = useCallback(async () => {
    try {
      const { data } = await api.get('/support/tickets');
      setTickets(data?.data ?? []);
    } catch {
      toast.error('Service client indisponible.');
    } finally {
      setLoading(false);
    }
  }, [toast]);

  useEffect(() => {
    charger();
  }, [charger]);

  const envoyer = async () => {
    if (sujet.trim().length < 3 || message.trim().length < 10) {
      toast.error('Sujet (3 caractères min.) et message (10 min.) requis.');
      return;
    }
    setEnvoi(true);
    try {
      await api.post('/support/tickets', {
        categorie,
        sujet: sujet.trim(),
        message: message.trim(),
        priorite,
      });
      setSujet('');
      setMessage('');
      toast.success('Demande envoyée.');
      charger();
    } catch (e) {
      const errs = e.response?.data?.errors;
      const detail = errs
        ? Object.values(errs).flat().join(' · ')
        : (e.response?.data?.message ?? "Votre demande n'a pas pu être envoyée.");
      toast.error(detail);
    } finally {
      setEnvoi(false);
    }
  };

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
        <View style={styles.header}>
          <View style={styles.headerIcon}>
            <LifeBuoy size={26} color={Couleurs.white} />
          </View>
          <View style={styles.headerBody}>
            <Text style={styles.headerTitle}>Service client</Text>
            <Text style={styles.headerHint}>
              Un problème de commande, de livraison ou de paiement ? Écrivez-nous, nous répondons ici.
            </Text>
          </View>
        </View>

        {/* --- Formulaire --- */}
        <View style={styles.card}>
          <Text style={styles.cardTitle}>Ouvrir une demande</Text>

          <Text style={styles.label}>Catégorie</Text>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chipRow}>
            {CATEGORIES.map((c) => (
              <TouchableOpacity
                key={c.value}
                style={[styles.chip, categorie === c.value && styles.chipActive]}
                onPress={() => setCategorie(c.value)}
                accessibilityRole="button"
                accessibilityState={{ selected: categorie === c.value }}
              >
                <Text style={[styles.chipText, categorie === c.value && styles.chipTextActive]}>{c.label}</Text>
              </TouchableOpacity>
            ))}
          </ScrollView>

          <Text style={styles.label}>Priorité</Text>
          <View style={styles.prioRow}>
            {PRIORITES.map((p) => (
              <TouchableOpacity
                key={p.value}
                style={[styles.prioBtn, priorite === p.value && styles.prioBtnActive]}
                onPress={() => setPriorite(p.value)}
                accessibilityRole="button"
                accessibilityState={{ selected: priorite === p.value }}
              >
                <Text style={[styles.prioText, priorite === p.value && styles.prioTextActive]}>{p.label}</Text>
              </TouchableOpacity>
            ))}
          </View>

          <Text style={styles.label}>Sujet</Text>
          <TextInput
            style={styles.input}
            value={sujet}
            onChangeText={setSujet}
            placeholder="Résumez votre problème en une phrase"
            placeholderTextColor={Couleurs.slate}
            maxLength={180}
          />

          <Text style={styles.label}>Message</Text>
          <TextInput
            style={[styles.input, styles.inputMultiline]}
            value={message}
            onChangeText={setMessage}
            placeholder="Décrivez la situation : date, article concerné, ce que vous avez déjà essayé."
            placeholderTextColor={Couleurs.slate}
            multiline
            numberOfLines={5}
            maxLength={5000}
            textAlignVertical="top"
          />
          <Text style={styles.warn}>
            Ne communiquez jamais votre code PIN ni vos informations de paiement.
          </Text>

          <TouchableOpacity
            style={[styles.submit, envoi && styles.submitDisabled]}
            onPress={envoyer}
            disabled={envoi}
            accessibilityRole="button"
          >
            {envoi ? (
              <ActivityIndicator color={Couleurs.white} />
            ) : (
              <>
                <Send size={18} color={Couleurs.white} />
                <Text style={styles.submitText}>Envoyer la demande</Text>
              </>
            )}
          </TouchableOpacity>
        </View>

        {/* --- Mes demandes --- */}
        <Text style={styles.sectionTitle}>Mes demandes</Text>
        {loading ? (
          <ActivityIndicator color={Couleurs.red} style={{ marginTop: 24 }} />
        ) : tickets.length === 0 ? (
          <View style={styles.emptyCard}>
            <Ticket size={26} color={Couleurs.slate} />
            <Text style={styles.emptyTitle}>Aucune demande pour l'instant</Text>
            <Text style={styles.emptyHint}>Ouvrez une demande, notre équipe vous répondra dans le fil.</Text>
          </View>
        ) : (
          <FlatList
            data={tickets}
            keyExtractor={(t) => t.id}
            scrollEnabled={false}
            ItemSeparatorComponent={() => <View style={{ height: 8 }} />}
            renderItem={({ item }) => (
              <TouchableOpacity
                style={styles.ticketCard}
                onPress={() => navigation.navigate('SupportThread', { id: item.id })}
                accessibilityRole="button"
                accessibilityLabel={`Ouvrir la demande ${item.sujet}`}
              >
                <View style={styles.ticketTop}>
                  <Ticket size={20} color={Couleurs.red} />
                  <Text style={styles.ticketSujet} numberOfLines={2}>{item.sujet}</Text>
                  <ChevronRight size={18} color={Couleurs.slate} />
                </View>
                <View style={styles.ticketMeta}>
                  <StatutPill statut={item.statut} />
                  {item.priorite === 'haute' && (
                    <View style={[styles.pill, { backgroundColor: Couleurs.redSoft }]}>
                      <Text style={[styles.pillText, { color: Couleurs.red }]}>HAUTE</Text>
                    </View>
                  )}
                  <Text style={styles.ticketDate}>{formatDate(item.created_at)}</Text>
                </View>
              </TouchableOpacity>
            )}
          />
        )}
      </ScrollView>
    </SafeAreaView>
  );
}

/** Fil de conversation d'un ticket (appelé depuis la liste). */
export function TicketThreadScreen({ route }) {
  const toast = useToast();
  const { id } = route.params ?? {};
  const [ticket, setTicket] = useState(null);
  const [loading, setLoading] = useState(true);
  const [texte, setTexte] = useState('');
  const [envoi, setEnvoi] = useState(false);

  const charger = useCallback(async () => {
    try {
      const { data } = await api.get(`/support/tickets/${id}`);
      setTicket(data?.data ?? null);
    } catch {
      toast.error('Ticket introuvable ou inaccessible.');
    } finally {
      setLoading(false);
    }
  }, [id, toast]);

  useEffect(() => {
    charger();
  }, [charger]);

  const repondre = async () => {
    const contenu = texte.trim();
    if (!contenu) return;
    setEnvoi(true);
    try {
      await api.post(`/support/tickets/${id}/messages`, { message: contenu });
      setTexte('');
      charger();
    } catch {
      toast.error("Votre réponse n'a pas pu être envoyée.");
    } finally {
      setEnvoi(false);
    }
  };

  const clos = ticket?.statut === 'clos';

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <View style={styles.threadHeader}>
        <Text style={styles.threadTitle} numberOfLines={2}>{ticket?.sujet ?? 'Demande'}</Text>
        {ticket && <StatutPill statut={ticket.statut} />}
      </View>

      <ScrollView contentContainerStyle={styles.scroll} style={{ flex: 1 }}>
        {loading ? (
          <ActivityIndicator color={Couleurs.red} style={{ marginTop: 24 }} />
        ) : (
          (ticket?.messages ?? []).map((m) => {
            const moi = m.auteur_type === 'demandeur';
            return (
              <View key={m.id} style={[styles.msgRow, moi && styles.msgRowMe]}>
                <View style={[styles.msgBubble, moi ? styles.msgMine : styles.msgTheirs]}>
                  <Text style={[styles.msgMeta, moi && styles.msgMetaMe]}>
                    {moi ? 'Vous' : 'Service client'} · {formatDate(m.created_at)}
                  </Text>
                  <Text style={[styles.msgText, moi && styles.msgTextMe]}>{m.contenu}</Text>
                </View>
              </View>
            );
          })
        )}
      </ScrollView>

      <View style={styles.composer}>
        {clos ? (
          <View style={styles.closedNote}>
            <Lock size={18} color={Couleurs.slate} />
            <Text style={styles.closedText}>Ce ticket est clos. Ouvrez-en un nouveau.</Text>
          </View>
        ) : (
          <>
            <TextInput
              style={[styles.input, styles.inputMultiline]}
              value={texte}
              onChangeText={setTexte}
              placeholder="Répondez au service client…"
              placeholderTextColor={Couleurs.slate}
              multiline
              maxLength={5000}
              textAlignVertical="top"
            />
            <TouchableOpacity
              style={[styles.submit, (envoi || !texte.trim()) && styles.submitDisabled]}
              onPress={repondre}
              disabled={envoi || !texte.trim()}
              accessibilityRole="button"
            >
              {envoi ? (
                <ActivityIndicator color={Couleurs.white} />
              ) : (
                <>
                  <Send size={18} color={Couleurs.white} />
                  <Text style={styles.submitText}>Envoyer</Text>
                </>
              )}
            </TouchableOpacity>
          </>
        )}
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  scroll: { padding: 14, gap: 10, paddingBottom: 28 },

  header: { flexDirection: 'row', gap: 12, alignItems: 'flex-start', paddingVertical: 6 },
  headerIcon: { width: 48, height: 48, borderRadius: 14, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center' },
  headerBody: { flex: 1, minWidth: 0 },
  headerTitle: { fontFamily: Polices.jakarta, fontSize: 22, color: Couleurs.ink },
  headerHint: { fontSize: 13, color: Couleurs.slate, marginTop: 3, lineHeight: 18, fontFamily: Polices.inter },

  card: { backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 14, ...Ombres.card },
  cardTitle: { fontFamily: Polices.jakartaBold, fontSize: 16, color: Couleurs.ink, marginBottom: 8 },
  label: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.slate, marginTop: 12, marginBottom: 6, textTransform: 'uppercase', letterSpacing: 0.6 },

  chipRow: { gap: 8, paddingVertical: 2 },
  chip: { minHeight: 44, justifyContent: 'center', paddingHorizontal: 13, borderRadius: 999, backgroundColor: Couleurs.white },
  chipActive: { backgroundColor: Couleurs.black },
  chipText: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.ink },
  chipTextActive: { color: Couleurs.white },

  prioRow: { flexDirection: 'row', gap: 8 },
  prioBtn: { flex: 1, minHeight: 44, alignItems: 'center', justifyContent: 'center', borderRadius: 12, backgroundColor: Couleurs.white },
  prioBtnActive: { backgroundColor: Couleurs.red },
  prioText: { fontFamily: Polices.interSemi, fontSize: 13, color: Couleurs.ink },
  prioTextActive: { color: Couleurs.white },

  input: {
    minHeight: 48, borderRadius: 12, backgroundColor: Couleurs.white, paddingHorizontal: 14, paddingVertical: 12,
    fontFamily: Polices.inter, fontSize: 14, color: Couleurs.ink, borderWidth: 1, borderColor: 'rgba(18,18,18,0.08)',
  },
  inputMultiline: { minHeight: 110 },
  warn: { fontSize: 12, color: Couleurs.slate, marginTop: 6, fontFamily: Polices.inter },

  submit: {
    flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8,
    minHeight: 50, borderRadius: 14, backgroundColor: Couleurs.red, marginTop: 14,
  },
  submitDisabled: { opacity: 0.5 },
  submitText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },

  sectionTitle: { fontFamily: Polices.jakartaBold, fontSize: 16, color: Couleurs.ink, marginTop: 8 },

  emptyCard: { alignItems: 'center', gap: 6, backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 24 },
  emptyTitle: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  emptyHint: { fontSize: 13, color: Couleurs.slate, textAlign: 'center', fontFamily: Polices.inter },

  ticketCard: { backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 12 },
  ticketTop: { flexDirection: 'row', alignItems: 'center', gap: 9 },
  ticketSujet: { flex: 1, fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.black },
  ticketMeta: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 9 },
  ticketDate: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.inter },

  pill: { borderRadius: 999, paddingHorizontal: 9, paddingVertical: 3 },
  pillText: { fontSize: 11, fontFamily: Polices.jakartaBold, letterSpacing: 0.6 },

  threadHeader: { paddingHorizontal: 14, paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: 'rgba(18,18,18,0.08)', gap: 6 },
  threadTitle: { fontFamily: Polices.jakarta, fontSize: 17, color: Couleurs.ink },

  msgRow: { flexDirection: 'row', marginBottom: 10 },
  msgRowMe: { justifyContent: 'flex-end' },
  msgBubble: { maxWidth: '86%', borderRadius: 16, paddingHorizontal: 13, paddingVertical: 10 },
  msgMine: { backgroundColor: Couleurs.red },
  msgTheirs: { backgroundColor: Couleurs.surface1 },
  msgMeta: { fontSize: 11, color: Couleurs.slate, fontFamily: Polices.interSemi, marginBottom: 4 },
  msgMetaMe: { color: 'rgba(255,255,255,0.8)', textAlign: 'right' },
  msgText: { fontSize: 14, color: Couleurs.ink, lineHeight: 20, fontFamily: Polices.inter },
  msgTextMe: { color: Couleurs.white },

  composer: { padding: 14, borderTopWidth: 1, borderTopColor: 'rgba(18,18,18,0.08)' },
  closedNote: { flexDirection: 'row', alignItems: 'center', gap: 9, backgroundColor: Couleurs.surface1, borderRadius: 14, padding: 13 },
  closedText: { flex: 1, fontSize: 13, color: Couleurs.slate, fontFamily: Polices.inter },
});
