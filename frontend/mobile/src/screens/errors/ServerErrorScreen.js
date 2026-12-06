import { StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import { CloudOff } from 'lucide-react-native';
import { Couleurs } from '../../theme';
import ErrorState from '../../components/ErrorState';

/** Erreur de chargement — Réessayer = callback de l'appelant (prop, ex. ErrorBoundary) ou paramètre de route, sinon retour arrière. */
export default function ServerErrorScreen({ onRetry, route }) {
  const navigation = useNavigation();
  const paramsRetry = typeof route?.params?.onRetry === 'function' ? route.params.onRetry : null;
  const retry = onRetry ?? paramsRetry ?? (() => navigation.goBack());

  return (
    <SafeAreaView style={styles.safe}>
      <ErrorState
        icon={CloudOff}
        titre="Impossible de charger le contenu"
        message="Un problème est survenu. Merci de réessayer dans quelques instants."
        boutonLabel="Réessayer"
        onPress={retry}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
});
