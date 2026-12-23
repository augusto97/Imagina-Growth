import { ShieldCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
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
    if (blockedByError(status)) return where === 'profile' ? <p className="igr:text-support igr:text-destructive">{errorMessage(status.error, t)}</p> : null;
    if (view === 'hide') return null;

    const state = status.data.state;
    const body = (
        <>
            <p className="igr:text-muted-foreground">
                {view === 'ask'
                    ? t(where === 'profile' ? 'contacts.optin.help' : 'contacts.optin.helpShort')
                    : t(`contacts.optin.state.${state}`, { when: status.data.asked_at ? formatRelative(status.data.asked_at, workspace.locale) : '' })}
            </p>
            {view === 'ask' ? (
                <Button
                    size={where === 'profile' ? 'md' : 'sm'}
                    variant={where === 'profile' ? 'default' : 'outline'}
                    className={where === 'profile' ? 'igr:mt-4' : 'igr:mt-2.5 igr:pointer-coarse:h-10'}
                    loading={ask.isPending}
                    onClick={() =>
                        ask.mutate(undefined, {
                            onSuccess: () => toast.success(t('contacts.optin.sent')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    <ShieldCheck aria-hidden />
                    {t('contacts.optin.ask')}
                </Button>
            ) : null}
        </>
    );
    // En el perfil va dentro de un diálogo que ya lleva este título; en el chat es un apartado más del panel.
    return where === 'profile' ? <div>{body}</div> : <SideSection title={t('contacts.optin.title')}>{body}</SideSection>;
}
