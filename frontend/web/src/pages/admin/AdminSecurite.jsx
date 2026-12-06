import { useRef, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { AlertTriangle, ChevronLeft, ChevronRight, KeyRound, ShieldCheck } from 'lucide-react';
import { api } from '../../lib/api';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { ConfirmModal, EmptyState, Modal } from '../../components/ui';
import { PageHead, Panel, TinyBadge } from '../pro/ui';

function mfaErrorMessage(err, fallback) {
  const payload = err?.response?.data;
  if (payload?.errors) return Object.values(payload.errors).flat().join(' · ');
  return payload?.message ?? fallback;
}

function formatDateTime(value) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '—';
  return new Intl.DateTimeFormat('fr-FR', { dateStyle: 'medium', timeStyle: 'short' }).format(d);
}

export default function AdminSecurite() {
  const navigate = useNavigate();
  const toast = useToast();
  const { logout } = useAuth();
  const [page, setPage] = useState(1);
  const [disableOpen, setDisableOpen] = useState(false);
  const [disableMode, setDisableMode] = useState('code');
  const [disableCode, setDisableCode] = useState('');
  const [disableError, setDisableError] = useState('');
  const [confirmDisable, setConfirmDisable] = useState(false);
  const disableCodeRef = useRef(null);

  const { data: mfaData, isLoading: mfaLoading, isError: mfaIsError, error: mfaError, refetch: refetchMfa } = useQuery({
    queryKey: ['admin', 'mfa-status'],
    queryFn: async () => (await api.get('/admin/mfa/status')).data,
    staleTime: 30_000,
  });
  const mfaEnrolled = Boolean(mfaData?.enrolled);

  const disableMutation = useMutation({
    mutationFn: (payload) => api.post('/admin/mfa/enrollments/disable', payload),
    onSuccess: async () => {
      toast.success('MFA désactivée — toutes les sessions ont été révoquées.');
      setConfirmDisable(false);
      setDisableOpen(false);
      await logout();
      navigate('/login', { replace: true });
    },
    onError: (err) => {
      setDisableError(mfaErrorMessage(err, 'Désactivation impossible.'));
      setConfirmDisable(false);
    },
  });

  const openDisable = () => {
    setDisableMode('code');
    setDisableCode('');
    setDisableError('');
    setDisableOpen(true);
    requestAnimationFrame(() => disableCodeRef.current?.focus());
  };

  const submitDisableCode = () => {
    const value = disableCode.trim();
    if (disableMode === 'code' && !/^\d{6}$/.test(value)) {
      setDisableError('Saisissez le code à 6 chiffres de votre application.');
      disableCodeRef.current?.focus();
      return;
    }
    if (disableMode === 'recovery' && !value) {
      setDisableError('Saisissez un code de récupération.');
      disableCodeRef.current?.focus();
      return;
    }
    setDisableError('');
    setConfirmDisable(true);
  };
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['admin', 'escrow', 'webhooks', page],
    queryFn: async () => (await api.get('/escrow/admin/webhooks', { params: { page } })).data,
    staleTime: 30_000,
  });

  const body = data ?? {};
  const events = Array.isArray(body.data) ? body.data : [];
  const meta = body.meta ?? {};
  const currentPage = Number(meta.current_page ?? page);
  const lastPage = Number(meta.last_page ?? 1);
  const total = Number(meta.total ?? events.length);

  return (
    <div className="space-y-5">
      <PageHead eyebrow="Administration" title="Sécurité & Webhooks" subtitle="Journal d'idempotence des webhooks GeniusPay (service escrow)." />

      <Panel title="Double authentification (MFA)" subtitle="Protection des comptes administrateurs">
        {mfaLoading ? (
          <div className="flex items-center gap-3 py-2" aria-busy="true">
            <span className="sr-only">Chargement du statut MFA…</span>
            <div className="skeleton h-11 w-11 shrink-0 rounded-[5px]" />
            <div className="flex-1 space-y-2">
              <div className="skeleton h-3 w-2/5" />
              <div className="skeleton h-3 w-3/5" />
            </div>
          </div>
        ) : mfaIsError ? (
          <div className="space-y-3 py-2">
            <p role="alert" className="flex items-center gap-1.5 text-xs font-semibold text-djassa-black">
              <AlertTriangle size={16} aria-hidden="true" className="shrink-0 text-djassa-red" />
              {mfaErrorMessage(mfaError, 'Impossible de lire le statut MFA.')}
            </p>
            <button type="button" className="btn-outline btn-sm" onClick={() => refetchMfa()}>Réessayer</button>
          </div>
        ) : (
          <div className="flex flex-wrap items-center justify-between gap-3">
            <span className="flex min-w-0 flex-wrap items-center gap-2">
              <KeyRound size={20} aria-hidden="true" className="shrink-0 text-djassa-red" />
              {mfaEnrolled ? (
                <TinyBadge tone="green">MFA active</TinyBadge>
              ) : (
                <TinyBadge tone="gray">MFA non active</TinyBadge>
              )}
              <span className="text-xs text-djassa-black/60">
                {mfaEnrolled
                  ? 'Un code temporaire ou un code de récupération est exigé à chaque connexion admin.'
                  : 'L’enrôlement sera demandé à la prochaine connexion administrateur.'}
              </span>
            </span>
            {mfaEnrolled && (
              <button type="button" className="btn-outline btn-sm" onClick={openDisable}>
                Désactiver la MFA
              </button>
            )}
          </div>
        )}
      </Panel>

      <Panel title="Webhooks" subtitle={`${total} événement(s) journalisé(s)`}>
        {isLoading ? (
          <div className="space-y-3 py-4" aria-busy="true">
            <span className="sr-only">Chargement du journal des webhooks…</span>
            {[0, 1, 2, 3].map((i) => (
              <div key={i} className="flex items-center gap-3">
                <div className="skeleton h-11 w-11 shrink-0 rounded-[5px]" />
                <div className="flex-1 space-y-2">
                  <div className="skeleton h-3 w-2/5" />
                  <div className="skeleton h-3 w-3/5" />
                </div>
              </div>
            ))}
          </div>
        ) : isError ? (
          <EmptyState
            icon={ShieldCheck}
            title="Impossible de charger le journal des webhooks"
            hint="Le serveur est injoignable ou la requête a échoué. Réessayez dans un instant."
            action={<button type="button" className="btn-red btn-sm" onClick={() => refetch()}>Réessayer</button>}
          />
        ) : events.length === 0 ? (
          <EmptyState
            icon={ShieldCheck}
            title="Aucun événement pour le moment"
            hint="Aucun webhook n'a encore été journalisé par le service escrow."
          />
        ) : (
          <>
            <ul className="space-y-2">
              {events.map((e) => (
                <li key={e.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-[5px] bg-djassa-cloud px-3 py-2 text-xs">
                  <span className="min-w-0">
                    <span className="block font-semibold [overflow-wrap:anywhere]">{e.reference ?? '—'}</span>
                    <span className="block text-djassa-black/60 [overflow-wrap:anywhere]">Événement {e.event_id ?? '—'}</span>
                  </span>
                  <span className="font-DM-Sans text-djassa-black/60">
                    {e.fournisseur ?? '—'} · {e.traite_le ? `Traité le ${formatDateTime(e.traite_le)}` : 'Non traité'} · Reçu le {formatDateTime(e.created_at)}
                  </span>
                </li>
              ))}
            </ul>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <button
                type="button"
                className="btn-outline btn-sm inline-flex items-center gap-1"
                disabled={currentPage <= 1 || isFetching}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
              >
                <ChevronLeft size={16} /> Précédent
              </button>
              <span className="text-xs text-djassa-black/60" aria-live="polite">
                Page {currentPage} sur {lastPage} · {total} événement(s)
              </span>
              <button
                type="button"
                className="btn-outline btn-sm inline-flex items-center gap-1"
                disabled={currentPage >= lastPage || isFetching}
                onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
              >
                Suivant <ChevronRight size={16} />
              </button>
            </div>
          </>
        )}
      </Panel>
      <Panel title="Logs de sécurité" subtitle="Audit">
        <p className="text-xs text-djassa-black/50">
          Les logs applicatifs sont disponibles dans storage/logs/laravel.log de chaque microservice.
        </p>
      </Panel>

      <Modal
        open={disableOpen}
        onClose={() => setDisableOpen(false)}
        title="Désactiver la MFA"
        footer={(
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button
              type="button"
              onClick={() => setDisableOpen(false)}
              className="min-h-[2.875rem] rounded-[5px] bg-djassa-cloud px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-djassa-black transition active:scale-[0.98]"
            >
              Annuler
            </button>
            <button
              type="button"
              onClick={submitDisableCode}
              className="min-h-[2.875rem] rounded-[5px] bg-djassa-red px-4 py-2.5 font-spacegrotesk text-[0.9375rem] font-extrabold text-white transition active:scale-[0.98]"
            >
              Continuer
            </button>
          </div>
        )}
      >
        <div className="space-y-3">
          <p className="text-sm leading-relaxed text-djassa-black/75">
            Confirmez avec un facteur courant (code de l’application ou code de récupération). La désactivation
            révoque immédiatement le secret, les codes de récupération et toutes les sessions — y compris la vôtre :
            vous devrez vous reconnecter.
          </p>
          {disableError && (
            <p role="alert" className="flex items-start gap-1.5 rounded-[5px] bg-djassa-cloud px-3 py-2 text-xs font-semibold text-djassa-black">
              <AlertTriangle size={16} aria-hidden="true" className="mt-0.5 shrink-0 text-djassa-red" />
              <span>{disableError}</span>
            </p>
          )}
          <div>
            <label htmlFor="mfa-disable-code" className="label">
              {disableMode === 'code' ? 'Code à 6 chiffres' : 'Code de récupération'}
            </label>
            <input
              id="mfa-disable-code"
              ref={disableCodeRef}
              className="input text-center"
              type="text"
              inputMode={disableMode === 'code' ? 'numeric' : 'text'}
              autoComplete="one-time-code"
              value={disableCode}
              onChange={(e) => {
                const v = e.target.value;
                setDisableCode(disableMode === 'code' ? v.replace(/\D/g, '').slice(0, 6) : v.slice(0, 64));
                if (disableError) setDisableError('');
              }}
              placeholder={disableMode === 'code' ? '123456' : 'Code de récupération'}
              aria-invalid={Boolean(disableError)}
            />
          </div>
          <button
            type="button"
            className="flex min-h-[44px] w-full items-center justify-center px-2 text-xs font-semibold text-djassa-black/70 hover:text-djassa-red"
            onClick={() => { setDisableMode(disableMode === 'code' ? 'recovery' : 'code'); setDisableCode(''); setDisableError(''); disableCodeRef.current?.focus(); }}
          >
            {disableMode === 'code' ? 'Utiliser un code de récupération à la place' : 'Utiliser le code de l’application à la place'}
          </button>
        </div>
      </Modal>

      <ConfirmModal
        open={confirmDisable}
        title="Désactiver la MFA ?"
        message="Toutes les sessions de l’administration seront révoquées immédiatement, y compris la vôtre. Vous devrez vous reconnecter — et réenrôler la MFA à la prochaine connexion."
        confirmLabel="Désactiver et se déconnecter"
        cancelLabel="Annuler"
        tone="danger"
        loading={disableMutation.isPending}
        onConfirm={() => {
          const value = disableCode.trim();
          disableMutation.mutate(disableMode === 'code' ? { code: value } : { recovery_code: value });
        }}
        onCancel={() => setConfirmDisable(false)}
      />
    </div>
  );
}
