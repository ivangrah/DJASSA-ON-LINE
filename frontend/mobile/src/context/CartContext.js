import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import * as SecureStore from 'expo-secure-store';

const STORAGE_KEY = 'djassa_cart';
const CartContext = createContext(null);

function toLine(article) {
  return {
    id: article.id,
    titre: article.titre,
    image: article.image_principale ?? article.images?.[0] ?? null,
    prix: Number(article.prix_actuel ?? article.prix ?? 0),
    categorie: article.categorie ?? null,
    ville: article.ville ?? null,
    quartier: article.quartier ?? null,
    boutique: article.boutique?.nom_boutique ?? null,
    vendeurId: article.proprietaire?.id ?? article.utilisateur_id ?? null,
  };
}

/**
 * Panier local mobile (miroir du panier web) : 1 article = 1 ligne, aucune API panier backend.
 * Persistance via SecureStore déjà installé (repli mémoire si l'écriture échoue).
 */
export function CartProvider({ children }) {
  const [items, setItems] = useState([]);
  const [hydrated, setHydrated] = useState(false);

  useEffect(() => {
    (async () => {
      try {
        const raw = await SecureStore.getItemAsync(STORAGE_KEY);
        if (raw) {
          const parsed = JSON.parse(raw);
          if (Array.isArray(parsed)) setItems(parsed);
        }
      } catch {
        /* mémoire seule */
      } finally {
        setHydrated(true);
      }
    })();
  }, []);

  useEffect(() => {
    if (!hydrated) return;
    SecureStore.setItemAsync(STORAGE_KEY, JSON.stringify(items)).catch(() => {});
  }, [items, hydrated]);

  const add = useCallback((article) => {
    if (!article?.id) return false;
    let added = false;
    setItems((prev) => {
      if (prev.some((i) => i.id === article.id)) return prev;
      added = true;
      return [...prev, toLine(article)];
    });
    return added;
  }, []);

  const remove = useCallback((id) => setItems((prev) => prev.filter((i) => i.id !== id)), []);
  const clear = useCallback(() => setItems([]), []);
  const has = useCallback((id) => items.some((i) => i.id === id), [items]);

  const count = items.length;
  const subtotal = items.reduce((sum, i) => sum + Number(i.prix || 0), 0);

  const value = useMemo(() => ({
    items, count, subtotal, add, remove, clear, has,
  }), [items, count, subtotal, add, remove, clear, has]);

  return <CartContext.Provider value={value}>{children}</CartContext.Provider>;
}

export function useCart() {
  const ctx = useContext(CartContext);
  if (!ctx) throw new Error('useCart doit être utilisé dans <CartProvider>');
  return ctx;
}
