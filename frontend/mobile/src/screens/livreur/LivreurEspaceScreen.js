import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator, Alert, Image, ScrollView, StyleSheet, Text, TextInput, TouchableOpacity, View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import { AlertTriangle, Check, ChevronLeft, RefreshCw, Truck } from 'lucide-react-native';
import { api, API_BASE, getToken } from '../../api';
import { useToast } from '../../context/ToastContext';
import { formatFCFA, timeAgo } from '../../lib/format';
import { Couleurs, Polices } from '../../theme';
import ErrorState from '../../components/ErrorState';

const MISSION_LABELS = {
  proposee: 'Proposée',
  acceptee: 'Acceptée',
  en_cours: 'En cours',
  livree: 'Livrée',
  refusee: 'Refusée',
  annulee: 'Annulée',
  echec: 'Échec',
};

const HISTO_LABELS = {
  ...MISSION_LABELS,
};

/** Photo livreur : flux privé authentifié → data URI locale. Dégrade en initiales si le flux échoue. */
async function fetchLivreurPhoto(missionId) {
  const token = await getToken();
  const response = await fetch(`${API_BASE}/livreur/missions/${missionId}/livreur-photo`, {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  });
  if (!response.ok) throw new Error('Photo introuvable');
  const blob = await response.blob();
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(new Error('Lecture photo impossible'));
    reader.readAsDataURL(blob);
  });
}

/** Espace livreur approuvé : grille tarifaire, missions, suivi et présentation COD. */
export default function LivreurEspaceScreen() {
  const navigation = useNavigation();
  const toast = useToast();
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [tarifs, setTarifs] = useState([]);
  const [zones, setZones] = useState([]);
  const [amounts, setAmounts] = useState({});
  const [savingTarifs, setSavingTarifs] = useState(false);
  const [missions, setMissions] = useState([]);
  const [hasActivePlan, setHasActivePlan] = useState(false);
  const [fonds, setFonds] = useState(0);
  const [selected, setSelected] = useState(null);
  const [suivi, setSuivi] = useState(null);
  const [photoUri, setPhotoUri] = useState(null);
  const [codResume, setCodResume] = useState(null);
  const [busyAction, setBusyAction] = useState(false);

  const loadAll = useCallback(async () => {
    setLoading(true);
    setLoadError(false);
    try {
      const [tarifsRes, candidatureRes, missionsRes, meRes, profilRes] = await Promise.all([
        api.get('/livreur/tarifs'),
        api.get('/livreur/candidature'),
        api.get('/livreur/missions'),
        api.get('/abonnements/me'),
        api.get('/auth/me'),
      ]);
      const grille = tarifsRes.data?.data ?? [];
      setTarifs(grille);
      const initialAmounts = {};
      grille.forEach((t) => { initialAmounts[t.commune] = String(Math.round(Number(t.montant_fcfa))); });
      setAmounts(initialAmounts);
      setZones(candidatureRes.data?.data?.zones_couvertes ?? []);
      setMissions(missionsRes.data?.data ?? []);
      setHasActivePlan(Boolean(meRes.data?.has_active_livreur_plan));
      setFonds(Number(profilRes.data?.data?.solde_portefeuille ?? profilRes.data?.data?.user?.solde_portefeuille ?? 0));
    } catch {
      setLoadError(true);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { loadAll(); }, [loadAll]);

  const communes = [...new Set([...zones, ...tarifs.map((t) => t.commune)])];

  const saveTarifs = async () => {
    const lignes = communes
      .map((commune) => ({ commune, montant: Number(String(amounts[commune] ?? '').replace(/\s/g, '')) }))
      .filter((l) => l.montant > 0);
    if (lignes.length === 0) {
      toast.error('Saisissez au moins un tarif supérieur à 0 FCFA.');
      return;
    }
    setSavingTarifs(true);
    try {
      const { data } = await api.put('/livreur/tarifs', {
        tarifs: lignes.map((l) => ({ commune: l.commune, montant_fcfa: l.montant })),
      });
      const grille = data?.data ?? lignes;
      setTarifs(grille);
      toast.success('Grille tarifaire enregistrée.');
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Enregistrement des tarifs impossible.');
    } finally {
      setSavingTarifs(false);
    }
  };

  const openMission = async (mission) => {
    setSelected(mission);
    setSuivi(null);
    setPhotoUri(null);
    setCodResume(null);
    try {
      const { data } = await api.get(`/livreur/missions/${mission.id}/suivi`);
      setSuivi(data?.data ?? null);
    } catch {
      setSuivi(null);
    }
    fetchLivreurPhoto(mission.id).then(setPhotoUri).catch(() => setPhotoUri(null));
    loadCod(mission.transaction_ref);
  };

  const loadCod = async (transactionRef) => {
    if (!transactionRef) return;
    try {
      const { data } = await api.get(`/escrow/transactions/${transactionRef}/cod`);
      setCodResume(data?.data ?? null);
    } catch {
      setCodResume(null);
    }
  };

  const missionAction = async (action, successMessage) => {
    if (!selected || busyAction) return;
    setBusyAction(true);
    try {
      await api.post(`/livreur/missions/${selected.id}/${action}`, {});
      toast.success(successMessage);
      const { data } = await api.get('/livreur/missions');
      const rows = data?.data ?? [];
      setMissions(rows);
      const refreshed = rows.find((m) => m.id === selected.id) ?? null;
      setSelected(refreshed);
      if (refreshed) {
        const suiviRes = await api.get(`/livreur/missions/${refreshed.id}/suivi`).catch(() => null);
        setSuivi(suiviRes?.data?.data ?? null);
        loadCod(refreshed.transaction_ref);
      }
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Action impossible pour le moment.');
    } finally {
      setBusyAction(false);
    }
  };

  const confirmerLivree = () => {
    Alert.alert(
      'Marquer comme livrée ?',
      'Confirmez que le colis a été remis à l’acheteur. Le vendeur saisira ensuite le code PIN pour libérer les fonds.',
      [
        { text: 'Annuler', style: 'cancel' },
        {
          text: 'Confirmer',
          style: 'default',
          onPress: () => missionAction('livree', 'Mission marquée livrée. Le vendeur doit maintenant saisir le code PIN.'),
        },
      ],
    );
  };

  const presenterCod = async () => {
    if (!selected || busyAction) return;
    setBusyAction(true);
    try {
      await api.post(`/escrow/transactions/${selected.transaction_ref}/cod/presenter`, {});
      toast.success('Encaissement présenté à l’acheteur.');
      loadCod(selected.transaction_ref);
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Présentation impossible pour le moment.');
    } finally {
      setBusyAction(false);
    }
  };

  const header = (
    <View style={styles.header}>
      <TouchableOpacity onPress={() => navigation.goBack()} style={styles.backButton} accessibilityRole="button" accessibilityLabel="Retour">
        <ChevronLeft size={24} color={Couleurs.black} />
      </TouchableOpacity>
      <Text style={styles.headerTitle}>Espace livreur</Text>
      <TouchableOpacity onPress={loadAll} style={styles.refreshButton} accessibilityRole="button" accessibilityLabel="Actualiser">
        <RefreshCw size={20} color={Couleurs.ink} />
      </TouchableOpacity>
    </View>
  );

  if (loading) {
    return (
      <SafeAreaView style={styles.safe}>
        {header}
        <View style={styles.centered}><ActivityIndicator color={Couleurs.red} size="large" /></View>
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
          onPress={loadAll}
        />
      </SafeAreaView>
    );
  }

  const actionButtons = [];
  if (selected?.statut === 'proposee') {
    actionButtons.push(
      { label: 'Accepter la mission', run: () => missionAction('accept', 'Mission acceptée.') },
      { label: 'Refuser la mission', ghost: true, run: () => missionAction('refuse', 'Mission refusée.') },
    );
  } else if (selected?.statut === 'acceptee') {
    actionButtons.push({ label: 'Démarrer la mission', run: () => missionAction('start', 'Mission démarrée.') });
  } else if (selected?.statut === 'en_cours') {
    actionButtons.push(
      { label: 'Marquer comme livrée', run: confirmerLivree },
      { label: 'Signaler un échec', ghost: true, run: () => missionAction('echec', 'Échec signalé.') },
    );
  } else if (selected?.statut === 'echec') {
    actionButtons.push({ label: 'Reprendre la mission', run: () => missionAction('reprise', 'Mission reprise.') });
  }

  const livreurInitial = (suivi?.livreur?.prenom ?? '?').charAt(0).toUpperCase();

  const stats = {
    aTraiter: missions.filter((m) => m.statut === 'proposee').length,
    enCours: missions.filter((m) => m.statut === 'acceptee' || m.statut === 'en_cours').length,
    echecs: missions.filter((m) => m.statut === 'echec').length,
    livrees: missions.filter((m) => m.statut === 'livree').length,
  };
  const totalMissions = missions.length;
  const denomReussite =
    stats.livrees +
    stats.echecs +
    missions.filter((m) => m.statut === 'refusee').length +
    missions.filter((m) => m.statut === 'annulee').length;
  const tauxReussite = denomReussite > 0 ? Math.round((stats.livrees / denomReussite) * 100) : 0;
  const historique = missions
    .filter((m) => ['livree', 'echec', 'refusee', 'annulee'].includes(m.statut))
    .sort((a, b) => new Date(b.created_at) - new Date(a.created_at));
  const montantsTarifs = tarifs
    .map((t) => Number(t.montant_fcfa))
    .filter((n) => Number.isFinite(n) && n > 0);

  return (
    <SafeAreaView style={styles.safe}>
      {header}
      <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
        {!hasActivePlan && (
          <View style={styles.planCard}>
            <Truck size={24} color={Couleurs.red} />
            <View style={styles.planBody}>
              <Text style={styles.planTitle}>Abonnement livreur requis</Text>
              <Text style={styles.planText}>Activez votre abonnement pour recevoir des missions de livraison.</Text>
              <TouchableOpacity style={styles.planButton} onPress={() => navigation.navigate('Abonnement', { formule: 'livreur' })} accessibilityRole="button">
                <Text style={styles.planButtonText}>Voir l’abonnement livreur</Text>
              </TouchableOpacity>
            </View>
          </View>
        )}

        <View style={styles.fondsCard}>
          <Text style={styles.fondsLabel}>Mes fonds</Text>
          <Text style={styles.fondsValeur}>{formatFCFA(fonds ?? 0)}</Text>
          <Text style={styles.fondsTexte}>Soldes crédités après validation du code PIN par le vendeur (escrow libéré).</Text>
        </View>

        <Text style={styles.sectionTitle}>Mes tarifs par commune</Text>
        {montantsTarifs.length > 0 && (
          <Text style={styles.tarifResume}>{montantsTarifs.length} commune(s) · min {formatFCFA(Math.min(...montantsTarifs))} · max {formatFCFA(Math.max(...montantsTarifs))} · moy. {formatFCFA(Math.round(montantsTarifs.reduce((a, b) => a + b, 0) / montantsTarifs.length))}</Text>
        )}
        {communes.length === 0 ? (
          <Text style={styles.emptyText}>Aucune commune dans vos zones approuvées.</Text>
        ) : (
          <>
            {communes.map((commune) => (
              <View key={commune} style={styles.tarifRow}>
                <Text style={styles.tarifCommune} numberOfLines={1}>{commune}</Text>
                <TextInput
                  style={styles.tarifInput}
                  value={amounts[commune] ?? ''}
                  onChangeText={(v) => setAmounts((prev) => ({ ...prev, [commune]: v }))}
                  keyboardType="number-pad"
                  placeholder="0"
                  placeholderTextColor={Couleurs.slate}
                  accessibilityLabel={`Tarif pour ${commune} en FCFA`}
                />
                <Text style={styles.tarifUnit}>FCFA</Text>
              </View>
            ))}
            <TouchableOpacity style={[styles.primaryButton, savingTarifs && styles.buttonDisabled]} onPress={saveTarifs} disabled={savingTarifs} accessibilityRole="button">
              {savingTarifs ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.primaryButtonText}>Enregistrer mes tarifs</Text>}
            </TouchableOpacity>
          </>
        )}

        <View style={styles.statsRow}>
          <View style={styles.statCard}><Text style={styles.statValue}>{stats.aTraiter}</Text><Text style={styles.statLabel}>À traiter</Text></View>
          <View style={styles.statCard}><Text style={styles.statValue}>{stats.enCours}</Text><Text style={styles.statLabel}>En cours</Text></View>
          <View style={styles.statCard}><Text style={styles.statValue}>{stats.echecs}</Text><Text style={styles.statLabel}>Échecs</Text></View>
          <View style={styles.statCard}><Text style={styles.statValue}>{stats.livrees}</Text><Text style={styles.statLabel}>Livrées</Text></View>
        </View>

        <Text style={styles.statsExtra}>Total : {totalMissions} missions · Taux de réussite : {tauxReussite}%</Text>

        <Text style={styles.sectionTitle}>Historique des livraisons ({historique.length})</Text>
        {historique.length === 0 ? (
          <Text style={styles.emptyText}>Aucune livraison terminée pour le moment.</Text>
        ) : (
          historique.map((m) => (
            <TouchableOpacity key={m.id} style={styles.missionCard} onPress={() => openMission(m)} accessibilityRole="button">
              <View style={styles.missionTop}>
                <Text style={styles.missionRef} numberOfLines={1}>{m.transaction_ref}</Text>
                <View style={styles.statusChip}><Text style={styles.statusChipText}>{MISSION_LABELS[m.statut] ?? m.statut}</Text></View>
              </View>
              <Text style={styles.missionMeta}>{timeAgo(m.created_at)}</Text>
            </TouchableOpacity>
          ))
        )}

        <Text style={styles.sectionTitle}>Mes missions ({missions.length})</Text>
        {missions.length === 0 ? (
          <Text style={styles.emptyText}>Aucune mission pour le moment.</Text>
        ) : (
          missions.map((mission) => {
            const active = selected?.id === mission.id;
            return (
              <TouchableOpacity
                key={mission.id}
                style={[styles.missionCard, active && styles.missionCardActive]}
                onPress={() => openMission(mission)}
                accessibilityRole="button"
                accessibilityState={{ selected: active }}
              >
                <View style={styles.missionTop}>
                  <Text style={styles.missionRef} numberOfLines={1}>{mission.transaction_ref}</Text>
                  <View style={styles.statusChip}>
                    <Text style={styles.statusChipText}>{MISSION_LABELS[mission.statut] ?? mission.statut}</Text>
                  </View>
                </View>
                <Text style={styles.missionMeta}>Reçue {timeAgo(mission.created_at)}</Text>
                {mission.motif_refus ? <Text style={styles.missionMotif}>Motif du refus : {mission.motif_refus}</Text> : null}
                {mission.motif_annulation ? <Text style={styles.missionMotif}>Motif d’annulation : {mission.motif_annulation}</Text> : null}
              </TouchableOpacity>
            );
          })
        )}

        {selected && (
          <View style={styles.detailCard}>
            <Text style={styles.detailTitle}>Détail de la mission</Text>
            {suivi ? (
              <>
                <View style={styles.livreurRow}>
                  {photoUri ? (
                    <Image source={{ uri: photoUri }} style={styles.livreurPhoto} />
                  ) : (
                    <View style={styles.livreurInitials}><Text style={styles.livreurInitialText}>{livreurInitial}</Text></View>
                  )}
                  <View>
                    <Text style={styles.livreurName}>{suivi.livreur?.prenom || 'Livreur'}</Text>
                    {suivi.commune_destination ? <Text style={styles.livreurMeta}>Destination : {suivi.commune_destination}</Text> : null}
                  </View>
                </View>
                <Text style={styles.suiviTitle}>Suivi</Text>
                {(suivi.historique ?? []).map((h, i) => (
                  <View key={i} style={styles.suiviRow}>
                    <Check size={16} color={Couleurs.success} />
                    <Text style={styles.suiviStatut}>{HISTO_LABELS[h.statut] ?? h.statut}</Text>
                    <Text style={styles.suiviDate}>{timeAgo(h.at)}</Text>
                  </View>
                ))}
              </>
            ) : (
              <Text style={styles.emptyText}>Suivi indisponible pour le moment.</Text>
            )}

            {actionButtons.map((btn) => (
              <TouchableOpacity
                key={btn.label}
                style={[btn.ghost ? styles.ghostButton : styles.primaryButton, busyAction && styles.buttonDisabled]}
                disabled={busyAction}
                onPress={btn.run}
                accessibilityRole="button"
              >
                <Text style={btn.ghost ? styles.ghostButtonText : styles.primaryButtonText}>{btn.label}</Text>
              </TouchableOpacity>
            ))}

            {codResume?.statut === 'assignee' && (
              <TouchableOpacity
                style={[styles.codButton, busyAction && styles.buttonDisabled]}
                disabled={busyAction}
                onPress={presenterCod}
                accessibilityRole="button"
              >
                <Text style={styles.codButtonText}>Présenter l’encaissement</Text>
              </TouchableOpacity>
            )}
            {codResume?.statut && codResume.statut !== 'assignee' && (
              <Text style={styles.codState}>Encaissement COD : {codResume.statut}</Text>
            )}
          </View>
        )}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  header: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 8, paddingVertical: 6 },
  backButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  headerTitle: { flex: 1, fontFamily: Polices.jakartaBold, fontSize: 17, color: Couleurs.ink },
  refreshButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  scroll: { padding: 20, paddingBottom: 40 },
  sectionTitle: { fontFamily: Polices.jakarta, fontSize: 17, color: Couleurs.ink, marginTop: 22, marginBottom: 10 },
  emptyText: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate, marginTop: 4 },
  planCard: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 16 },
  planBody: { flex: 1, minWidth: 0 },
  planTitle: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  planText: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate, marginTop: 4 },
  planButton: { alignSelf: 'flex-start', alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 12, minHeight: 44, paddingHorizontal: 14, marginTop: 10 },
  planButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  tarifRow: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 14, paddingHorizontal: 12, minHeight: 56, marginBottom: 8 },
  tarifCommune: { flex: 1, fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  tarifInput: { width: 96, backgroundColor: Couleurs.white, borderRadius: 10, paddingHorizontal: 10, minHeight: 44, fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.black, textAlign: 'right' },
  tarifUnit: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.slate },
  primaryButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 14, height: 48, marginTop: 10 },
  primaryButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  ghostButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 14, height: 48, marginTop: 10 },
  ghostButtonText: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },
  buttonDisabled: { opacity: 0.5 },
  missionCard: { backgroundColor: Couleurs.surface1, borderRadius: 16, padding: 14, marginBottom: 8 },
  missionCardActive: { borderWidth: 2, borderColor: Couleurs.red },
  missionTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  missionRef: { flex: 1, fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.slate },
  statusChip: { backgroundColor: Couleurs.surface2, borderRadius: 999, paddingHorizontal: 10, paddingVertical: 4 },
  statusChipText: { fontFamily: Polices.interSemi, fontSize: 12, color: Couleurs.ink },
  missionMeta: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 6 },
  missionMotif: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.red, marginTop: 4 },
  detailCard: { backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 16, marginTop: 14 },
  detailTitle: { fontFamily: Polices.jakartaBold, fontSize: 16, color: Couleurs.ink, marginBottom: 10 },
  livreurRow: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  livreurPhoto: { width: 48, height: 48, borderRadius: 24, backgroundColor: Couleurs.surface2 },
  livreurInitials: { width: 48, height: 48, borderRadius: 24, backgroundColor: Couleurs.surface2, alignItems: 'center', justifyContent: 'center' },
  livreurInitialText: { fontFamily: Polices.jakartaBold, fontSize: 16, color: Couleurs.slate },
  livreurName: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  livreurMeta: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 2 },
  suiviTitle: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, marginTop: 16, marginBottom: 6 },
  suiviRow: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingVertical: 5 },
  suiviStatut: { flex: 1, fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black },
  suiviDate: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate },
  codButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.black, borderRadius: 14, height: 48, marginTop: 10 },
  codButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  codState: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 10 },
  statsRow: { flexDirection: 'row', gap: 8, marginTop: 14 },
  statCard: { flex: 1, backgroundColor: Couleurs.surface1, borderRadius: 14, paddingVertical: 12, paddingHorizontal: 6, alignItems: 'center' },
  statValue: { fontFamily: Polices.jakartaBold, fontSize: 18, color: Couleurs.red },
  statLabel: { fontFamily: Polices.inter, fontSize: 11, color: Couleurs.slate, marginTop: 2, textAlign: 'center' },
  fondsCard: { backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 16, marginTop: 14 },
  fondsLabel: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  fondsValeur: { fontFamily: Polices.jakartaBold, fontSize: 22, color: Couleurs.red, marginTop: 6 },
  fondsTexte: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate, marginTop: 4 },
  tarifResume: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 2, marginBottom: 8 },
  statsExtra: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 8, textAlign: 'center' },
});
