import { lazy, Suspense } from 'react';
import { useLocation } from 'react-router';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useAvailabilityHeartbeat, useAvailable } from './available';
import { leavesInbox } from './calls/calls';
import { InboxAlertsHost } from './InboxAlertsHost';
import { usePushKeeper } from './usePush';

const CallsElsewhere = lazy(() => import('./calls/CallsElsewhere'));

/**
 * Lo de la bandeja que sigue en toda la app (`guards.tsx`), para quien atiende chats: los avisos (`InboxAlertsHost`), que los de la
 * app cerrada sigan llegando a este navegador (`usePushKeeper`), estar «Disponible» y las llamadas que suenan fuera de la Bandeja
 * (0.78.0).
 */
export function InboxHost() {
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    const available = useAvailable(workspace.id);
    const canCall = useCan('answerCalls') && workspace.calls?.enabled === true;
    useAvailabilityHeartbeat(workspace.id);
    usePushKeeper();
    return (
        <>
            <InboxAlertsHost />
            {available && canCall && leavesInbox(workspace.id, pathname) ? (
                <Suspense fallback={null}>
                    <CallsElsewhere />
                </Suspense>
            ) : null}
        </>
    );
}
