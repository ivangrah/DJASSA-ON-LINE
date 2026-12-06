import { useEffect, useRef, useState } from 'react';
import { usePageReveal } from '../hooks/usePageReveal';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { GoogleOAuthProvider, GoogleLogin } from '@react-oauth/google';
import { AlertTriangle, ArrowLeft, Copy, Download, Eye, EyeOff, LockKeyhole, Mail, Sparkles, ShieldCheck, Truck, Zap } from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { Spinner } from '../components/ui';

const GOOGLE_CLIENT_ID = import.meta.env.VITE_GOOGLE_CLIENT_ID ?? '';

export default function Login() {
  const { login, loginWithGoogle, completeSession, mfaVerify, mfaEnrollConfirm, loading, isAuthenticated, user, needsPlan, dashboardPath } = useAuth();
  const scope = useRef(null);
  usePageReveal(scope);
  const toast = useToast();
  const navigate = useNavigate();
  const location = useLocation();
  const from = location.state?.from;

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPwd, setShowPwd] = useState(false);

  // --- MFA admin (Lot 3) : challenge uniquement en mémoire, jamais stocké ---
  const [step, setStep] = useState('password'); // password | mfa | enroll | recovery
  const [challengeToken, setChallengeToken] = useState('');
  const [challengeExpiresAt, setChallengeExpiresAt] = useState(null);
  const [secretBase32, setSecretBase32] = useState('');
  const [otpauthUri, setOtpauthUri] = useState('');
  const [mfaCode, setMfaCode] = useState('');
  const [mfaMode, setMfaMode] = useState('code'); // code | recovery
  const [mfaError, setMfaError] = useState('');
  const [attempts, setAttempts] = useState(0);
  const [pendingSession, setPendingSession] = useState(null);
  const [recoveryCodes, setRecoveryCodes] = useState([]);
  const [ackSaved, setAckSaved] = useState(false);
  const mfaCodeRef = useRef(null);

  useEffect(() => {
    if (step === 'mfa' || step === 'enroll') mfaCodeRef.current?.focus();
  }, [step]);

  /** Intercepte les réponses MFA avant tout stockage de session. Retourne true si gate. */
  const handleMfaGate = (data) => {
    if (data?.mfa_required || data?.mfa_enrollment_required) {
      setChallengeToken(data.challenge_token ?? '');
      setChallengeExpiresAt(data.expires_at ?? null);
      setMfaCode('');
      setMfaError('');
      setAttempts(0);
      setMfaMode('code');
      if (data.mfa_enrollment_required) {
        setSecretBase32(data.secret_base32 ?? '');
        setOtpauthUri(data.otpauth_uri ?? '');
        setStep('enroll');
      } else {
        setStep('mfa');
      }
      return true;
    }
    return false;
  };

  const resetMfa = (message) => {
    setStep('password');
    setChallengeToken('');
    setChallengeExpiresAt(null);
    setSecretBase32('');
    setOtpauthUri('');
    setMfaCode('');
    setMfaError(message ?? '');
    setAttempts(0);
    setPassword('');
  };

  const challengeExpire = () => {
    if (!challengeExpiresAt) return false;
    const t = new Date(challengeExpiresAt).getTime();
    return !Number.isNaN(t) && Date.now() > t;
  };

  const copyText = async (text, label) => {
    try {
      await navigator.clipboard.writeText(text);
      toast.success(`${label} copié.`);
    } catch {
      toast.error('Copie impossible sur cet appareil — sélectionnez le texte manuellement.');
    }
  };

  // Une offre non choisie force l'onboarding, quelle que soit la page demandée.
  useEffect(() => {
    if (!isAuthenticated || !user) return;
    // Un admin va toujours dans son espace, quelle que soit la page d'origine.
    const destination = user?.role === 'admin'
      ? '/admin'
      : needsPlan
        ? '/choisir-offre'
        : from && !['/moi', '/pro/dashboard', '/login', '/register', '/maintenance'].includes(from)
          ? from
          : dashboardPath ?? '/';
    navigate(destination, { replace: true });
  }, [isAuthenticated, user, needsPlan, dashboardPath, from, navigate]);

  const submit = async (e) => {
    e.preventDefault();
    try {
      const data = await login(email, password);
      if (handleMfaGate(data)) return;
      toast.success('Bienvenue sur le Djassa !');
    } catch (error) {
      toast.error(error.response?.data?.message ?? 'Identifiants invalides.');
    }
  };

  const googleDev = async () => {
    try {
      const data = await loginWithGoogle('dev.testeur-web');
      if (handleMfaGate(data)) return;
      toast.success('Connexion Google (mode dev) réussie.');
    } catch (error) {
      toast.error(error.response?.data?.message ?? 'Connexion Google impossible.');
    }
  };

  const submitMfa = async (e) => {
    e.preventDefault();
    setMfaError('');
    if (challengeExpire()) {
      resetMfa('Le code de vérification a expiré. Reconnectez-vous pour en recevoir un nouveau.');
      return;
    }
    const value = mfaCode.trim();
    if (mfaMode === 'code' && !/^\d{6}$/.test(value)) {
      setMfaError('Saisissez le code à 6 chiffres affiché dans votre application.');
      mfaCodeRef.current?.focus();
      return;
    }
    if (mfaMode === 'recovery' && !value) {
      setMfaError('Saisissez un code de récupération.');
      mfaCodeRef.current?.focus();
      return;
    }
    try {
      await mfaVerify({
        challenge_token: challengeToken,
        ...(mfaMode === 'code' ? { code: value } : { recovery_code: value }),
      });
      toast.success('Bienvenue sur le Djassa !');
    } catch (error) {
      setAttempts((n) => n + 1);
      setMfaCode('');
      const message = error.response?.data?.message ?? 'Code invalide.';
      setMfaError(message === 'Code invalide.' ? 'Code invalide. Vérifiez le code puis réessayez.' : message);
      mfaCodeRef.current?.focus();
    }
  };

  const submitEnroll = async (e) => {
    e.preventDefault();
    setMfaError('');
    if (challengeExpire()) {
      resetMfa('La session d’enrôlement a expiré. Reconnectez-vous pour recommencer.');
      return;
    }
    const value = mfaCode.trim();
    if (!/^\d{6}$/.test(value)) {
      setMfaError('Saisissez le code à 6 chiffres généré par votre application.');
      mfaCodeRef.current?.focus();
      return;
    }
    try {
      const data = await mfaEnrollConfirm({ challenge_token: challengeToken, code: value });
      setPendingSession({ user: data.user, token: data.token });
      setRecoveryCodes(Array.isArray(data.recovery_codes) ? data.recovery_codes : []);
      setAckSaved(false);
      setStep('recovery');
    } catch (error) {
      setAttempts((n) => n + 1);
      setMfaCode('');
      const message = error.response?.data?.message ?? 'Code invalide.';
      setMfaError(message === 'Code invalide.' ? 'Code invalide. Vérifiez le code puis réessayez.' : message);
      mfaCodeRef.current?.focus();
    }
  };

  const downloadRecoveryCodes = () => {
    const content = [
      'Djassa Online — Codes de récupération MFA (admin)',
      'Conservez ce fichier en lieu sûr : chaque code est utilisable une seule fois.',
      '',
      ...recoveryCodes,
    ].join('\n');
    const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'djassa-codes-recuperation.txt';
    a.click();
    URL.revokeObjectURL(url);
  };

  const finishRecovery = () => {
    if (!pendingSession || !ackSaved) return;
    completeSession(pendingSession.user, pendingSession.token);
    toast.success('Bienvenue sur le Djassa !');
  };

  return (
    <div ref={scope} data-reveal className="flex min-h-[calc(100vh-3.5rem)] items-center justify-center bg-[#F1F5F9] px-4 py-8 sm:px-6">
      {/* Carte blanche arrondie */}
      <div className="grid w-full max-w-6xl overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-[0_20px_60px_rgba(18,18,18,0.08)] md:grid-cols-2">

        {/* Panneau rouge vif */}
        <div className="relative hidden min-h-[380px] flex-col overflow-hidden bg-[#780000] p-5 text-white sm:min-h-[460px] sm:p-8 md:flex md:min-h-[520px] md:p-9">
          {/* dégradé vers un rouge plus soutenu */}
          <div className="absolute inset-0 bg-gradient-to-br from-[#780000] via-[#780000] to-[#780000]" aria-hidden="true" />

          {/* Retour à l'accueil — desktop (dans le panneau) */}
          <Link to="/" className="absolute right-8 top-8 z-20 hidden items-center gap-1.5 rounded-[5px] bg-white/15 px-3 py-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-white/25 md:inline-flex">
            <ArrowLeft size={24} strokeWidth={2.8} /> Retour à l'accueil
          </Link>

          <div className="relative z-10 pt-8 sm:pt-10 md:pt-12">
            <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-white/15 px-3 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-white">
              <Sparkles size={16} /> Le marché d'Abidjan
            </span>
            <h2 className="mt-3 font-spacegrotesk text-2xl font-extrabold leading-[1.1] tracking-tight sm:text-3xl md:text-[36px]">
              Le Djassa dans<br />ta poche<span className="text-white/70">.</span>
            </h2>
            <div className="mt-3 h-0.5 w-16 rounded-[5px] bg-white/70" aria-hidden="true" />
            <p className="mt-3 max-w-sm font-DM-Sans text-xs leading-relaxed text-white/85 sm:text-[12.5px]">
              Achète, vends et troque en toute confiance — paiement sécurisé par séquestre, code PIN à la remise et boutiques pro vérifiées.
            </p>
            <div className="mt-3 flex flex-wrap gap-1.5 md:mt-5 md:gap-2">
              <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-white/10 px-2.5 py-1.5 font-DM-Sans text-xs font-semibold text-white/90"><ShieldCheck size={20} /> Paiement sécurisé</span>
              <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-white/10 px-2.5 py-1.5 font-DM-Sans text-xs font-semibold text-white/90"><Zap size={20} /> Ventes flash</span>
              <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-white/10 px-2.5 py-1.5 font-DM-Sans text-xs font-semibold text-white/90"><Truck size={20} /> Remise en main propre</span>
            </div>
          </div>

          {/* Illustration — panier avec produits flottants */}
          <div className="relative z-10 mt-auto flex flex-1 items-end justify-center pt-1 md:pt-3">
            <img
              src="/images/illustrations/cart-3d-phone.webp"
              alt="Panier Djassa sur mobile — achats en ligne"
              className="art-warm h-40 w-auto max-w-[90%] select-none object-contain drop-shadow-[0_18px_40px_rgba(0,0,0,0.25)] sm:h-56 md:h-[380px] lg:h-[440px]"
             loading="lazy" decoding="async" />
          </div>
        </div>

        {/* Formulaire */}
        <div className="flex flex-col justify-center px-5 py-8 sm:px-10 sm:py-9 md:px-16 lg:px-24">
          <div className="mx-auto w-full max-w-sm">
            {/* Retour à l'accueil — mobile uniquement */}
            <Link to="/" className="mb-6 inline-flex items-center gap-1.5 rounded-[5px] bg-djassa-gray/15 px-3 py-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-djassa-black transition hover:bg-djassa-red/10 md:hidden">
              <ArrowLeft size={24} strokeWidth={2.8} /> Retour à l'accueil
            </Link>

            {/* Logo + marque centrés */}
            <div className="flex flex-col items-center">
              <img src="/images/logo-mark.svg" alt="" className="h-12 w-12 rounded-[5px] object-contain shadow-[0_8px_20px_rgba(120,0,0,0.35)]" />
              <p className="mt-2.5 font-spacegrotesk text-[15px] font-extrabold tracking-tight text-djassa-black">Djassa <span className="text-[#780000]">Online</span></p>
              <h1 className="mt-5 font-spacegrotesk text-[26px] font-extrabold tracking-tight text-djassa-black">Content de te revoir</h1>
              <p className="mt-1 font-DM-Sans text-xs text-djassa-black/70">Connecte-toi à ton compte Djassa.</p>
            </div>

            {/* Étape MFA : vérification (admin avec MFA active) */}
            {step === 'mfa' && (
              <div className="mt-6">
                <h2 className="font-spacegrotesk text-lg font-extrabold tracking-tight text-djassa-black">Vérification en deux étapes</h2>
                <p className="mt-1 font-DM-Sans text-xs leading-relaxed text-djassa-black/70">
                  {mfaMode === 'code'
                    ? 'Ouvrez votre application d’authentification et saisissez le code à 6 chiffres pour terminer la connexion.'
                    : 'Saisissez l’un de vos codes de récupération (chaque code ne fonctionne qu’une seule fois).'}
                </p>
                {mfaError && (
                  <p role="alert" className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 font-DM-Sans text-xs font-semibold text-djassa-black">
                    <AlertTriangle size={16} aria-hidden="true" className="mt-0.5 shrink-0 text-djassa-red" />
                    <span>{mfaError}</span>
                  </p>
                )}
                <form onSubmit={submitMfa} className="mt-4 space-y-3" noValidate>
                  <div>
                    <label htmlFor="mfa-code" className="label">{mfaMode === 'code' ? 'Code à 6 chiffres' : 'Code de récupération'}</label>
                    <input
                      id="mfa-code"
                      ref={mfaCodeRef}
                      className="input-auth text-center"
                      type={mfaMode === 'code' ? 'text' : 'text'}
                      inputMode={mfaMode === 'code' ? 'numeric' : 'text'}
                      autoComplete="one-time-code"
                      value={mfaCode}
                      onChange={(e) => {
                        const v = e.target.value;
                        setMfaCode(mfaMode === 'code' ? v.replace(/\D/g, '').slice(0, 6) : v.slice(0, 64));
                        if (mfaError) setMfaError('');
                      }}
                      placeholder={mfaMode === 'code' ? '123456' : 'Code de récupération'}
                      aria-invalid={Boolean(mfaError)}
                      aria-describedby={mfaError ? 'mfa-code-error' : undefined}
                    />
                  </div>
                  <button type="submit" disabled={loading} className="w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-60">
                    {loading ? <Spinner size={16} /> : 'Vérifier et se connecter'}
                  </button>
                </form>
                {attempts > 0 && (
                  <p className="mt-2 font-DM-Sans text-xs text-djassa-black/60" aria-live="polite">
                    Tentative n°{attempts} — en cas d’échecs répétés, le challenge expire et il faudra se reconnecter.
                  </p>
                )}
                <button
                  type="button"
                  className="mt-3 flex min-h-[44px] w-full items-center justify-center px-2 font-DM-Sans text-xs font-semibold text-djassa-black/70 hover:text-djassa-red"
                  onClick={() => { setMfaMode(mfaMode === 'code' ? 'recovery' : 'code'); setMfaCode(''); setMfaError(''); mfaCodeRef.current?.focus(); }}
                >
                  {mfaMode === 'code' ? 'Utiliser un code de récupération à la place' : 'Utiliser le code de l’application à la place'}
                </button>
                <button
                  type="button"
                  className="flex min-h-[44px] w-full items-center justify-center gap-1.5 px-2 font-DM-Sans text-xs font-semibold text-djassa-black/70 hover:text-djassa-red"
                  onClick={() => resetMfa('')}
                >
                  <ArrowLeft size={16} aria-hidden="true" /> Retour à la connexion
                </button>
              </div>
            )}

            {/* Étape MFA : enrôlement (première connexion admin) */}
            {step === 'enroll' && (
              <div className="mt-6">
                <h2 className="font-spacegrotesk text-lg font-extrabold tracking-tight text-djassa-black">Activez la vérification en deux étapes</h2>
                <p className="mt-1 font-DM-Sans text-xs leading-relaxed text-djassa-black/70">
                  Votre compte administrateur doit être protégé par un code temporaire. Ouvrez votre application
                  d’authentification, ajoutez manuellement cette clé, puis saisissez le code généré pour confirmer.
                </p>
                {mfaError && (
                  <p role="alert" className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 font-DM-Sans text-xs font-semibold text-djassa-black">
                    <AlertTriangle size={16} aria-hidden="true" className="mt-0.5 shrink-0 text-djassa-red" />
                    <span>{mfaError}</span>
                  </p>
                )}
                <div className="mt-4 space-y-3">
                  <div>
                    <label htmlFor="mfa-secret" className="label">Clé secrète à ajouter manuellement</label>
                    <div className="flex gap-2">
                      <input id="mfa-secret" className="input-auth font-mono" type="text" readOnly value={secretBase32} aria-describedby="mfa-secret-aide" />
                      <button type="button" className="btn-outline btn-sm shrink-0" onClick={() => copyText(secretBase32, 'Clé secrète')}>
                        <Copy size={16} aria-hidden="true" /> Copier
                      </button>
                    </div>
                    <p id="mfa-secret-aide" className="mt-1.5 font-DM-Sans text-xs text-djassa-black/60">
                      Ne partagez jamais cette clé. Elle ne sera affichée qu’une seule fois.
                    </p>
                  </div>
                  {otpauthUri && (
                    <details className="rounded-[5px] bg-djassa-cloud/60 px-3 py-2">
                      <summary className="cursor-pointer font-DM-Sans text-xs font-semibold text-djassa-black/70">Lien otpauth (alternative copiable)</summary>
                      <div className="mt-2 flex gap-2">
                        <input className="input-auth font-mono !text-xs" type="text" readOnly value={otpauthUri} aria-label="Lien otpauth" />
                        <button type="button" className="btn-outline btn-sm shrink-0" onClick={() => copyText(otpauthUri, 'Lien otpauth')}>
                          <Copy size={16} aria-hidden="true" /> Copier
                        </button>
                      </div>
                    </details>
                  )}
                </div>
                <form onSubmit={submitEnroll} className="mt-4 space-y-3" noValidate>
                  <div>
                    <label htmlFor="mfa-enroll-code" className="label">Code de confirmation à 6 chiffres</label>
                    <input
                      id="mfa-enroll-code"
                      ref={mfaCodeRef}
                      className="input-auth text-center"
                      type="text"
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      value={mfaCode}
                      onChange={(e) => { setMfaCode(e.target.value.replace(/\D/g, '').slice(0, 6)); if (mfaError) setMfaError(''); }}
                      placeholder="123456"
                      aria-invalid={Boolean(mfaError)}
                    />
                  </div>
                  <button type="submit" disabled={loading} className="w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-60">
                    {loading ? <Spinner size={16} /> : 'Confirmer et continuer'}
                  </button>
                </form>
                <button
                  type="button"
                  className="mt-3 flex min-h-[44px] w-full items-center justify-center gap-1.5 px-2 font-DM-Sans text-xs font-semibold text-djassa-black/70 hover:text-djassa-red"
                  onClick={() => resetMfa('')}
                >
                  <ArrowLeft size={16} aria-hidden="true" /> Retour à la connexion
                </button>
              </div>
            )}

            {/* Étape MFA : codes de récupération (affichés une seule fois) */}
            {step === 'recovery' && (
              <div className="mt-6">
                <h2 className="font-spacegrotesk text-lg font-extrabold tracking-tight text-djassa-black">Codes de récupération</h2>
                <p role="alert" className="mt-3 flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2.5 font-DM-Sans text-xs font-bold text-djassa-black">
                  <AlertTriangle size={16} aria-hidden="true" className="mt-0.5 shrink-0 text-djassa-red" />
                  <span>Sauvegardez-les maintenant, ils ne seront plus affichés. Sans eux, vous ne pourrez pas récupérer votre compte en cas de perte de l’application.</span>
                </p>
                <ul className="mt-4 grid grid-cols-1 gap-1.5 sm:grid-cols-2" aria-label="Vos codes de récupération">
                  {recoveryCodes.map((code) => (
                    <li key={code} className="rounded-[5px] bg-djassa-cloud px-3 py-2 text-center font-mono text-sm font-bold tracking-wide text-djassa-black [overflow-wrap:anywhere]">{code}</li>
                  ))}
                </ul>
                <div className="mt-4 flex flex-wrap gap-2">
                  <button type="button" className="btn-outline btn-sm inline-flex items-center gap-1.5" onClick={downloadRecoveryCodes}>
                    <Download size={16} aria-hidden="true" /> Télécharger (.txt)
                  </button>
                  <button type="button" className="btn-outline btn-sm inline-flex items-center gap-1.5" onClick={() => copyText(recoveryCodes.join('\n'), 'Codes de récupération')}>
                    <Copy size={16} aria-hidden="true" /> Tout copier
                  </button>
                </div>
                <label htmlFor="mfa-ack" className="mt-4 flex min-h-[44px] cursor-pointer items-center gap-2.5 rounded-[5px] px-2 font-DM-Sans text-xs font-semibold text-djassa-black">
                  <input
                    id="mfa-ack"
                    type="checkbox"
                    className="h-5 w-5 shrink-0 accent-[#780000]"
                    checked={ackSaved}
                    onChange={(e) => setAckSaved(e.target.checked)}
                  />
                  Je les ai sauvegardés en lieu sûr
                </label>
                <button
                  type="button"
                  disabled={!ackSaved}
                  onClick={finishRecovery}
                  className="mt-2 w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-50"
                >
                  Continuer vers l’administration
                </button>
              </div>
            )}

            {step === 'password' && (
              <>
            {/* Champs */}
            <form onSubmit={submit} className="mt-6 space-y-3">
              <div>
                <label htmlFor="email" className="sr-only">Adresse e-mail</label>
                <div className="relative">
                  <Mail size={24} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/70" />
                  <input id="email" type="email" required autoComplete="email" className="input-auth !pl-10" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Adresse e-mail" />
                </div>
              </div>
              <div>
                <label htmlFor="password" className="sr-only">Mot de passe</label>
                <div className="relative">
                  <LockKeyhole size={24} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/70" />
                  <input id="password" type={showPwd ? 'text' : 'password'} required autoComplete="current-password" className="input-auth !pl-10 !pr-10" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="Mot de passe" />
                  <button type="button" onClick={() => setShowPwd((v) => !v)} className="absolute right-1 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center text-djassa-black/70 transition hover:text-djassa-black" aria-label={showPwd ? 'Masquer le mot de passe' : 'Afficher le mot de passe'} aria-pressed={showPwd}>
                    {showPwd ? <EyeOff size={24} /> : <Eye size={24} />}
                  </button>
                </div>
              </div>
              <button type="button" onClick={() => toast.info('Contactez le support Djassa pour réinitialiser votre mot de passe.')} className="flex min-h-[44px] w-full items-center justify-end px-2 text-right font-DM-Sans text-xs font-semibold text-djassa-black/70 hover:text-djassa-red">Mot de passe oublié ?</button>

              <button type="submit" className="mt-2 w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98]" disabled={loading}>
                {loading ? <Spinner size={16} className="" /> : 'Se connecter'}
              </button>
            </form>

            {/* Séparateur */}
            <div className="my-5 flex items-center gap-3 font-DM-Sans text-xs text-djassa-black/70">
              <span className="h-px flex-1 bg-djassa-black/10" /> Ou connecte-toi avec <span className="h-px flex-1 bg-djassa-black/10" />
            </div>

            {/* Google + Facebook */}
            <div className="grid grid-cols-2 gap-2.5">
              {GOOGLE_CLIENT_ID ? (
                <GoogleOAuthProvider clientId={GOOGLE_CLIENT_ID}>
                  <GoogleLogin onSuccess={async (r) => { try { const data = await loginWithGoogle(r.credential); if (!handleMfaGate(data)) toast.success('Bienvenue sur le Djassa !'); } catch { toast.error('Échec Google.'); } }} onError={() => toast.error('Échec Google.')} theme="outline" shape="square" width="100%" text="continue_with" locale="fr" />
                </GoogleOAuthProvider>
              ) : (
                <button type="button" onClick={googleDev} className="flex min-h-[44px] items-center justify-center gap-2 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card py-2.5 font-spacegrotesk text-xs font-bold text-djassa-black transition hover:bg-djassa-cloud">
                  <GoogleGlyph /> Google
                </button>
              )}
              <button type="button" onClick={() => toast.info('Connexion Facebook bientôt disponible.')} className="flex min-h-[44px] items-center justify-center gap-2 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card py-2.5 font-spacegrotesk text-xs font-bold text-djassa-black transition hover:bg-djassa-cloud">
                <FacebookGlyph /> Facebook
              </button>
            </div>

            <p className="mt-6 text-center font-DM-Sans text-xs text-djassa-black/70">
              Pas encore de compte ? <Link to="/register" className="font-spacegrotesk font-extrabold text-[#780000] hover:underline">S'inscrire</Link>
            </p>

            {/* Démo repliée */}
            <details className="group mt-4 rounded-[5px] bg-djassa-cloud/50 px-3 py-2">
              <summary className="cursor-pointer font-DM-Sans text-xs font-semibold text-djassa-black/70">Comptes de démonstration</summary>
              <div className="mt-1.5 space-y-0.5 font-DM-Sans text-xs text-djassa-black/70">
                <p><code>koffi@djassaonline.ci</code> / <code>password</code> — particulier</p>
                <p><code>bakayoko@djassaonline.ci</code> / <code>password</code> — pro</p>
              </div>
            </details>
              </>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}

function GoogleGlyph() {
  return (
    <svg viewBox="0 0 48 48" className="h-4 w-4" aria-hidden="true"><path fill="#780000" d="M43.6 20.1H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.9 1.2 8 3l5.7-5.7C34.1 6 29.4 4 24 4 13 4 4 13 4 24s9 20 20 20 20-9 20-20c0-1.3-.1-2.6-.4-3.9z" /><path fill="#780000" d="M6.3 14.7l6.6 4.8C14.7 15.1 18.9 12 24 12c3.1 0 5.9 1.2 8 3l5.7-5.7C34.1 6 29.4 4 24 4 16.3 4 9.6 8.3 6.3 14.7z" /><path fill="#4CAF50" d="M24 44c5.2 0 10-2 13.6-5.2l-6.3-5.2C29.3 35.1 26.8 36 24 36c-5.2 0-9.6-3.3-11.2-8l-6.5 5C9.5 39.6 16.2 44 24 44z" /><path fill="#1976D2" d="M43.6 20.1H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4 5.9l6.3 5.2C36.9 39.2 44 34 44 24c0-1.3-.1-2.6-.4-3.9z" /></svg>
  );
}

function FacebookGlyph() {
  return (
    <svg viewBox="0 0 24 24" className="h-4 w-4" aria-hidden="true"><path fill="#1877F2" d="M24 12.07C24 5.4 18.63 0 12 0S0 5.4 0 12.07C0 18.1 4.39 23.1 10.13 24v-8.44H7.08v-3.49h3.05V9.41c0-3.02 1.79-4.69 4.53-4.69 1.31 0 2.68.24 2.68.24v2.96h-1.51c-1.49 0-1.96.93-1.96 1.89v2.26h3.32l-.53 3.49h-2.79V24C19.61 23.1 24 18.1 24 12.07z" /></svg>
  );
}

export { GoogleGlyph };
