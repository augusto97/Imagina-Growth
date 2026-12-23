import { CircleAlert, LogIn } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { ChannelAccount } from '@/features/channels/api';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { type Connection, connectionReason, useWhatsAppSignupApi } from './api';
import { runEmbeddedSignup } from './embeddedSignup';
import { WabaPhonesDialog } from './WabaPhonesDialog';

type View =
    | { kind: 'idle' }
    | { kind: 'cancelled' }
    // `problems`: qué explica de esto la guía de WhatsApp (0.81.0).
    | { kind: 'error'; message: string; sessionId: string | null; problems: string[] }
    | { kind: 'choose'; connection: Connection }
    | { kind: 'linked' };

/**
 * «Conectar WhatsApp con un clic» (Embedded Signup de Meta). Sirve también para un número que ya se usa en la app
 * de WhatsApp Business (coexistencia): la persona lo elige dentro de la ventana de Meta y la app sigue funcionando.
 * Si el hub no conectó un número solo (la cuenta tiene varios, o el elegido ya funciona con otra app; 0.69.2), se
 * abre la lista de todos los números de la cuenta para elegir.
 */
export function WhatsAppOneClick({ configured, onConnected }: { configured: boolean; onConnected: (account: ChannelAccount) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const calls = useWhatsAppSignupApi(workspace.id);
    const [view, setView] = useState<View>({ kind: 'idle' });
    const [busy, setBusy] = useState(false);

    const fail = (error: unknown) => {
        const reason = connectionReason(error);
        const message =
            reason === 'state'
                ? t('connections.whatsapp.expired')
                : isApiError(error) && error.message !== ''
                  ? error.message
                  : error instanceof Error && error.message === 'fb-sdk'
                    ? t('connections.whatsapp.sdkBlocked')
                    : t('connections.whatsapp.genericError');
        const problems = reason === 'scopes' ? ['permission'] : reason === 'asset' ? ['portfolio'] : reason === null && !isApiError(error) ? ['window'] : [];
        setView({ kind: 'error', message, sessionId: null, problems });
    };

    const start = async () => {
        setBusy(true);
        setView({ kind: 'idle' });
        try {
            const outcome = await runEmbeddedSignup({
                start: () => calls.start.mutateAsync(),
                complete: (b) => calls.complete.mutateAsync(b),
                abandon: (b) => calls.abandon.mutateAsync(b),
            });
            if (outcome.kind === 'connected') onConnected(outcome.account);
            else if (outcome.kind === 'choose') setView({ kind: 'choose', connection: outcome.connection });
            else if (outcome.kind === 'cancelled') setView(outcome);
            else setView({ kind: 'error', message: outcome.message ?? t('connections.whatsapp.genericError'), sessionId: outcome.sessionId, problems: [] });
        } catch (error) {
            fail(error);
        } finally {
            setBusy(false);
        }
    };

    if (!configured) {
        return <p className="igr:text-caption igr:text-muted-foreground">{t('connections.whatsapp.notConfigured')}</p>;
    }

    return (
        <div className="igr:space-y-2">
            <Button onClick={() => void start()} loading={busy}>
                <LogIn />
                {t('connections.whatsapp.button')}
            </Button>
            <p className="igr:text-caption igr:text-muted-foreground">{t('connections.whatsapp.coexistenceHelp')}</p>
            <p className="igr:text-caption igr:text-muted-foreground">{t('connections.whatsapp.hiddenNumbers')}</p>
            {view.kind === 'cancelled' ? <p className="igr:text-caption igr:text-muted-foreground">{t('connections.whatsapp.cancelled')}</p> : null}
            {view.kind === 'error' ? (
                <>
                    <p role="alert" className="igr:flex igr:items-start igr:gap-1.5 igr:rounded-md igr:bg-destructive-soft igr:p-2 igr:text-caption igr:text-destructive">
                        <CircleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden="true" />
                        <span>
                            {view.message}
                            {view.sessionId ? ` ${t('connections.whatsapp.supportCode', { code: view.sessionId })}` : ''}
                        </span>
                    </p>
                    <GuideHelpButton problem={view.problems} always />
                </>
            ) : null}
            {view.kind === 'linked' ? <p className="igr:text-caption igr:text-muted-foreground">{t('connections.whatsapp.linkedNoNumber')}</p> : null}
            <WabaPhonesDialog
                connection={view.kind === 'choose' ? view.connection : null}
                onClose={() => setView({ kind: 'linked' })}
                onAdded={(account) => {
                    setView({ kind: 'idle' });
                    onConnected(account);
                }}
            />
        </div>
    );
}
