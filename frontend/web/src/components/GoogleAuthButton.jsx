import { useEffect, useRef, useState } from 'react';
import { GoogleOAuthProvider, GoogleLogin } from '@react-oauth/google';

/**
 * Bouton Google (GSI) avec largeur mesurée.
 * Le SDK Google exige une largeur en pixels (max 400), jamais '100%' :
 * on mesure le conteneur réel pour rester responsive sans valeur en dur.
 */
export default function GoogleAuthButton({ clientId, onSuccess, onError, text = 'continue_with', theme = 'outline', shape = 'square' }) {
  const ref = useRef(null);
  const [width, setWidth] = useState(0);

  useEffect(() => {
    const el = ref.current;
    if (!el) return undefined;
    const measure = () => setWidth(Math.min(Math.floor(el.getBoundingClientRect().width), 400));
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(el);
    return () => observer.disconnect();
  }, []);

  return (
    <div ref={ref} className="min-h-[44px] w-full">
      {width > 0 && (
        <GoogleOAuthProvider clientId={clientId}>
          <GoogleLogin
            onSuccess={onSuccess}
            onError={onError}
            theme={theme}
            shape={shape}
            width={String(width)}
            text={text}
            locale="fr"
          />
        </GoogleOAuthProvider>
      )}
    </div>
  );
}
