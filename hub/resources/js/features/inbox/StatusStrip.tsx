import { X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { dismissNotice, noticeDismissed } from './inboxLayout';
import { type MyStatus, useBackDue, useMyStatus, useSetMyStatus, useStatusSure } from './myStatus';
import { useStatusClock } from './statusClock';
import { StatusMark } from './StatusMark';
import { clockText } from './teamStatus';

/** Lo que tocó en el aviso del celular (`public/inbox-sw.js`): «Sí, disponible» o «Aquí estoy», y «15 minutos más». */
const ASKED = { back: 'volver', more: 'mas' };

/**
 * «¿Ya volviste?» (0.88.0, docs/diseno/equipo-en-orden.md §6): a la hora en que dijo que volvía, la app pregunta en cualquier pantalla,
 * arriba y sin tapar nada. Nunca la pone «Disponible» sola: le llegarían chats a quien sigue en la reunión. También si la app la puso en
 * «Ausente» porque dejó de responder. La X la quita hasta el próximo cambio; el botón de su estado sigue en ámbar.
 */
export function StatusStrip() {
    const { workspace } = useWorkspace();
    const mine = useMyStatus(workspace.id);
    const due = useBackDue(mine);
    usePushAnswer(workspace.id, mine);
    if (mine === undefined || !mine.agent || !(due || mine.status === 'absent')) return null;
    return <Question key={mine.version} mine={mine} />;
}

function Question({ mine }: { mine: MyStatus }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useSetMyStatus(workspace.id);
    const key = `igr:inbox:back:${workspace.id}:${mine.version}`;
    const [hidden, setHidden] = useState(() => noticeDismissed(key));
    const status = mine.status;
    if (hidden || status === null) return null;
    return (
        <div
            role="status"
            className="igr-enter igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1.5 igr:border-b igr:border-warning-line igr:bg-warning-soft igr:py-1.5 igr:pr-1.5 igr:pl-3 igr:text-support igr:lg:mb-2 igr:lg:rounded-xl igr:lg:border igr:lg:pl-4"
        >
            <StatusMark status={status} online={false} alert />
            <p className="igr:min-w-0 igr:flex-1 igr:basis-44">
                <span className="igr:font-semibold igr:text-foreground">{t(status === 'absent' ? 'inboxNow.ask.absentTitle' : 'inboxNow.ask.title')}</span>{' '}
                <span className="igr:text-muted-foreground">{status === 'absent' ? t('inboxNow.ask.absentBody') : t('inboxNow.ask.body', { status: t(`inboxNow.status.${status}`) })}</span>
            </p>
            <div className="igr:ml-auto igr:flex igr:items-center igr:gap-1.5">
                <Button size="sm" onClick={() => change.mutate({ status: 'available', seen: mine.version })}>
                    {t(status === 'absent' ? 'inboxNow.ask.here' : 'inboxNow.ask.yes')}
                </Button>
                {status === 'absent' ? null : (
                    <Button size="sm" variant="outline" onClick={() => change.mutate({ status, minutes: 15, seen: mine.version })}>
                        {t('inboxNow.ask.more')}
                    </Button>
                )}
                <Button
                    size="icon"
                    variant="ghost"
                    className="igr:size-8 igr:text-muted-foreground"
                    aria-label={t('inboxNow.ask.close')}
                    title={t('inboxNow.ask.close')}
                    onClick={() => {
                        dismissNotice(key);
                        setHidden(true);
                    }}
                >
                    <X aria-hidden />
                </Button>
            </div>
        </div>
    );
}

/** El aviso del celular abre la app con lo que se tocó, y aquí se hace con la sesión de la persona. */
function usePushAnswer(ws: string, mine: MyStatus | undefined): void {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    const { mutate } = useSetMyStatus(ws);
    const clock = useStatusClock(mine?.offset);
    const asked = params.get('accion');
    // La copia de este aparato puede ser de antes de la pausa: se espera lo que diga el hub.
    const ready = useStatusSure(ws) && mine !== undefined;
    useEffect(() => {
        if (!ready || (asked !== ASKED.back && asked !== ASKED.more)) return;
        setParams(
            (now) => {
                const next = new URLSearchParams(now);
                next.delete('accion');
                return next;
            },
            { replace: true },
        );
        const { agent, status, back_at: until, version } = mine;
        if (!agent) return;
        if (asked === ASKED.back) mutate({ status: 'available' }, { onSuccess: () => toast.success(t('inboxNow.mine.nowAvailable')) });
        // Un aviso viejo no revive una pausa que ya terminó.
        else if (status !== null && status !== 'available' && status !== 'absent' && until !== null) {
            mutate(
                { status, minutes: 15, seen: version },
                { onSuccess: (said) => toast.success(t('inboxNow.mine.back', { status: t(`inboxNow.status.${status}`), when: clockText(said.back_at ?? '', clock) })) },
            );
        }
        // Lo que se tocó se hace una sola vez, con el estado de ese momento.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [asked, ready]);
}
