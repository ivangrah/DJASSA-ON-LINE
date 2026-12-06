import { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import { StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import { CheckCircle2, Info, X, XCircle } from 'lucide-react-native';
import { Couleurs, Polices } from '../theme';

const ToastContext = createContext(null);

/** Toast Djassa mobile — pastille claire contrastée, icône colorée, file de 3 max */
export function ToastProvider({ children }) {
  const [toasts, setToasts] = useState([]);
  const idRef = useRef(0);

  const push = useCallback((message, type = 'info') => {
    idRef.current += 1;
    const id = idRef.current;
    setToasts((prev) => [...prev.slice(-2), { id, message, type }]);
    setTimeout(() => setToasts((prev) => prev.filter((t) => t.id !== id)), 4200);
  }, []);

  const toast = useMemo(() => ({
    success: (m) => push(m, 'success'),
    error: (m) => push(m, 'error'),
    info: (m) => push(m, 'info'),
  }), [push]);

  return (
    <ToastContext.Provider value={toast}>
      {children}
      <View pointerEvents="box-none" style={styles.overlay} accessibilityLiveRegion="polite">
        {toasts.map((t) => (
          <View key={t.id} style={styles.toast}>
            {t.type === 'success' && <CheckCircle2 size={20} color={Couleurs.success} />}
            {t.type === 'error' && <XCircle size={20} color={Couleurs.red} />}
            {t.type === 'info' && <Info size={20} color={Couleurs.slate} />}
            <Text style={styles.text}>{t.message}</Text>
            <TouchableOpacity onPress={() => setToasts((prev) => prev.filter((x) => x.id !== t.id))} style={styles.closeButton} hitSlop={6} accessibilityLabel="Fermer" accessibilityRole="button">
              <X size={16} color={Couleurs.slate} />
            </TouchableOpacity>
          </View>
        ))}
      </View>
    </ToastContext.Provider>
  );
}

export function useToast() {
  const ctx = useContext(ToastContext);
  if (!ctx) throw new Error('useToast doit être utilisé dans <ToastProvider>');
  return ctx;
}

const styles = StyleSheet.create({
  overlay: { position: 'absolute', top: 56, left: 16, right: 16, gap: 8, zIndex: 100, alignItems: 'center' },
  toast: {
    flexDirection: 'row', alignItems: 'center', gap: 8, maxWidth: '100%',
    backgroundColor: Couleurs.surface1, borderRadius: 16, paddingHorizontal: 14, paddingVertical: 8,
  },
  closeButton: { width: 32, height: 32, alignItems: 'center', justifyContent: 'center' },
  text: { flex: 1, color: Couleurs.ink, fontFamily: Polices.interMedium, fontSize: 13, lineHeight: 18 },
});
