import { StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import { SearchX } from 'lucide-react-native';
import { Couleurs } from '../../theme';
import ErrorState from '../../components/ErrorState';

/** 404 — page introuvable. Enregistrée dans le stack racine ; le repli deep-link (wildcard linking) n'est pas activé. */
export default function NotFoundScreen() {
  const navigation = useNavigation();
  return (
    <SafeAreaView style={styles.safe}>
      <ErrorState
        icon={SearchX}
        titre="Page introuvable"
        message="Cette page n'existe plus ou n'a jamais existé."
        boutonLabel="Retour à l'accueil"
        onPress={() => navigation.navigate('MainTabs', { screen: 'Accueil' })}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
});
