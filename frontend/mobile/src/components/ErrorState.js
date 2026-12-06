import { StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import { Couleurs, Polices } from '../theme';

/** État d'erreur plein écran partagé : icône outline en cercle, titre, message, CTA plat. */
export default function ErrorState({ icon: Icon, titre, message, boutonLabel, onPress, hint }) {
  return (
    <View style={styles.container}>
      <View style={styles.iconCircle}>
        <Icon size={36} color={Couleurs.ink} />
      </View>
      <Text style={styles.titre}>{titre}</Text>
      <Text style={styles.message}>{message}</Text>
      {hint ? <Text style={styles.hint}>{hint}</Text> : null}
      {boutonLabel && onPress ? (
        <TouchableOpacity style={styles.button} onPress={onPress} accessibilityRole="button">
          <Text style={styles.buttonText}>{boutonLabel}</Text>
        </TouchableOpacity>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 24, backgroundColor: Couleurs.white },
  iconCircle: { width: 96, height: 96, borderRadius: 48, backgroundColor: Couleurs.surface1, alignItems: 'center', justifyContent: 'center', marginBottom: 20 },
  titre: { fontFamily: Polices.jakartaBold, fontSize: 22, color: Couleurs.ink, textAlign: 'center' },
  message: { fontFamily: Polices.inter, fontSize: 14, lineHeight: 20, color: Couleurs.slate, textAlign: 'center', marginTop: 8 },
  hint: { fontFamily: Polices.inter, fontSize: 12, lineHeight: 17, color: Couleurs.slate, textAlign: 'center', marginTop: 6 },
  button: { alignSelf: 'stretch', alignItems: 'center', justifyContent: 'center', backgroundColor: Couleurs.red, borderRadius: 16, height: 52, marginTop: 24 },
  buttonText: { color: Couleurs.white, fontFamily: Polices.jakartaBold, fontSize: 14 },
});
