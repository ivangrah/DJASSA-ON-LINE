import { Component } from 'react';
import { View } from 'react-native';
import ServerErrorScreen from '../screens/errors/ServerErrorScreen';

/**
 * Barrière d'erreurs de rendu : rend l'écran « Impossible de charger le contenu » en cas d'exception.
 * Réessayer réinitialise l'état du boundary (nouvelle clé) et remonte l'arbre enfant tel quel.
 * Aucune donnée n'est journalisée ici.
 */
export default class ErrorBoundary extends Component {
  state = { hasError: false, errorKey: 0 };

  static getDerivedStateFromError() {
    return { hasError: true };
  }

  componentDidCatch() {
    /* Volontairement silencieux : ne journalise aucune donnée. */
  }

  reset = () => {
    this.setState((prev) => ({ hasError: false, errorKey: prev.errorKey + 1 }));
  };

  render() {
    if (this.state.hasError) {
      return <ServerErrorScreen onRetry={this.reset} />;
    }
    return (
      <View key={this.state.errorKey} style={{ flex: 1 }}>
        {this.props.children}
      </View>
    );
  }
}
