import { StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { History } from 'lucide-react-native';
import { Couleurs } from '../../theme';
import { useAuth } from '../../context/AuthContext';
import ErrorState from '../../components/ErrorState';

/**
 * Session expirée — écran enregistré dans le stack racine.
 * Branchement futur : le handler 401 actuel (AuthContext setUnauthorizedHandler + intercepteur api.js)
 * déconnecte directement vers le flux Login sans référence de navigation ; brancher cet écran
 * demandera une référence de navigation (arbitrage). Se reconnecter = logout existant, qui
 * bascule le stack racine sur le flux d'authentification.
 */
export default function SessionExpiredScreen() {
  const { logout } = useAuth();
  return (
    <SafeAreaView style={styles.safe}>
      <ErrorState
        icon={History}
        titre="Session expirée"
        message="Pour votre sécurité, reconnectez-vous pour continuer."
        boutonLabel="Se reconnecter"
        onPress={() => { logout(); }}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
});
