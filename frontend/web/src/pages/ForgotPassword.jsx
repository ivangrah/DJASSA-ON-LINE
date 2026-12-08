import { useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import {
  AlertTriangle, ArrowLeft, Check, CheckCircle2, Eye, EyeOff, KeyRound, LockKeyhole, Mail, ShieldCheck,
} from 'lucide-react';
import AuthLayout from '../components/AuthLayout';
import { Spinner } from '../components/ui';
import { api } from '../lib/api';

const EMAIL_RE = /\S+@\S+\.\S+/;
const GENERIC_MESSAGE = 'Si cette adresse est connue, un code de réinitialisation a été envoyé.';
const CODE_LENGTH = 6;
const CODE_TTL_SECONDS = 15 * 60;
const RESEND_COOLDOWN_SECONDS = 60;
const STEPS = ['E-mail', 'Code', 'Mot de passe'];

const TITLES = {
  email: { title: 'Mot de passe oublié', subtitle: 'Recevez un code de vérification par e-mail.' },
  code: { title: 'Code de vérification', subtitle: 'Saisissez le code à 6 chiffres reçu par e-mail.' },
  password: { title: 'Nouveau mot de passe', subtitle: 'Choisissez un mot de passe solide pour votre compte.' },
  done: { title: 'Mot de passe réinitialisé', subtitle: 'Vous pouvez maintenant vous connecter.' },
};

function formatDuration(totalSeconds) {
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

function remainingAttempts(payload) {
  const raw = payload?.essais_restants ?? payload?.attempts_left ?? payload?.tentatives_restantes ?? payload?.remaining_attempts;
  return raw === undefined || raw === null || Number.isNaN(Number(raw)) ? null : Number(raw);
}

export default function ForgotPassword() {
  const location = useLocation();
  const notice = location.state?.notice ?? '';

  const [step, setStep] = useState('email'); // email → code → password → done
  const [email, setEmail] = useState('');
  const [code, setCode] = useState('');
  const [resetToken, setResetToken] = useState(''); // en mémoire uniquement, jamais URL/localStorage
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [showPwd, setShowPwd] = useState(false);
  const [busy, setBusy] = useState(''); // '' | send | verify | resend | reset
  const [serverMessage, setServerMessage] = useState('');
  const [emailError, setEmailError] = useState('');
  const [codeError, setCodeError] = useState('');
  const [passwordError, setPasswordError] = useState('');
  const [cooldown, setCooldown] = useState(0);
  const [expiresIn, setExpiresIn] = useState(0);

  // Décompte du renvoi de code (après 429) et expiration du code (15 min).
  useEffect(() => {
    if (cooldown <= 0) return undefined;
    const timer = window.setTimeout(() => setCooldown((value) => value - 1), 1000);
    return () => window.clearTimeout(timer);
  }, [cooldown]);

  useEffect(() => {
    if (step !== 'code' || expiresIn <= 0) return undefined;
    const timer = window.setTimeout(() => setExpiresIn((value) => value - 1), 1000);
    return () => window.clearTimeout(timer);
  }, [step, expiresIn]);

  const stepIndex = step === 'email' ? 0 : step === 'code' ? 1 : 2;
  const longEnough = password.length >= 8;
  const matches = password.length > 0 && password === confirmation;

  const sendCode = async (event) => {
    event.preventDefault();
    const value = email.trim();
    if (!EMAIL_RE.test(value)) {
      setEmailError('Saisissez une adresse e-mail valide.');
      return;
    }
    setEmailError('');
    setBusy('send');
    try {
      const { data } = await api.post('/auth/forgot-password', { email: value });
      setServerMessage(data?.message ?? GENERIC_MESSAGE);
      setCode('');
      setCodeError('');
      setResetToken('');
      setExpiresIn(CODE_TTL_SECONDS);
      setStep('code');
    } catch (error) {
      const status = error.response?.status;
      if (status === 429) setEmailError('Trop de demandes en peu de temps. Patientez quelques minutes avant de réessayer.');
      else setEmailError(error.response?.data?.message ?? 'Envoi impossible pour le moment. Réessayez dans un instant.');
    } finally {
      setBusy('');
    }
  };

  const resendCode = async () => {
    if (cooldown > 0 || busy) return;
    setBusy('resend');
    setCodeError('');
    try {
      const { data } = await api.post('/auth/forgot-password', { email: email.trim() });
      setServerMessage(data?.message ?? GENERIC_MESSAGE);
      setExpiresIn(CODE_TTL_SECONDS);
    } catch (error) {
      const status = error.response?.status;
      if (status === 429) {
        setCooldown(RESEND_COOLDOWN_SECONDS);
        setCodeError('Trop de demandes en peu de temps. Patientez avant de renvoyer un code.');
      } else {
        setCodeError(error.response?.data?.message ?? 'Renvoi impossible pour le moment. Réessayez dans un instant.');
      }
    } finally {
      setBusy('');
    }
  };

  const verifyCode = async (event) => {
    event.preventDefault();
    if (code.length !== CODE_LENGTH) {
      setCodeError(`Saisissez les ${CODE_LENGTH} chiffres du code reçu.`);
      return;
    }
    setCodeError('');
    setBusy('verify');
    try {
      const { data } = await api.post('/auth/reset-password/verify', { email: email.trim(), code });
      const token = data?.reset_token ?? data?.data?.reset_token;
      if (!token) {
        setCodeError('Réponse inattendue du serveur. Réessayez ou demandez un nouveau code.');
        return;
      }
      setResetToken(token);
      setPassword('');
      setConfirmation('');
      setPasswordError('');
      setStep('password');
    } catch (error) {
      const status = error.response?.status;
      const payload = error.response?.data ?? {};
      const left = remainingAttempts(payload);
      if (status === 423 || left === 0) {
        setEmailError('Code verrouillé après 5 essais. Demandez un nouveau code.');
        setCode('');
        setStep('email');
      } else if (status === 422) {
        setCodeError(`${payload.message ?? 'Code invalide ou expiré.'}${left !== null ? ` Il vous reste ${left} essai(s).` : ''}`);
      } else if (status === 429) {
        setCodeError('Trop de tentatives. Patientez quelques minutes avant de réessayer.');
      } else {
        setCodeError(payload.message ?? 'Vérification impossible pour le moment. Réessayez.');
      }
    } finally {
      setBusy('');
    }
  };

  const resetPassword = async (event) => {
    event.preventDefault();
    if (!resetToken) {
      setEmailError('Session expirée. Saisissez votre e-mail pour recevoir un nouveau code.');
      setStep('email');
      return;
    }
    if (!longEnough) { setPasswordError('Le mot de passe doit contenir au moins 8 caractères.'); return; }
    if (!matches) { setPasswordError('Les deux mots de passe ne correspondent pas.'); return; }
    setPasswordError('');
    setBusy('reset');
    try {
      const { data } = await api.post('/auth/reset-password', {
        email: email.trim(),
        reset_token: resetToken,
        password,
        password_confirmation: confirmation,
      });
      setResetToken('');
      setServerMessage(data?.message ?? 'Mot de passe réinitialisé.');
      setStep('done');
    } catch (error) {
      const status = error.response?.status;
      if (status === 422) setPasswordError(error.response?.data?.message ?? 'Code invalide ou expiré, ou mot de passe refusé. Vérifiez le code ou demandez-en un nouveau.');
      else if (status === 429) setPasswordError('Trop de tentatives. Patientez quelques minutes avant de réessayer.');
      else setPasswordError(error.response?.data?.message ?? 'Réinitialisation impossible pour le moment. Réessayez.');
    } finally {
      setBusy('');
    }
  };

  const backToEmail = () => {
    setStep('email');
    setCode('');
    setCodeError('');
    setPasswordError('');
    setResetToken('');
  };

  return (
    <AuthLayout title={TITLES[step].title} subtitle={TITLES[step].subtitle}>
      {step !== 'done' && (
        <ol className="mt-5 flex items-center" aria-label="Étapes de réinitialisation">
          {STEPS.map((label, i) => (
            <li key={label} className="flex flex-1 items-center last:flex-none" aria-current={i === stepIndex ? 'step' : undefined}>
              <div className="flex flex-col items-center gap-1">
                <span className={`flex h-7 w-7 items-center justify-center rounded-[5px] font-spacegrotesk text-xs font-extrabold ${i <= stepIndex ? 'bg-[#780000] text-white' : 'bg-djassa-gray/15 text-djassa-black/60'}`}>
                  {i < stepIndex ? <Check size={16} strokeWidth={3} aria-hidden="true" /> : i + 1}
                </span>
                <span className={`font-DM-Sans text-xs font-semibold ${i === stepIndex ? 'text-djassa-black' : 'text-djassa-black/60'}`}>{label}</span>
              </div>
              {i < STEPS.length - 1 && <span className={`mx-1.5 h-0.5 flex-1 rounded-[5px] ${i < stepIndex ? 'bg-[#780000]' : 'bg-djassa-cloud'}`} aria-hidden="true" />}
            </li>
          ))}
        </ol>
      )}

      {/* (a) Adresse e-mail */}
      {step === 'email' && (
        <>
          {notice && (
            <p role="status" className="mt-4 flex items-start gap-2 rounded-[5px] bg-djassa-cloud px-3 py-2.5 font-DM-Sans text-xs leading-relaxed text-djassa-black">
              <ShieldCheck size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
              <span>{notice}</span>
            </p>
          )}
          {emailError && (
            <p id="forgot-email-error" role="alert" className="mt-4 flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 font-DM-Sans text-xs font-semibold text-djassa-black">
              <AlertTriangle size={16} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
              <span>{emailError}</span>
            </p>
          )}
          <form onSubmit={sendCode} className="mt-4 space-y-3" noValidate>
            <div>
              <label htmlFor="forgot-email" className="sr-only">Adresse e-mail</label>
              <div className="relative">
                <Mail size={24} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/70" aria-hidden="true" />
                <input
                  id="forgot-email"
                  type="email"
                  required
                  autoFocus
                  autoComplete="email"
                  className="input-auth !pl-10"
                  placeholder="Adresse e-mail"
                  value={email}
                  onChange={(e) => { setEmail(e.target.value); if (emailError) setEmailError(''); }}
                  aria-invalid={Boolean(emailError)}
                  aria-describedby={emailError ? 'forgot-email-error' : 'forgot-email-aide'}
                />
              </div>
              <p id="forgot-email-aide" className="mt-1.5 font-DM-Sans text-xs leading-relaxed text-djassa-black/60">
                Nous enverrons un code à {CODE_LENGTH} chiffres si un compte existe. Aucune information sur l’existence du compte n’est révélée.
              </p>
            </div>

            <button type="submit" disabled={busy === 'send'} className="mt-2 w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-60">
              {busy === 'send' ? <Spinner size={16} /> : <>Recevoir un code <Mail size={16} aria-hidden="true" /></>}
            </button>
          </form>
        </>
      )}

      {/* (b) Code à 6 chiffres */}
      {step === 'code' && (
        <>
          <p role="status" aria-live="polite" className="mt-4 flex items-start gap-2 rounded-[5px] bg-djassa-cloud px-3 py-2.5 font-DM-Sans text-xs leading-relaxed text-djassa-black">
            <Mail size={16} className="mt-0.5 shrink-0 text-[#780000]" aria-hidden="true" />
            <span>{serverMessage || GENERIC_MESSAGE}</span>
          </p>

          <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
            <p className="min-w-0 font-DM-Sans text-xs text-djassa-black/65 [overflow-wrap:anywhere]">
              Code envoyé à <span className="font-semibold text-djassa-black">{email.trim()}</span>
            </p>
            <button type="button" onClick={backToEmail} className="inline-flex min-h-[44px] items-center gap-1 px-1 font-DM-Sans text-xs font-semibold text-djassa-black/70 transition hover:text-djassa-red">
              <ArrowLeft size={16} aria-hidden="true" /> Changer d’adresse
            </button>
          </div>

          <form onSubmit={verifyCode} className="mt-2 space-y-3" noValidate>
            <div>
              <label htmlFor="forgot-code" className="label">Code à {CODE_LENGTH} chiffres</label>
              <div className="relative">
                <KeyRound size={24} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/70" aria-hidden="true" />
                <input
                  id="forgot-code"
                  type="text"
                  required
                  autoFocus
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  pattern="[0-9]*"
                  maxLength={CODE_LENGTH}
                  className="input-auth !pl-10 text-center font-spacegrotesk"
                  placeholder="123456"
                  value={code}
                  onChange={(e) => { setCode(e.target.value.replace(/\D/g, '').slice(0, CODE_LENGTH)); if (codeError) setCodeError(''); }}
                  aria-invalid={Boolean(codeError)}
                  aria-describedby={codeError ? 'forgot-code-error' : 'forgot-code-aide'}
                />
              </div>
              <p id="forgot-code-aide" className="mt-1 flex items-center justify-between gap-2 font-DM-Sans text-xs text-djassa-black/55">
                <span>Valable 15 minutes, une seule utilisation.</span>
                <span className={`shrink-0 font-semibold tabular-nums ${expiresIn > 0 ? 'text-djassa-black/70' : 'text-[#780000]'}`}>
                  {expiresIn > 0 ? `Expire dans ${formatDuration(expiresIn)}` : 'Code expiré'}
                </span>
              </p>
              {codeError && (
                <p id="forgot-code-error" role="alert" className="mt-2 flex items-start gap-1.5 font-DM-Sans text-xs font-semibold text-djassa-black">
                  <AlertTriangle size={16} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
                  <span>{codeError}</span>
                </p>
              )}
            </div>

            <button type="submit" disabled={busy === 'verify'} className="w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-60">
              {busy === 'verify' ? <Spinner size={16} /> : 'Vérifier le code'}
            </button>
          </form>

          <div className="mt-3">
            <button
              type="button"
              onClick={resendCode}
              disabled={cooldown > 0 || Boolean(busy)}
              className="flex min-h-[44px] w-full items-center justify-center gap-1.5 rounded-[5px] px-2 font-DM-Sans text-xs font-semibold text-djassa-black/70 transition hover:text-djassa-red disabled:opacity-60"
            >
              {busy === 'resend' ? <Spinner size={16} /> : null}
              {cooldown > 0 ? `Renvoyer un code (${cooldown} s)` : 'Renvoyer un code'}
            </button>
            {cooldown > 0 && (
              <div className="h-1 w-full overflow-hidden rounded-full bg-djassa-cloud" aria-hidden="true">
                <div
                  className="h-full rounded-full bg-[#780000] transition-[width] duration-1000 ease-linear"
                  style={{ width: `${(cooldown / RESEND_COOLDOWN_SECONDS) * 100}%` }}
                />
              </div>
            )}
          </div>
        </>
      )}

      {/* (c) Nouveau mot de passe */}
      {step === 'password' && (
        <form onSubmit={resetPassword} className="mt-5 space-y-3" noValidate>
          <div>
            <label htmlFor="reset-password" className="label">Nouveau mot de passe</label>
            <div className="relative">
              <LockKeyhole size={24} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/70" aria-hidden="true" />
              <input
                id="reset-password"
                type={showPwd ? 'text' : 'password'}
                required
                minLength={8}
                autoFocus
                autoComplete="new-password"
                className="input-auth !pl-10 !pr-10"
                placeholder="8 caractères minimum"
                value={password}
                onChange={(e) => { setPassword(e.target.value); if (passwordError) setPasswordError(''); }}
                aria-invalid={Boolean(passwordError)}
                aria-describedby={passwordError ? 'reset-password-error' : 'reset-password-aide'}
              />
              <button
                type="button"
                onClick={() => setShowPwd((v) => !v)}
                className="absolute right-1 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center text-djassa-black/70 transition hover:text-djassa-black"
                aria-label={showPwd ? 'Masquer les mots de passe' : 'Afficher les mots de passe'}
                aria-pressed={showPwd}
              >
                {showPwd ? <EyeOff size={24} /> : <Eye size={24} />}
              </button>
            </div>
          </div>

          <div>
            <label htmlFor="reset-confirmation" className="label">Confirmation</label>
            <div className="relative">
              <LockKeyhole size={24} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-djassa-black/70" aria-hidden="true" />
              <input
                id="reset-confirmation"
                type={showPwd ? 'text' : 'password'}
                required
                minLength={8}
                autoComplete="new-password"
                className="input-auth !pl-10"
                placeholder="Répétez le mot de passe"
                value={confirmation}
                onChange={(e) => { setConfirmation(e.target.value); if (passwordError) setPasswordError(''); }}
                aria-invalid={Boolean(passwordError)}
              />
            </div>
            {confirmation && (
              <p className="mt-1.5 flex items-center gap-1.5 font-DM-Sans text-xs text-djassa-black/70" aria-live="polite">
                {matches
                  ? <><CheckCircle2 size={16} className="shrink-0 text-djassa-red" aria-hidden="true" /> Les mots de passe correspondent</>
                  : <><AlertTriangle size={16} className="shrink-0 text-djassa-red" aria-hidden="true" /> Les mots de passe ne correspondent pas encore</>}
              </p>
            )}
          </div>

          <p id="reset-password-aide" className="font-DM-Sans text-xs text-djassa-black/60">8 caractères minimum. Évitez les mots de passe déjà utilisés ailleurs.</p>

          {passwordError && (
            <p id="reset-password-error" role="alert" className="flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 font-DM-Sans text-xs font-semibold text-djassa-black">
              <AlertTriangle size={16} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
              <span>{passwordError}</span>
            </p>
          )}

          <button type="submit" disabled={busy === 'reset'} className="mt-2 w-full rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-60">
            {busy === 'reset' ? <Spinner size={16} /> : 'Réinitialiser le mot de passe'}
          </button>

          {passwordError && (
            <button type="button" onClick={() => setStep('code')} className="flex min-h-[44px] w-full items-center justify-center gap-1.5 px-2 font-DM-Sans text-xs font-semibold text-djassa-black/70 transition hover:text-djassa-red">
              <ArrowLeft size={16} aria-hidden="true" /> Revenir à la saisie du code
            </button>
          )}
        </form>
      )}

      {/* Succès */}
      {step === 'done' && (
        <div className="mt-6 space-y-3">
          <p role="status" aria-live="polite" className="flex items-start gap-2 rounded-[5px] bg-djassa-cloud px-3 py-3 font-DM-Sans text-sm leading-relaxed text-djassa-black">
            <CheckCircle2 size={20} className="mt-0.5 shrink-0 text-djassa-red" aria-hidden="true" />
            <span>{serverMessage || 'Mot de passe réinitialisé.'} Vous pouvez maintenant vous connecter avec votre nouveau mot de passe.</span>
          </p>
          <Link to="/login" className="flex min-h-[44px] w-full items-center justify-center rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] py-3 font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98]">
            Se connecter
          </Link>
        </div>
      )}

      <p className="mt-6 text-center font-DM-Sans text-xs text-djassa-black/70">
        Vous vous en souvenez ?{' '}
        <Link to="/login" className="font-spacegrotesk font-extrabold text-djassa-red hover:underline">Se connecter</Link>
      </p>
    </AuthLayout>
  );
}
