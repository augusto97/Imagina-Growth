import { RefreshCw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { RecoverButton } from '@/features/channels/OtherAssistant';
import { useConnectSheets } from '@/features/sheets/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { alertBody, alertTitle, isUrgent, needsReview, reconnectAction } from './alerts';
import { type ConnectionAlert, useConnectionAlerts, useStartConnection } from './api';
import { AskWho } from './AskWho';

/**
 * Aviso de conexiones por vencer (7 días o menos), vencidas o inválidas y de números que Meta desconectó, con
 * «Reconectar», arriba de Conexiones. También la clave de IA del negocio que dejó de servir (0.77.0). Si hay varios, van en
 * uno solo con su lista (0.84.0). En el Inicio salen junto a los demás avisos, con el mismo botón (`home/Notices.tsx`).
 */
export function ConnectionAlertsNotice({ className }: { className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const alerts = useConnectionAlerts(workspace.id);
    const items = [...(alerts.data?.data ?? [])].sort((a, b) => Number(isUrgent(b)) - Number(isUrgent(a)));
    const first = items[0];
    if (first === undefined) return null;
    const tone = isUrgent(first) ? 'danger' : 'warning';
    const title = (alert: ConnectionAlert) => alertTitle(t, alert, workspace.locale, workspace.timezone);
    if (items.length === 1) {
        return (
            <Callout tone={tone} title={title(first)} action={<AlertAction alert={first} />} {...(className ? { className } : {})}>
                {alertBody(t, first)}
            </Callout>
        );
    }
    return (
        <Callout tone={tone} title={t('connections.alerts.several', { count: items.length })} {...(className ? { className } : {})}>
            <ul className="igr:mt-1.5 igr:divide-y igr:divide-border/70">
                {items.map((alert) => (
                    <li key={alert.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:py-2.5 igr:last:pb-0">
                        <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                            <p className="igr:font-medium igr:text-foreground">{title(alert)}</p>
                            <p>{alertBody(t, alert)}</p>
                        </div>
                        <AlertAction alert={alert} />
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

/** Cómo se arregla: volver a conectar, ir a donde se revisa o, si no administra, a quién pedírselo. */
export function AlertAction({ alert }: { alert: ConnectionAlert }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const start = useStartConnection(workspace.id);
    const sheets = useConnectSheets(workspace.id);
    const action = reconnectAction(alert);
    if (!canManage) {
        return (
            <p className="igr:max-w-72 igr:text-caption igr:text-muted-foreground">
                <AskWho what={alert.kind === 'ai' ? 'ai' : needsReview(alert) ? 'review' : 'again'} />
            </p>
        );
    }
    // Otro asistente contesta el número (0.87.0): los pasos se abren aquí mismo.
    if (alert.state === 'other_assistant') return <RecoverButton />;
    const label =
        alert.kind === 'ai' ? (
            t('connections.alerts.goAi')
        ) : needsReview(alert) ? (
            t('connections.alerts.fix')
        ) : (
            <>
                <RefreshCw aria-hidden />
                {t('connections.alerts.reconnect')}
            </>
        );
    if (action.kind === 'link') {
        return (
            <Button asChild size="sm" variant="outline">
                <Link to={`/w/${workspace.id}/${action.path}`}>{label}</Link>
            </Button>
        );
    }
    const onError = (e: Error) => toast.error(t('connections.toast.startError'), isApiError(e) ? e.message : undefined);
    const connect = () => (action.kind === 'sheets' ? sheets.mutate(undefined, { onError }) : start.mutate({ provider: action.provider, returnTo: 'conexiones' }, { onError }));
    return (
        <Button size="sm" variant="outline" loading={start.isPending || sheets.isPending} onClick={connect}>
            {label}
        </Button>
    );
}
