import { useEffect, useRef, useState } from 'react';
import { usePageReveal } from '../hooks/usePageReveal';
import { Link, useNavigate } from 'react-router-dom';
import GoogleAuthButton from '../components/GoogleAuthButton';
import {
  ArrowLeft, ArrowRight, Check, CheckCircle2, Eye, EyeOff,
  LockKeyhole, Mail, ShieldCheck, Sparkles, UserRound,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { Spinner } from '../components/ui';
import { isValidPhoneCI, toPhoneCI } from '../lib/format';
import { GoogleGlyph } from './Login';

const GOOGLE_CLIENT_ID = import.meta.env.VITE_GOOGLE_CLIENT_ID ?? '';
const STEPS = ['Vos coordonnées', 'Sécurité'];

export default function Register() {
  const { register, loginWithGoogle, loading, isAuthenticated, dashboardPath } = useAuth();
  const toast = useToast();
  const navigate = useNavigate();
  const scope = useRef(null);
  usePageReveal(scope);

  const [form, setForm] = useState({ nom: '', email: '', telephone: '', password: '', password_confirmation: '' });
  const [showPwd, setShowPwd] = useState(false);
  const [step, setStep] = useState(0);

  useEffect(() => {
    if (isAuthenticated) navigate(dashboardPath, { replace: true });
  }, [isAuthenticated, dashboardPath, navigate]);

  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value });
  const pwdOk = form.password.length >= 8 && form.password === form.password_confirmation;
  const coordOk = form.nom.trim().length >= 2 && /\S+@\S+\.\S+/.test(form.email);
  const canNext = step === 0 ? coordOk : pwdOk;

  const next = () => {
    if (!canNext) {
      toast.info(step === 0 ? 'Renseignez un nom et un e-mail valide.' : '8 caractères min. et confirmation identique.');
      return;
    }
    setStep((s) => Math.min(s + 1, STEPS.length - 1));
  };

  const submit = async (e) => {
    e.preventDefault();
    if (step < STEPS.length - 1) { next(); return; }
    if (!coordOk) { toast.info('Renseignez un nom et un e-mail valide.'); setStep(0); return; }
    if (form.password !== form.password_confirmation) {
      toast.error('Les mots de passe ne correspondent pas.');
      return;
    }
    if (form.telephone.trim() && !isValidPhoneCI(form.telephone)) {
      toast.error('Numéro invalide : 10 chiffres après +225, commençant par 0.');
      return;
    }
    try {
      await register({ ...form, telephone: form.telephone.trim() ? toPhoneCI(form.telephone) : form.telephone });
      toast.success('Compte créé ! Choisissez maintenant votre offre.');
      navigate('/choisir-offre', { replace: true });
    } catch (error) {
      const resp = error.response?.data;
      const msg = resp?.errors ? Object.values(resp.errors).flat()[0] : (resp?.message ?? 'Inscription impossible.');
      toast.error(msg);
    }
  };

  const googleSignup = async (credential) => {
    try {
      await loginWithGoogle(credential);
      toast.success('Compte Google connecté — choisissez votre offre.');
      navigate('/choisir-offre', { replace: true });
    } catch (error) {
      toast.error(error.response?.data?.message ?? 'Inscription Google impossible.');
    }
  };

  const googleDev = async () => {
    try {
      await loginWithGoogle('dev.testeur-inscription');
      toast.success('Inscription Google (mode dev) réussie.');
      navigate('/choisir-offre', { replace: true });
    } catch (error) {
      toast.error(error.response?.data?.message ?? 'Inscription Google impossible.');
    }
  };

  return (
    <div ref={scope} data-reveal className="flex min-h-[calc(100vh-3.5rem)] items-center justify-center bg-[#F1F5F9] px-4 py-8 sm:px-6 md:h-dvh md:min-h-0 md:overflow-hidden">
      <div className="grid w-full max-w-6xl overflow-hidden rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-[0_20px_60px_rgba(18,18,18,0.08)] md:h-full md:grid-cols-2 md:grid-rows-1">

        {/* Panneau rouge — illustration panier avec produits flottants */}
        <div className="relative hidden min-h-[380px] flex-col overflow-hidden bg-[#780000] p-5 text-white sm:min-h-[460px] sm:p-8 md:flex md:min-h-0 md:p-9">
          <div className="absolute inset-0 bg-gradient-to-br from-[#780000] via-[#780000] to-[#780000]" aria-hidden="true" />

          <Link to="/" className="absolute right-8 top-8 z-20 inline-flex items-center gap-1.5 rounded-[5px] bg-white/15 px-3 py-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-white transition hover:bg-white/25">
            <ArrowLeft size={16} strokeWidth={2.8} /> Retour à l'accueil
          </Link>

          <div className="relative z-10 pt-8 sm:pt-10 md:pt-12">
            <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-white/15 px-3 py-1 font-spacegrotesk text-xs font-extrabold uppercase tracking-[0.18em] text-white"><Sparkles size={16} /> C2C · Troc · Boutiques Pro</span>
            <h2 className="mt-4 font-spacegrotesk text-3xl font-extrabold leading-[1.1] tracking-tight sm:text-[36px]">
              Ton prochain coup de cœur<br /><span className="text-white/70">t'attend ici.</span>
            </h2>
            <div className="mt-3 h-0.5 w-16 rounded-[5px] bg-white/70" aria-hidden="true" />
            <p className="mt-4 max-w-sm font-DM-Sans text-[12.5px] leading-relaxed text-white/85">
              Des milliers d'annonces en FCFA, des trocs malins et des boutiques vérifiées — le tout dans ta poche.
            </p>
            <div className="mt-5 grid grid-cols-2 gap-2">
              {[{ n: '1 500+', l: 'Annonces' }, { n: '50+', l: 'Boutiques' }].map((s) => (
                <div key={s.l} className="rounded-[5px] bg-white/10 px-3 py-2">
                  <p className="font-spacegrotesk text-lg font-extrabold">{s.n}</p>
                  <p className="font-DM-Sans text-xs uppercase tracking-wide text-white/60">{s.l}</p>
                </div>
              ))}
            </div>
          </div>

          <div className="relative z-10 mt-auto flex min-h-0 flex-1 items-end justify-center pt-2">
            <img src="/images/auth-cart-floating.webp" alt="Panier de shopping Djassa avec produits flottants" className="art-warm h-auto max-h-56 w-auto max-w-[85%] select-none object-contain drop-shadow-[0_20px_40px_rgba(0,0,0,0.3)] sm:max-h-64 md:max-h-full"  loading="lazy" decoding="async" />
          </div>
        </div>

        {/* Formulaire étape par étape */}
        <div className="flex flex-col px-5 py-8 sm:px-10 sm:py-9 md:min-h-0 md:overflow-y-auto md:overscroll-contain md:px-14 lg:px-20">
          <div className="mx-auto my-auto w-full max-w-sm">
            {/* Retour mobile */}
            <Link to="/" className="mb-5 inline-flex items-center gap-1.5 rounded-[5px] bg-djassa-gray/15 px-3 py-1.5 font-spacegrotesk text-xs font-extrabold uppercase tracking-wide text-djassa-black transition hover:bg-djassa-red/10 md:hidden">
              <ArrowLeft size={16} strokeWidth={2.8} /> Retour à l'accueil
            </Link>

            <div className="flex flex-col items-center text-center">
              <img src="/images/logo-mark.svg" alt="" className="h-12 w-12 rounded-[5px] object-contain shadow-[0_8px_20px_rgba(120,0,0,0.35)]" />
              <p className="mt-2.5 font-spacegrotesk text-[15px] font-extrabold tracking-tight text-djassa-black">Djassa <span className="text-[#780000]">Online</span></p>
              <h1 className="mt-4 font-spacegrotesk text-[26px] font-extrabold tracking-tight text-djassa-black">Crée ton compte<span className="text-[#780000]">.</span></h1>
              <p className="mt-1 font-DM-Sans text-xs text-djassa-black/70">2 étapes rapides, puis le choix de votre offre.</p>
            </div>

            {/* Stepper */}
            <ol className="mt-6 flex items-center" aria-label="Étapes d'inscription">
              {STEPS.map((label, i) => (
                <li key={label} className="flex flex-1 items-center last:flex-none" aria-current={i === step ? 'step' : undefined}>
                  <div className="flex flex-col items-center gap-1">
                    <span className={`flex h-7 w-7 items-center justify-center rounded-[5px] font-spacegrotesk text-xs font-extrabold transition ${i < step ? 'bg-emerald-500 text-white' : i === step ? 'bg-[#780000] text-white ring-4 ' : 'bg-djassa-gray/15 text-djassa-black/70'}`}>
                      {i < step ? <Check size={16} strokeWidth={3} /> : i + 1}
                    </span>
                    <span className={`font-DM-Sans text-xs font-semibold ${i === step ? 'text-djassa-black' : 'text-djassa-black/70'}`}>{label}</span>
                  </div>
                  {i < STEPS.length - 1 && <span className={`mx-1.5 h-0.5 flex-1 rounded-[5px] ${i < step ? 'bg-emerald-500' : 'bg-djassa-cloud'}`} />}
                </li>
              ))}
            </ol>

            <form onSubmit={submit} className="mt-6 space-y-3.5">
              {/* Étape 0 — Coordonnées */}
              {step === 0 && (
                <>
                  <div>
                    <label htmlFor="nom" className="label">Nom complet</label>
                    <div className="relative"><UserRound size={16} className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-djassa-black/70" /><input id="nom" required className="input-auth !pl-11" placeholder="Koffi N'Guessan" value={form.nom} onChange={set('nom')} autoComplete="name" /></div>
                  </div>
                  <div>
                    <label htmlFor="email" className="label">Adresse e-mail</label>
                    <div className="relative"><Mail size={16} className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-djassa-black/70" /><input id="email" type="email" required autoComplete="email" className="input-auth !pl-11" placeholder="vous@exemple.ci" value={form.email} onChange={set('email')} /></div>
                  </div>
                  <div>
                    <label htmlFor="telephone" className="label">Téléphone <span className="font-normal normal-case text-djassa-black/70">(Mobile Money)</span></label>
                    <div className="relative"><span className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 font-spacegrotesk text-[13.5px] font-semibold text-djassa-black">+225</span><input id="telephone" type="tel" autoComplete="tel" className="input-auth !pl-[64px]" placeholder="07 00 00 00 00" value={form.telephone} onChange={set('telephone')} /></div>
                  </div>

                  <div className="rounded-[5px] bg-djassa-red/5 p-3 font-DM-Sans text-xs leading-relaxed text-djassa-black/65">
                    <Sparkles size={16} className="mr-1 inline align-[-2px] text-[#780000]" />
                    <strong className="font-spacegrotesk font-extrabold text-djassa-black">Juste après :</strong> choisissez votre offre.
                    <span className="block pt-1">Gratuite pour acheter, troquer et publier des annonces d’occasion, ou Pro pour ouvrir une boutique, vendre du neuf et éditer des factures PDF.</span>
                  </div>

                  <div className="my-3 flex items-center gap-2 font-DM-Sans text-xs text-djassa-black/70"><span className="h-px flex-1 bg-djassa-black/10" /> ou continuer avec <span className="h-px flex-1 bg-djassa-black/10" /></div>
                  {GOOGLE_CLIENT_ID ? (
                    <GoogleAuthButton
                      clientId={GOOGLE_CLIENT_ID}
                      onSuccess={(r) => googleSignup(r.credential)}
                      onError={() => toast.error('Échec Google.')}
                      text="signup_with"
                    />
                  ) : (
                    <button type="button" onClick={googleDev} className="flex min-h-[44px] w-full items-center justify-center gap-2 rounded-[5px] bg-white border-solid border-[0.5px] border-[rgba(18,18,18,0.08)] shadow-card py-2.5 font-spacegrotesk text-xs font-extrabold text-djassa-black transition hover:bg-djassa-cloud">
                      <GoogleGlyph /> S'inscrire avec Google <span className="text-xs font-medium opacity-50">(dev)</span>
                    </button>
                  )}
                </>
              )}

              {/* Étape 1 — Sécurité */}
              {step === 1 && (
                <>
                  <div>
                    <label htmlFor="password" className="label">Mot de passe</label>
                    <div className="relative"><LockKeyhole size={16} className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-djassa-black/70" /><input id="password" type={showPwd ? 'text' : 'password'} required minLength={8} autoComplete="new-password" className="input-auth !pl-11" placeholder="8 caractères min." value={form.password} onChange={set('password')} /></div>
                  </div>
                  <div>
                    <label htmlFor="password_confirmation" className="label">Confirmation</label>
                    <div className="relative"><input id="password_confirmation" type={showPwd ? 'text' : 'password'} required minLength={8} autoComplete="new-password" className={`input !pr-12 ${form.password_confirmation && !pwdOk ? '' : ''}`} placeholder="Répétez le mot de passe" value={form.password_confirmation} onChange={set('password_confirmation')} /><button type="button" className="absolute right-1 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-[5px] text-djassa-black/70 transition hover:bg-djassa-cloud" onClick={() => setShowPwd((v) => !v)} aria-label={showPwd ? 'Masquer les mots de passe' : 'Afficher les mots de passe'} aria-pressed={showPwd}>{showPwd ? <EyeOff size={20} /> : <Eye size={20} />}</button></div>
                  </div>
                  {form.password && (
                    <p className={`flex items-center gap-1.5 font-DM-Sans text-xs ${pwdOk ? 'text-emerald-600' : 'text-djassa-black/70'}`}>
                      {pwdOk ? <><CheckCircle2 size={16} /> Les mots de passe correspondent</> : '8 caractères min. et confirmation identique'}
                    </p>
                  )}
                  <div className="rounded-[5px] bg-djassa-gray/15 p-3 font-DM-Sans text-xs leading-relaxed text-djassa-black/70">
                    <ShieldCheck size={16} className="mr-1 inline align-[-2px] text-[#780000]" /> Vos données sont protégées. Les paiements sont sécurisés par séquestre et code PIN.
                  </div>
                </>
              )}

              {/* Navigation étapes */}
              <div className="flex items-center gap-2 pt-1">
                {step > 0 && (
                  <button type="button" onClick={() => setStep((s) => s - 1)} className="inline-flex h-11 items-center gap-1.5 rounded-[5px] px-4 font-spacegrotesk text-xs font-extrabold text-djassa-black transition hover:bg-djassa-cloud">
                    <ArrowLeft size={16} /> Retour
                  </button>
                )}
                <button type="submit" disabled={loading} className="inline-flex h-11 flex-1 items-center justify-center gap-2 rounded-[5px] bg-[#780000] border-solid border-[0.5px] border-[rgba(255,255,255,0.12)] font-spacegrotesk text-[12px] font-extrabold uppercase tracking-wide text-white shadow-[0_8px_20px_rgba(120,0,0,0.28)] transition hover:bg-[#780000] active:scale-[0.98] disabled:opacity-50">
                  {loading ? <Spinner size={16} className="" /> : step < STEPS.length - 1 ? <>Étape suivante <ArrowRight size={16} strokeWidth={2.8} /></> : <>Créer mon compte <ArrowRight size={16} strokeWidth={2.8} /></>}
                </button>
              </div>
            </form>

            <p className="mt-5 text-center font-DM-Sans text-[12px] text-djassa-black/70">Déjà inscrit ? <Link to="/login" className="font-spacegrotesk font-extrabold text-[#780000] hover:underline">Se connecter</Link></p>
          </div>
        </div>
      </div>
    </div>
  );
}
