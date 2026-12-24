import { type ComponentProps, type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { MomentDialog } from '@/features/agent/moments/MomentDialog';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { lazyDialog } from '../lazyDialog';
import type { AnswerAllDialog } from './AnswerAllDialog';
import { type Incident, useKnowIncident } from './api';

const LazyAnswerAll = lazyDialog<ComponentProps<typeof AnswerAllDialog>>(() => import('./AnswerAllDialog').then((m) => m.AnswerAllDialog));
const LazyMoment = lazyDialog<ComponentProps<typeof MomentDialog>>(() => import('@/features/agent/moments/MomentDialog').then((m) => m.MomentDialog));

/**
 * Lo que se puede hacer con un problema por el que muchos escriben (0.93.0, docs/diseno/reglas-y-ritmo.md §4): responderles a todos y decirle al
 * agente qué contestar mientras se arregla. Lo mismo en la bandeja y en «Ahora». Ninguno de los dos hace nada sin que se revise antes. `children`: lo
 * que va al lado del primero (en la lista, que es angosta, «Ya lo sé» cabe ahí).
 */
export function IncidentActions({ incident, lead = true, children }: { incident: Incident; lead?: boolean; children?: ReactNode }) {
    const { t } = useTranslation();
    const canUse = useCan('useInbox');
    const [open, setOpen] = useState<'answer' | 'tell' | null>(null);
    if (!canUse) return children;
    const tells = incident.moment !== null || incident.say.agent !== null;
    const close = () => setOpen(null);
    return (
        <>
            {incident.chats > 0 ? (
                <Button size="sm" variant={lead ? 'default' : 'outline'} onClick={() => setOpen('answer')}>
                    {t('inboxIncidents.answer')}
                </Button>
            ) : null}
            {children}
            {tells ? (
                <Button size="sm" variant="outline" onClick={() => setOpen('tell')}>
                    {t(incident.moment !== null ? 'inboxIncidents.change' : 'inboxIncidents.tell')}
                </Button>
            ) : null}
            <LazyAnswerAll open={open === 'answer'} incident={incident} onClose={close} />
            <LazyMoment open={open === 'tell'} moment={incident.moment?.id ?? null} incident={{ id: incident.id, draft: incident.say.agent ?? '' }} onClose={close} />
        </>
    );
}

/** «Ya lo sé»: se le quita de encima a quien lo toca, y se puede deshacer. */
export function useKnown() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const know = useKnowIncident(workspace.id);
    const fail = (e: unknown) => void toast.error(errorMessage(e, t));
    return {
        pending: know.isPending,
        know: (incident: Incident) =>
            know.mutate(
                { id: incident.id, known: true },
                {
                    onSuccess: () => toast.undo(t('inboxIncidents.knownDone'), t('common.undo'), () => know.mutate({ id: incident.id, known: false }, { onError: fail }), t('inboxIncidents.knownHelp')),
                    onError: fail,
                },
            ),
    };
}
