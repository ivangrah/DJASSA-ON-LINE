import { useState } from 'react';
import {
  ActivityIndicator, KeyboardAvoidingView, Platform, SafeAreaView, ScrollView,
  StyleSheet, Text, TextInput, TouchableOpacity, View,
} from 'react-native';
import { useNavigation } from '@react-navigation/native';
import { ArrowLeftRight, Check, Eye, EyeOff, LockKeyhole, Store, UserRound } from 'lucide-react-native';
import Svg, { Path } from 'react-native-svg';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { Couleurs, Polices } from '../theme';
import { isValidPhoneCI, toPhoneCI } from '../lib/format';

/** Branche démo (Google dev) : dev uniquement, jamais rendue en production. */
const SHOW_DEMO_DEV = typeof __DEV__ !== 'undefined' && __DEV__;

function GoogleGlyph() {
  return (
    <Svg viewBox="0 0 48 48" width={19} height={19}>
      <Path fill="#FFC107" d="M43.6 20.1H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.9 1.2 8 3l5.7-5.7C34.1 6 29.4 4 24 4 13 4 4 13 4 24s9 20 20 20 20-9 20-20c0-1.3-.1-2.6-.4-3.9z" />
      <Path fill="#FF3D00" d="M6.3 14.7l6.6 4.8C14.7 15.1 18.9 12 24 12c3.1 0 5.9 1.2 8 3l5.7-5.7C34.1 6 29.4 4 24 4 16.3 4 9.6 8.3 6.3 14.7z" />
      <Path fill="#4CAF50" d="M24 44c5.2 0 10-2 13.6-5.2l-6.3-5.2C29.3 35.1 26.8 36 24 36c-5.2 0-9.6-3.3-11.2-8l-6.5 5C9.5 39.6 16.2 44 24 44z" />
      <Path fill="#1976D2" d="M43.6 20.1H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4 5.9l6.3 5.2C36.9 39.2 44 34 44 24c0-1.3-.1-2.6-.4-3.9z" />
    </Svg>
  );
}

export default function RegisterScreen() {
  const navigation = useNavigation();
  const { register, loginWithGoogle } = useAuth();
  const toast = useToast();
  const [asBoutique, setAsBoutique] = useState(false);
  const [form, setForm] = useState({ nom: '', email: '', telephone: '', password: '', password_confirmation: '' });
  const [showPwd, setShowPwd] = useState(false);
  const [loading, setLoading] = useState(false);

  const set = (k) => (v) => setForm({ ...form, [k]: v });

  const submit = async () => {
    if (form.password !== form.password_confirmation) {
      toast.error('Les mots de passe ne correspondent pas.');
      return;
    }
    if (form.telephone.trim() && !isValidPhoneCI(form.telephone)) {
      toast.error('Numéro invalide : 10 chiffres après +225, commençant par 0.');
      return;
    }
    setLoading(true);
    try {
      await register({ ...form, telephone: form.telephone.trim() ? toPhoneCI(form.telephone) : undefined });
      toast.success('Bienvenue sur le Djassa !');
    } catch (e) {
      const resp = e.response?.data;
      const msg = resp?.errors ? Object.values(resp.errors).flat()[0] : (resp?.message ?? 'Inscription impossible.');
      toast.error(msg);
    } finally {
      setLoading(false);
    }
  };

  const googleDev = async () => {
    if (!SHOW_DEMO_DEV) return;
    setLoading(true);
    try {
      await loginWithGoogle('dev.testeur-mobile-inscription', asBoutique ? 'vendeur_pro' : 'particulier');
      toast.success('Compte créé.');
    } catch (e) {
      toast.error(e.response?.data?.message ?? 'Inscription Google impossible.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.banner}>
        <ArrowLeftRight size={24} color={Couleurs.white} />
        <Text style={styles.bannerWordmark}>Djassa <Text style={styles.bannerWordmarkLight}>Online</Text></Text>
      </View>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.flex}>
        <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
          <Text style={styles.title}>Créer mon compte</Text>
          <Text style={styles.subtitle}>Rejoignez la marketplace de revente & troc de Côte d'Ivoire.</Text>

          {/* Cartes de rôle Particulier / Boutique Pro */}
          <View style={styles.segment}>
            <TouchableOpacity style={[styles.roleCard, !asBoutique && styles.roleCardSelected]} onPress={() => setAsBoutique(false)} accessibilityRole="tab" accessibilityState={{ selected: !asBoutique }}>
              {!asBoutique && (
                <View style={styles.roleCheck}><Check size={16} color={Couleurs.white} strokeWidth={3} /></View>
              )}
              <UserRound size={26} color={!asBoutique ? Couleurs.red : Couleurs.ink} />
              <Text style={styles.roleLabel}>Particulier</Text>
              <Text style={styles.roleHint}>Vendre · troquer</Text>
            </TouchableOpacity>
            <TouchableOpacity style={[styles.roleCard, asBoutique && styles.roleCardSelected]} onPress={() => setAsBoutique(true)} accessibilityRole="tab" accessibilityState={{ selected: asBoutique }}>
              {asBoutique && (
                <View style={styles.roleCheck}><Check size={16} color={Couleurs.white} strokeWidth={3} /></View>
              )}
              <Store size={26} color={asBoutique ? Couleurs.red : Couleurs.ink} />
              <Text style={styles.roleLabel}>Boutique Pro</Text>
              <Text style={styles.roleHint}>Neufs · factures PDF</Text>
            </TouchableOpacity>
          </View>

          {SHOW_DEMO_DEV && (
            <>
              <TouchableOpacity style={styles.googleButton} onPress={googleDev} disabled={loading} accessibilityRole="button">
                <GoogleGlyph />
                <Text style={styles.googleButtonText}>S'inscrire avec Google <Text style={styles.googleDevTag}>(dev)</Text></Text>
              </TouchableOpacity>

              <View style={styles.divider}><View style={styles.dividerLine} /><Text style={styles.dividerText}>ou e-mail</Text><View style={styles.dividerLine} /></View>
            </>
          )}

          <Text style={styles.label}>Nom complet *</Text>
          <TextInput style={styles.input} value={form.nom} onChangeText={set('nom')} placeholder="Koffi N'Guessan" placeholderTextColor={Couleurs.slate} autoComplete="name" />

          <Text style={styles.label}>E-mail *</Text>
          <TextInput style={styles.input} value={form.email} onChangeText={set('email')} placeholder="vous@exemple.ci" placeholderTextColor={Couleurs.slate} keyboardType="email-address" autoCapitalize="none" autoComplete="email" />

          <Text style={styles.label}>Téléphone (Mobile Money)</Text>
          <View style={styles.phoneRow}>
            <Text style={styles.phonePrefix}>+225</Text>
            <TextInput style={styles.phoneInput} value={form.telephone} onChangeText={set('telephone')} placeholder="07 00 00 00 00" placeholderTextColor={Couleurs.slate} keyboardType="phone-pad" autoComplete="tel" accessibilityLabel="Téléphone Mobile Money" />
          </View>

          <Text style={styles.label}>Mot de passe *</Text>
          <View style={styles.pwdRow}>
            <View style={styles.inputRow}>
              <LockKeyhole size={16} color={Couleurs.slate} />
              <TextInput style={styles.inputInline} value={form.password} onChangeText={set('password')} placeholder="8 caractères min." placeholderTextColor={Couleurs.slate} secureTextEntry={!showPwd} autoComplete="new-password" />
            </View>
            <TouchableOpacity onPress={() => setShowPwd((v) => !v)} style={styles.pwdEye} accessibilityLabel={showPwd ? 'Masquer' : 'Afficher'} accessibilityRole="button">
              {showPwd ? <EyeOff size={16} color={Couleurs.slate} /> : <Eye size={16} color={Couleurs.slate} />}
            </TouchableOpacity>
          </View>
          <TextInput style={[styles.input, { marginTop: 8 }]} value={form.password_confirmation} onChangeText={set('password_confirmation')} placeholder="Confirmez le mot de passe" placeholderTextColor={Couleurs.slate} secureTextEntry={!showPwd} autoComplete="new-password" />

          <TouchableOpacity style={[styles.submitButton, loading && styles.submitButtonDisabled]} onPress={submit} disabled={loading} accessibilityRole="button">
            {loading ? <ActivityIndicator color={Couleurs.white} /> : <Text style={styles.submitButtonText}>{asBoutique ? 'Créer mon compte Pro' : 'Créer mon compte'}</Text>}
          </TouchableOpacity>

          <TouchableOpacity onPress={() => navigation.navigate('Login')} style={styles.switchRow} accessibilityRole="button">
            <Text style={styles.switchText}>Déjà inscrit ? <Text style={styles.switchLink}>Se connecter</Text></Text>
          </TouchableOpacity>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.cloud },
  flex: { flex: 1 },
  scroll: { padding: 22, gap: 2, paddingBottom: 32 },
  banner: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: Couleurs.red, paddingHorizontal: 22, paddingTop: 14, paddingBottom: 16 },
  bannerWordmark: { fontFamily: Polices.jakarta, fontSize: 20, color: Couleurs.white },
  bannerWordmarkLight: { color: Couleurs.white },
  title: { fontFamily: Polices.jakarta, fontSize: 24, color: Couleurs.black, marginTop: 4 },
  subtitle: { fontFamily: Polices.inter, fontSize: 13, lineHeight: 18, color: Couleurs.slate, marginTop: 4 },

  segment: { flexDirection: 'row', gap: 10, marginTop: 16 },
  roleCard: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: Couleurs.white, borderRadius: 18, paddingVertical: 18, paddingHorizontal: 8, minHeight: 112 },
  roleCardSelected: { borderWidth: 2, borderColor: Couleurs.red },
  roleCheck: { position: 'absolute', top: 8, right: 8, width: 24, height: 24, borderRadius: 12, backgroundColor: Couleurs.red, alignItems: 'center', justifyContent: 'center' },
  roleLabel: { fontFamily: Polices.jakartaBold, fontSize: 14, color: Couleurs.black, marginTop: 4, textAlign: 'center' },
  roleHint: { fontFamily: Polices.inter, fontSize: 12, color: Couleurs.slate, textAlign: 'center' },

  googleButton: { flexDirection: 'row', gap: 9, alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.white, borderRadius: 16, height: 52, marginTop: 14 },
  googleButtonText: { color: Couleurs.black, fontFamily: Polices.jakartaBold, fontSize: 13 },
  googleDevTag: { fontSize: 12, color: Couleurs.slate, fontFamily: Polices.inter },

  divider: { flexDirection: 'row', alignItems: 'center', gap: 10, marginVertical: 12 },
  dividerLine: { flex: 1, height: 1, backgroundColor: Couleurs.surface2 },
  dividerText: { fontSize: 12, color: Couleurs.slate, letterSpacing: 0.8, fontFamily: Polices.interSemi, textTransform: 'uppercase' },

  label: { fontFamily: Polices.jakartaBold, fontSize: 13, color: Couleurs.ink, marginTop: 12, marginBottom: 6 },
  input: { backgroundColor: Couleurs.white, borderRadius: 14, paddingHorizontal: 14, height: 52, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black },
  inputRow: { flexDirection: 'row', alignItems: 'center', gap: 8, flex: 1, backgroundColor: Couleurs.white, borderRadius: 14, paddingHorizontal: 14, height: 52 },
  inputInline: { flex: 1, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black },
  phoneRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: Couleurs.white, borderRadius: 14, paddingLeft: 14, height: 52, gap: 10 },
  phonePrefix: { fontFamily: Polices.interSemi, fontSize: 14, color: Couleurs.ink },
  phoneInput: { flex: 1, fontFamily: Polices.inter, fontSize: 14, color: Couleurs.black, paddingRight: 14 },
  pwdRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  pwdEye: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },

  submitButton: { alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, marginTop: 16 },
  submitButtonDisabled: { opacity: 0.6 },
  submitButtonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },

  switchRow: { alignItems: 'center', justifyContent: 'center', marginTop: 12, minHeight: 44 },
  switchText: { fontFamily: Polices.inter, fontSize: 13, color: Couleurs.slate },
  switchLink: { color: Couleurs.red, fontFamily: Polices.interSemi },
});
