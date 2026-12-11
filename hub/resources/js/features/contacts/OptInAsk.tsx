import { ShieldCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { type OptInSource, optInView, useAskOptIn, useOptInStatus } from './optin';

/**
 * «Pedir permiso de promociones» (K12): explica qué se le manda (una pregunta con «Sí, quiero» y «No, gracias») y el
 * botón; si no se puede, el motivo en palabras. Lo usan el perfil (en un diálogo) y el panel del chat en la bandeja.
 */
export function OptInAsk({ source, where }: { source: OptInSource; where: 'profile' | 'inbox' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const status = useOptInStatus(workspace.id, source);
    const ask = useAskOptIn(workspace.id, source);
    const view = optInView(status.data?.state, where);

    if (status.isPending) return where === 'profile' ? <Skeleton className="igr:h-16" /> : null;
    if (status.isError) return where === 'profile' ? <p className="igr:text-support igr:text-destructive">{errorMessage(status.error, t)}</p> : null;
    if (view === 'hide') return null;

    const state = status.data.state;
    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:border igr:p-3">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                <ShieldCheck className="igr:size-4 igr:text-primary" aria-hidden />
                {t('contacts.optin.title')}
            </p>
            <p className="igr:text-muted-foreground">
                {view === 'ask'
                    ? t('contacts.optin.help')
                    : t(`contacts.optin.state.${state}`, { when: status.data.asked_at ? formatRelative(status.data.asked_at, workspace.locale) : '' })}
            </p>
            {view === 'ask' ? (
                <Button
                    size="sm"
                    loading={ask.isPending}
                    onClick={() =>
                        ask.mutate(undefined, {
                            onSuccess: () => toast.success(t('contacts.optin.sent')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    {t('contacts.optin.ask')}
                </Button>
            ) : null}
        </div>
    );
}
