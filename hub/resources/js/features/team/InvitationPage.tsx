import { useQueryClient } from '@tanstack/react-query';
import { Building2, LogOut, MailCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { keys, useInvitation, useMe } from '@/api/queries';
import { AuthLayout } from '@/features/auth/AuthLayout';
import { invitationPath } from '@/features/auth/invitation';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { api, isApiError } from '@/lib/api';
import { dropBrowserPush } from '@/lib/browserPush';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';

export function InvitationPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const { token = '' } = useParams();
    const [params] = useSearchParams();
    const invitation = useInvitation(token);
    const { data: me } = useMe();
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // La prueba del buzón (`v`, solo en el enlace del correo) sigue hasta el registro: la cuenta nace con el correo verificado.
    const self = invitationPath(token, params.get('v'));

    if (invitation.isPending) {
        return (
            <AuthLayout title={t('invitation.title')}>
                <Skeleton className="igr:h-20" />
            </AuthLayout>
        );
    }
    // Solo un «no existe» del servidor es una invitación vencida o usada; un corte de internet no (0.81.0).
    if (blockedByError(invitation) && !(isApiError(invitation.error) && invitation.error.status === 404)) {
        return (
            <AuthLayout title={t('invitation.loadFailed')} description={t('invitation.loadFailedBody')}>
                <Button className="igr:w-full" onClick={() => void invitation.refetch()} loading={invitation.isFetching}>
                    {t('common.retry')}
                </Button>
            </AuthLayout>
        );
    }
    if (blockedByError(invitation)) {
        return (
            <AuthLayout title={t('invitation.invalid')} description={t('invitation.invalidDescription')}>
                <Button asChild variant="outline" className="igr:w-full">
                    <Link to="/">{t('common.goHome')}</Link>
                </Button>
            </AuthLayout>
        );
    }
    const inv = invitation.data;
    const loginPath = `/login?email=${encodeURIComponent(inv.email)}&next=${encodeURIComponent(self)}`;

    const accept = async () => {
        setBusy(true);
        setError(null);
        try {
            const res = await api.post<{ workspace_id: string }>(`/api/invitations/${encodeURIComponent(token)}/accept`);
            await qc.invalidateQueries({ queryKey: keys.me });
            await navigate(`/w/${res.workspace_id}`, { replace: true });
        } catch (e) {
            setError(isApiError(e, 'validation') ? (Object.values(e.fieldErrors)[0] ?? t('errors.generic')) : t('errors.generic'));
        } finally {
            setBusy(false);
        }
    };

    // Con otra cuenta abierta (0.81.0): la cierra y se queda en esta misma página, que ya ofrece entrar o crear la cuenta.
    const switchAccount = async () => {
        setBusy(true);
        setError(null);
        try {
            await dropBrowserPush();
            await api.post('/auth/logout');
            qc.setQueryData(keys.me, null);
            qc.removeQueries({ predicate: (query) => query.queryKey[0] !== keys.me[0] && query.queryKey[0] !== 'invitation' });
        } catch {
            setError(t('errors.generic'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <AuthLayout
            title={t('invitation.title')}
            description={t('invitation.description', { workspace: inv.workspace ?? '', role: t(`roles.${inv.role}`) })}
        >
            <div className="igr:space-y-4 igr:text-support">
                <div className="igr:flex igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted igr:p-3">
                    <MailCheck className="igr:size-4 igr:text-muted-foreground" />
                    <span>
                        {t('invitation.forEmail', { email: inv.email })} · {t('invitation.expires', { date: formatDate(inv.expires_at) })}
                    </span>
                </div>
                {inv.agency ? (
                    <p className="igr:flex igr:items-start igr:gap-2 igr:px-3">
                        <Building2 className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        {t('teamPage.agency.accept')}
                    </p>
                ) : null}
                {me ? (
                    me.user.email.toLowerCase() === inv.email.toLowerCase() ? (
                        <Button className="igr:w-full" onClick={() => void accept()} loading={busy}>
                            {t('invitation.accept')}
                        </Button>
                    ) : (
                        <div className="igr:space-y-3">
                            <p className="igr:rounded-md igr:bg-warning-soft igr:px-3 igr:py-2">{t('invitation.otherAccount', { email: me.user.email, invited: inv.email })}</p>
                            <Button className="igr:w-full" onClick={() => void switchAccount()} loading={busy}>
                                <LogOut />
                                {t('invitation.switchAccount')}
                            </Button>
                        </div>
                    )
                ) : inv.has_account ? (
                    <Button asChild className="igr:w-full">
                        <Link to={loginPath}>{t('invitation.loginToAccept')}</Link>
                    </Button>
                ) : (
                    // Quien nunca ha entrado (0.81.0): crear la cuenta es lo primero, no «Iniciar sesión».
                    <div className="igr:grid igr:gap-2">
                        <p className="igr:text-muted-foreground">{t('invitation.firstTime')}</p>
                        <Button asChild>
                            <Link to={`/registro?email=${encodeURIComponent(inv.email)}&next=${encodeURIComponent(self)}`}>{t('invitation.registerToAccept')}</Link>
                        </Button>
                        <Button asChild variant="ghost">
                            <Link to={loginPath}>{t('invitation.alreadyHaveAccount')}</Link>
                        </Button>
                    </div>
                )}
                {error ? <p role="alert" className="igr:text-destructive">{error}</p> : null}
            </div>
        </AuthLayout>
    );
}
