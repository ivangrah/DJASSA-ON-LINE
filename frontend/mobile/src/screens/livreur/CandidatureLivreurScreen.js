import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator, Image, ScrollView, StyleSheet, Text, TextInput, TouchableOpacity, View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import * as ImagePicker from 'expo-image-picker';
import * as ImageManipulator from 'expo-image-manipulator';
import { AlertTriangle, Camera, Check, ChevronLeft, Clock, Truck } from 'lucide-react-native';
import { api } from '../../api';
import { useToast } from '../../context/ToastContext';
import { Couleurs, Polices } from '../../theme';
import { isValidPhoneCI, toPhoneCI } from '../../lib/format';
import ErrorState from '../../components/ErrorState';

const COMMUNES = [
  'Plateau', 'Cocody', 'Yopougon', 'Abobo', 'Koumassi',
  'Marcory', 'Treichville', 'Port-Bouët', 'Bingerville', 'Anyama',
];

const VEHICULES = [
  { key: 'moto', label: 'Moto' },
  { key: 'voiture', label: 'Voiture' },
  { key: 'velo', label: 'Vélo' },
  { key: 'a_pied', label: 'À pied' },
];

/** Candidature livreur KYC : consultation de l'état + dépôt multipart (pièces converties en JPEG). */
export default function CandidatureLivreurScreen() {
  const navigation = useNavigation();
  const toast = useToast();
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [candidature, setCandidature] = useState(null);
  const [showForm, setShowForm] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  const [zone, setZone] = useState('');
  const [communeResidence, setCommuneResidence] = useState('');
  const [zones, setZones] = useState([]);
  const [zoneLibre, setZoneLibre] = useState('');
  const [vehicule, setVehicule] = useState('moto');
  const [immatriculation, setImmatriculation] = useState('');
  const [telephone, setTelephone] = useState('');
  const [docs, setDocs] = useState({ piece_recto: null, piece_verso: null, photo: null });

  const load = useCallback(async () => {
    setLoading(true);
    setLoadError(false);
    try {
      const { data } = await api.get('/livreur/candidature');
      const found = data?.data ?? null;
      setCandidature(found);
      setShowForm(!found || found.statut === 'rejected');
    } catch (e) {
      if (e.response?.status === 404) {
        setCandidature(null);
        setShowForm(true);
      } else {
        setLoadError(true);
      }
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const toggleZone = (commune) => {
    setZones((prev) => (prev.includes(commune) ? prev.filter((z) => z !== commune) : [...prev, commune]));
  };

  const addZoneLibre = () => {
    const value = zoneLibre.trim();
    if (!value) return;
    setZones((prev) => (prev.includes(value) ? prev : [...prev, value]));
    setZoneLibre('');
  };

  const pickDocument = async (kind) => {
    const { status } = await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (status !== 'granted') {
      toast.info('Autorisez l’accès aux photos pour joindre vos pièces.');
      return;
    }
    const result = await ImagePicker.launchImageLibraryAsync({
      mediaTypes: ['images'],
      allowsMultipleSelection: false,
      quality: 0.85,
    });
    if (result.canceled || !result.assets?.[0]) return;
    const asset = result.assets[0];
    const manip = await ImageManipulator.manipulateAsync(
      asset.uri,
      [{ resize: { width: 1280 } }],
      { compress: 0.82, format: ImageManipulator.SaveFormat.JPEG },
    );
    setDocs((prev) => ({ ...prev, [kind]: { uri: manip.uri } }));
  };

  const submit = async () => {
    if (submitting) return;
    if (!zone.trim()) { toast.error('Indiquez votre zone d’intervention.'); return; }
    if (!communeResidence.trim()) { toast.error('Indiquez votre commune de résidence.'); return; }
    if (zones.length === 0) { toast.error('Sélectionnez au moins une zone desservie.'); return; }
    if (!docs.piece_recto || !docs.piece_verso || !docs.photo) {
      toast.error('Joignez la pièce recto, verso et votre photo.');
      return;
    }
    if (telephone.trim() && !isValidPhoneCI(telephone)) {
      toast.error('Numéro invalide : 10 chiffres après +225, commençant par 0.');
      return;
    }
    setSubmitting(true);
    try {
      const form = new FormData();
      form.append('zone', zone.trim());
      form.append('commune_residence', communeResidence.trim());
      zones.forEach((z) => form.append('zones_couvertes[]', z));
      form.append('vehicule_type', vehicule);
      if (immatriculation.trim()) form.append('vehicule_immatriculation', immatriculation.trim());
      if (telephone.trim()) form.append('telephone_mobile_money', toPhoneCI(telephone));
      form.append('piece_recto', { uri: docs.piece_recto.uri, name: 'piece-recto.jpg', type: 'image/jpeg' });
      form.append('piece_verso', { uri: docs.piece_verso.uri, name: 'piece-verso.jpg', type: 'image/jpeg' });
      form.append('photo', { uri: docs.photo.uri, name: 'photo.jpg', type: 'image/jpeg' });
      const { data } = await api.post('/livreur/candidature', form, { headers: { 'Content-Type': 'multipart/form-data' } });
      setCandidature(data?.data ?? null);
      setShowForm(false);
      toast.success('Candidature envoyée. Nous vous répondrons après vérification.');
    } catch (e) {
      const resp = e.response?.data;
      const msg = resp?.errors ? Object.values(resp.errors).flat()[0] : (resp?.message ?? 'Envoi impossible pour le moment.');
      toast.error(msg);
    } finally {
      setSubmitting(false);
    }
  };

  const header = (
    <View style={styles.header}>
      <TouchableOpacity onPress={() => navigation.goBack()} style={styles.backButton} accessibilityRole="button" accessibilityLabel="Retour">
        <ChevronLeft size={24} color={Couleurs.black} />
      </TouchableOpacity>
      <Text style={styles.headerTitle}>Devenir livreur</Text>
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
          onPress={load}
        />
      </SafeAreaView>
    );
  }

  const statut = candidature?.statut ?? null;
  const motifRefus = candidature?.motif_refus ?? candidature?.motif_rejet ?? null;
  const motorise = vehicule === 'moto' || vehicule === 'voiture';

  const docZone = (kind, label) => (
    <TouchableOpacity style={styles.docZone} onPress={() => pickDocument(kind)} accessibilityRole="button" accessibilityLabel={label}>
      {docs[kind] ? (
        <>
          <Image source={{ uri: docs[kind].uri }} style={styles.docThumb} />
          <Text style={styles.docLabel}>{label} — choisie</Text>
          <Check size={16} color={Couleurs.success} />
        </>
      ) : (
        <>
          <Camera size={24} color={Couleurs.ink} />
          <Text style={styles.docLabel}>{label}</Text>
          <Text style={styles.docHint}>Appuyez pour choisir une photo</Text>
        </>
      )}
    </TouchableOpacity>
  );

  return (
    <SafeAreaView style={styles.safe}>
      {header}
      <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
        <View style={styles.heroIcon}>
          <Truck size={32} color={Couleurs.red} />
        </View>
        <Text style={styles.title}>Livrez avec Djassa</Text>
        <Text style={styles.subtitle}>Complétez votre candidature : un administrateur vérifie vos pièces avant l’activation de votre espace livreur.</Text>

        {statut === 'approved' && (
          <View style={styles.stateCard}>
            <Check size={20} color={Couleurs.success} />
            <View style={styles.stateBody}>
              <Text style={styles.stateTitle}>Candidature approuvée</Text>
              <Text style={styles.stateText}>Votre espace livreur est actif : publiez vos tarifs puis activez votre abonnement pour recevoir des missions.</Text>
              <TouchableOpacity style={styles.stateButton} onPress={() => navigation.navigate('LivreurEspace')} accessibilityRole="button">
                <Text style={styles.stateButtonText}>Ouvrir mon espace livreur</Text>
              </TouchableOpacity>
              <TouchableOpacity style={styles.stateButtonGhost} onPress={() => navigation.navigate('Abonnement', { formule: 'livreur' })} accessibilityRole="button">
                <Text style={styles.stateButtonGhostText}>Payer mon abonnement livreur</Text>
              </TouchableOpacity>
            </View>
          </View>
        )}

        {statut === 'pending' && (
          <View style={styles.stateCard}>
            <Clock size={20} color={Couleurs.ink} />
            <View style={styles.stateBody}>
              <Text style={styles.stateTitle}>Candidature en cours d’examen</Text>
              <Text style={styles.stateText}>Nous vérifions vos pièces. Vous serez prévenu de la décision sur votre compte.</Text>
              {!showForm && (
                <TouchableOpacity style={styles.stateButtonGhost} onPress={() => setShowForm(true)} accessibilityRole="button">
                  <Text style={styles.stateButtonGhostText}>Compléter mes documents</Text>
                </TouchableOpacity>
              )}
            </View>
          </View>
        )}

        {statut === 'suspended' && (
          <View style={styles.stateCard}>
            <AlertTriangle size={20} color={Couleurs.red} />
            <View style={styles.stateBody}>
              <Text style={styles.stateTitle}>Accès livreur suspendu</Text>
              <Text style={styles.stateText}>{candidature?.motif_annulation ?? 'Votre accès livreur est suspendu. Contactez le support Djassa pour plus d’informations.'}</Text>
            </View>
          </View>
        )}

        {statut === 'rejected' && (
          <View style={styles.stateCard}>
            <AlertTriangle size={20} color={Couleurs.red} />
            <View style={styles.stateBody}>
              <Text style={styles.stateTitle}>Candidature refusée</Text>
              {motifRefus ? <Text style={styles.stateText}>Motif : {motifRefus}</Text> : null}
              <Text style={styles.stateText}>Vous pouvez corriger vos informations et renvoyer une candidature.</Text>
            </View>
          </View>
        )}

        {showForm && statut !== 'approved' && statut !== 'suspended' && (
          <>
            <Text style={styles.label}>Zone d’intervention *</Text>
            <TextInput style={styles.input} value={zone} onChangeText={setZone} placeholder="Ex : Cocody et Plateau" placeholderTextColor={Couleurs.slate} accessibilityLabel="Zone d’intervention" />

            <Text style={styles.label}>Commune de résidence *</Text>
            <TextInput style={styles.input} value={communeResidence} onChangeText={setCommuneResidence} placeholder="Ex : Cocody" placeholderTextColor={Couleurs.slate} accessibilityLabel="Commune de résidence" />

            <Text style={styles.label}>Zones desservies *</Text>
            <View style={styles.chipRow}>
              {[...COMMUNES, ...zones.filter((z) => !COMMUNES.includes(z))].map((commune) => {
                const active = zones.includes(commune);
                return (
                  <TouchableOpacity
                    key={commune}
                    style={[styles.chip, active && styles.chipActive]}
                    onPress={() => toggleZone(commune)}
                    accessibilityRole="button"
                    accessibilityState={{ selected: active }}
                  >
                    <Text style={[styles.chipText, active && styles.chipTextActive]}>{commune}</Text>
                  </TouchableOpacity>
                );
              })}
            </View>
            <View style={styles.zoneLibreRow}>
              <TextInput
                style={styles.zoneLibreInput}
                value={zoneLibre}
                onChangeText={setZoneLibre}
                placeholder="Autre commune"
                placeholderTextColor={Couleurs.slate}
                accessibilityLabel="Autre commune à desservir"
              />
              <TouchableOpacity style={styles.addZoneButton} onPress={addZoneLibre} accessibilityRole="button" accessibilityLabel="Ajouter la commune">
                <Text style={styles.addZoneText}>Ajouter</Text>
              </TouchableOpacity>
            </View>

            <Text style={styles.label}>Type de véhicule *</Text>
            <View style={styles.chipRow}>
              {VEHICULES.map((v) => {
                const active = vehicule === v.key;
                return (
                  <TouchableOpacity
                    key={v.key}
                    style={[styles.chip, active && styles.chipActive]}
                    onPress={() => setVehicule(v.key)}
                    accessibilityRole="button"
                    accessibilityState={{ selected: active }}
                  >
                    <Text style={[styles.chipText, active && styles.chipTextActive]}>{v.label}</Text>
                  </TouchableOpacity>
                );
              })}
            </View>

            {motorise && (
              <>
                <Text style={styles.label}>Immatriculation</Text>
                <TextInput style={styles.input} value={immatriculation} onChangeText={setImmatriculation} placeholder="Ex : 1234 AB 01" placeholderTextColor={Couleurs.slate} autoCapitalize="characters" accessibilityLabel="Immatriculation du véhicule" />
              </>
            )}

            <Text style={styles.label}>Téléphone Mobile Money</Text>
            <View style={styles.phoneRow}>
              <Text style={styles.phonePrefix}>+225</Text>
              <TextInput style={styles.phoneInput} value={telephone} onChangeText={setTelephone} placeholder="07 00 00 00 00" placeholderTextColor={Couleurs.slate} keyboardType="phone-pad" accessibilityLabel="Téléphone Mobile Money" />
            </View>

            <Text style={styles.label}>Pièces justificatives *</Text>
            {docZone('piece_recto', 'Pièce d’identité — recto')}
            {docZone('piece_verso', 'Pièce d’identité — verso')}
            {docZone('photo', 'Votre photo (visage)')}

            <TouchableOpacity style={[styles.submitButton, submitting && styles.buttonDisabled]} onPress={submit} disabled={submitting} accessibilityRole="button">
              {submitting ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.submitButtonText}>Envoyer ma candidature</Text>}
            </TouchableOpacity>
          </>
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
  headerTitle: { fontFamily: Polices.jakartaBold, fontSize: 17, color: Couleurs.ink },
  scroll: { padding: 20, paddingBottom: 40 },
  heroIcon: { width: 64, height: 64, borderRadius: 32, backgroundColor: Couleurs.surface1, alignItems: 'center', justifyContent: 'center' },
  title: { fontFamily: Polices.jakarta, fontSize: 24, color: Couleurs.black, marginTop: 14 },
  subtitle: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 19, color: Couleurs.slate, marginTop: 6 },
  label: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, marginTop: 18, marginBottom: 6 },
  input: { backgroundColor: Couleurs.surface1, borderRadius: 14, paddingHorizontal: 14, height: 52, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black },
  phoneRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: Couleurs.surface1, borderRadius: 14, paddingLeft: 14, height: 52, gap: 10 },
  phonePrefix: { fontFamily: Polices.interSemi, fontSize: 14, color: Couleurs.ink },
  phoneInput: { flex: 1, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black, paddingRight: 14 },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: { backgroundColor: Couleurs.surface2, borderRadius: 999, paddingHorizontal: 14, minHeight: 44, justifyContent: 'center' },
  chipActive: { backgroundColor: Couleurs.black },
  chipText: { fontFamily: Polices.interMedium, fontSize: 13, color: Couleurs.black },
  chipTextActive: { color: Couleurs.white },
  zoneLibreRow: { flexDirection: 'row', gap: 8, marginTop: 8 },
  zoneLibreInput: { flex: 1, backgroundColor: Couleurs.surface1, borderRadius: 12, paddingHorizontal: 12, minHeight: 48, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black },
  addZoneButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 12, paddingHorizontal: 14, minHeight: 48 },
  addZoneText: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },
  docZone: { alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: Couleurs.surface1, borderWidth: 2, borderStyle: 'dashed', borderColor: Couleurs.slate, borderRadius: 16, paddingVertical: 18, paddingHorizontal: 12, minHeight: 96, marginTop: 8 },
  docThumb: { width: 72, height: 52, borderRadius: 10, backgroundColor: Couleurs.surface2 },
  docLabel: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, textAlign: 'center' },
  docHint: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, textAlign: 'center' },
  submitButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, marginTop: 22 },
  submitButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
  buttonDisabled: { opacity: 0.5 },
  stateCard: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, backgroundColor: Couleurs.surface1, borderRadius: 18, padding: 16, marginTop: 18 },
  stateBody: { flex: 1, minWidth: 0 },
  stateTitle: { fontFamily: Polices.jakartaBold, fontSize: 15, color: Couleurs.ink },
  stateText: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 19, color: Couleurs.slate, marginTop: 4 },
  stateButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 14, height: 48, marginTop: 12, paddingHorizontal: 16 },
  stateButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 13 },
  stateButtonGhost: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.surface2, borderRadius: 14, height: 48, marginTop: 12, paddingHorizontal: 16 },
  stateButtonGhostText: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink },
});
