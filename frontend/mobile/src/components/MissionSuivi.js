import { useEffect, useState } from 'react';
import { Image, StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import { Check, Truck } from 'lucide-react-native';
import { api, API_BASE, getToken } from '../api';
import { timeAgo } from '../lib/format';
import { Couleurs, Polices } from '../theme';

const STATUT_LABELS = {
  proposee: 'Proposée',
  acceptee: 'Acceptée',
  en_cours: 'En cours',
  livree: 'Livrée',
  refusee: 'Refusée',
  annulee: 'Annulée',
  echec: 'Échec',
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

/**
 * Suivi de livraison d'une transaction : résout la mission active via
 * GET /par-transaction/{transaction_id} (404 = aucune mission → rien afficher),
 * puis expose le suivi horodaté et la photo du livreur au tap.
 */
export default function MissionSuivi({ transactionId }) {
  const [missionId, setMissionId] = useState(null);
  const [open, setOpen] = useState(false);
  const [suivi, setSuivi] = useState(null);
  const [photoUri, setPhotoUri] = useState(null);

  useEffect(() => {
    let alive = true;
    if (!transactionId) return undefined;
    api.get(`/livreur/missions/par-transaction/${transactionId}`)
      .then(({ data }) => { if (alive) setMissionId(data?.data?.id ?? null); })
      .catch(() => { if (alive) setMissionId(null); });
    return () => { alive = false; };
  }, [transactionId]);

  const toggle = async () => {
    const next = !open;
    setOpen(next);
    if (next && missionId && !suivi) {
      try {
        const { data } = await api.get(`/livreur/missions/${missionId}/suivi`);
        setSuivi(data?.data ?? null);
      } catch {
        setSuivi(null);
      }
      fetchLivreurPhoto(missionId).then(setPhotoUri).catch(() => setPhotoUri(null));
    }
  };

  if (!transactionId || !missionId) return null;

  const prenom = suivi?.livreur?.prenom ?? '';
  const initial = (prenom || '?').charAt(0).toUpperCase();

  return (
    <View style={styles.container}>
      <TouchableOpacity style={styles.button} onPress={toggle} accessibilityRole="button" accessibilityState={{ expanded: open }}>
        <Truck size={20} color={Couleurs.ink} />
        <Text style={styles.buttonText}>Suivi de livraison</Text>
      </TouchableOpacity>
      {open && (
        <View style={styles.panel}>
          {suivi ? (
            <>
              <View style={styles.livreurRow}>
                {photoUri ? (
                  <Image source={{ uri: photoUri }} style={styles.livreurPhoto} />
                ) : (
                  <View style={styles.livreurInitials}><Text style={styles.livreurInitialText}>{initial}</Text></View>
                )}
                <View>
                  <Text style={styles.livreurName}>{prenom || 'Livreur'}</Text>
                  {suivi.commune_destination ? <Text style={styles.livreurMeta}>Destination : {suivi.commune_destination}</Text> : null}
                </View>
              </View>
              {(suivi.historique ?? []).map((h, i) => (
                <View key={i} style={styles.suiviRow}>
                  <Check size={16} color={Couleurs.success} />
                  <Text style={styles.suiviStatut}>{STATUT_LABELS[h.statut] ?? h.statut}</Text>
                  <Text style={styles.suiviDate}>{timeAgo(h.at)}</Text>
                </View>
              ))}
            </>
          ) : (
            <Text style={styles.emptyText}>Suivi indisponible pour le moment.</Text>
          )}
        </View>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  container: { marginTop: 10 },
  button: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: Couleurs.surface2, borderRadius: 14, minHeight: 48 },
  buttonText: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },
  panel: { backgroundColor: Couleurs.white, borderRadius: 14, padding: 12, marginTop: 8 },
  livreurRow: { flexDirection: 'row', alignItems: 'center', gap: 12, marginBottom: 8 },
  livreurPhoto: { width: 44, height: 44, borderRadius: 22, backgroundColor: Couleurs.surface2 },
  livreurInitials: { width: 44, height: 44, borderRadius: 22, backgroundColor: Couleurs.surface2, alignItems: 'center', justifyContent: 'center' },
  livreurInitialText: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.slate },
  livreurName: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.ink },
  livreurMeta: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, marginTop: 2 },
  suiviRow: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingVertical: 5 },
  suiviStatut: { flex: 1, fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black },
  suiviDate: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate },
  emptyText: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate },
});
