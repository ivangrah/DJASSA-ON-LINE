import { Navigate } from 'react-router-dom';

/**
 * Ancienne route de réinitialisation par lien e-mail.
 * Le backend n'émet plus de lien : on redirige vers le flux par code OTP
 * en expliquant la démarche, sans casser l'URL ni le build.
 */
export default function ResetPassword() {
  return (
    <Navigate
      to="/forgot-password"
      replace
      state={{ notice: 'Ce lien de réinitialisation n’est plus utilisé. Saisissez votre e-mail pour recevoir un code de vérification.' }}
    />
  );
}
