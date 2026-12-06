import { StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useNavigation } from '@react-navigation/native';
import { ShieldOff } from 'lucide-react-native';
import { Couleurs } from '../../theme';
import ErrorState from '../../components/ErrorState';

/** 403 — accès refusé. Enregistré dans le stack racine, atteignable par navigation explicite. */
export default function ForbiddenScreen() {
  const navigation = useNavigation();
  return (
    <SafeAreaView style={styles.safe}>
      <ErrorState
        icon={ShieldOff}
        titre="Accès refusé"
        message="Vous n'avez pas accès à cette page."
        boutonLabel="Retour à l'accueil"
        onPress={() => navigation.navigate('MainTabs', { screen: 'Accueil' })}
      />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: Couleurs.white },
});
