import { useQueryClient } from '@tanstack/react-query';
import { MailCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { keys, useMe } from '@/api/queries';
import { FullPageSkeleton } from '@/components/layout/guards';
import { Button } from '@/components/ui/button';
import { AuthLayout } from '@/features/auth/AuthLayout';
import { isApiError } from '@/lib/api';
import { confirmEmail } from './api';

/*
 * El enlace del correo nuevo (0.81.0). Pide la sesión de la cuenta (`RequireAuth`): quien recibe por error el enlace de
 * otra persona no se queda con su cuenta. Se confirma con un botón, no al abrir: los antivirus del correo abren enlaces.
 */
export function ConfirmEmailPage() {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const { token = '' } = useParams();
    const { data: me } = useMe();
    const [done, setDone] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    if (!me) {
        return <FullPageSkeleton />;
    }
    const confirm = async () => {
        setBusy(true);
        setError(null);
        try {
            const res = await confirmEmail(token);
            setDone(res.email);
            await qc.invalidateQueries({ queryKey: keys.me });
        } catch (e) {
            setError(isApiError(e) ? (e.fieldErrors.token ?? (e.message !== '' ? e.message : t('errors.generic'))) : t('errors.generic'));
        } finally {
            setBusy(false);
        }
    };
    if (done !== null) {
        return (
            <AuthLayout title={t('account.confirm.doneTitle')} description={t('account.confirm.done', { email: done })}>
                <Button asChild className="igr:w-full">
                    <Link to="/">{t('common.goHome')}</Link>
                </Button>
            </AuthLayout>
        );
    }
    return (
        <AuthLayout title={t('account.confirm.title')} description={t('account.confirm.description', { current: me.user.email })}>
            <div className="igr:space-y-4 igr:text-support">
                {me.user.pending_email ? (
                    <p className="igr:flex igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted igr:p-3">
                        <MailCheck className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        <span className="igr:min-w-0 igr:break-words">{t('account.confirm.newEmail', { email: me.user.pending_email.email })}</span>
                    </p>
                ) : null}
                <Button className="igr:w-full" onClick={() => void confirm()} loading={busy}>
                    {t('account.confirm.submit')}
                </Button>
                {error !== null ? (
                    <div role="alert" className="igr:space-y-2">
                        <p className="igr:text-destructive">{error}</p>
                        <Link to="/cuenta" className="igr:font-medium igr:underline">
                            {t('account.confirm.goAccount')}
                        </Link>
                    </div>
                ) : null}
            </div>
        </AuthLayout>
    );
}
