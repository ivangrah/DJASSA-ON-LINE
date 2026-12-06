import { StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import { WifiOff } from 'lucide-react-native';
import { Couleurs } from '../../theme';
import ErrorState from '../../components/ErrorState';

/**
 * Hors-ligne — écran enregistré dans le stack racine.
 * Branchement futur : aucun détecteur réseau n'existe dans l'app (NetInfo absent de package.json) ;
 * brancher ici quand une détection retry sera disponible. En attendant, Réessayer = callback
 * fourni par l'appelant (prop ou paramètre de route), sinon retour arrière.
 */
export default function OfflineScreen({ onRetry, route }) {
  const navigation = useNavigation();
  const paramsRetry = typeof route?.params?.onRetry === 'function' ? route.params.onRetry : null;
  const retry = onRetry ?? paramsRetry ?? (() => navigation.goBack());

  return (
    <SafeAreaView style={styles.safe}>
      <ErrorState
        icon={WifiOff}
        titre="Pas de connexion internet"
        message="Vérifiez votre connexion puis réessayez."
        boutonLabel="Réessayer"
        onPress={retry}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
});
