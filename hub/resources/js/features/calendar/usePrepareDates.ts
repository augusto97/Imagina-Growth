import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { usePrepareDateWhatsApp } from './api';
import { dateWhatsAppLine, type OwnDate } from './whatsapp';

/** Con estos seguidos sin salir se detiene: si Meta no los está recibiendo, los demás fallarían igual. */
const STOP_AFTER = 2;

export type SendStep = { step: 'sending' } | { step: 'sent'; ready: boolean } | { step: 'failed'; error: string };

export interface SendOutcome {
    sent: number;
    /** De los enviados, los que Meta aprobó de una vez. */
    ready: number;
    errors: string[];
    /** Se detuvo antes de terminar porque fallaron dos seguidos. */
    stopped: boolean;
    /** Cerraron el diálogo mientras se enviaban. */
    closed: boolean;
}

/** Manda a Meta el WhatsApp de cada fecha, uno por uno y en orden (0.85.0). Al cerrar termina el que va y no sigue con los demás. */
export function usePrepareDates() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const prepare = usePrepareDateWhatsApp(workspace.id);
    const closed = useRef(false);
    const [steps, setSteps] = useState<Record<string, SendStep>>({});
    const [sending, setSending] = useState(false);

    useEffect(() => {
        closed.current = false;
        return () => {
            closed.current = true;
        };
    }, []);

    const send = async (dates: OwnDate[]): Promise<SendOutcome> => {
        const mark = (date: OwnDate, step: SendStep) => setSteps((all) => ({ ...all, [date.whatsapp.template_key]: step }));
        const out: SendOutcome = { sent: 0, ready: 0, errors: [], stopped: false, closed: false };
        let inARow = 0;
        setSending(true);
        // Al reintentar, los que fallaron vuelven a la fila.
        setSteps((all) => Object.fromEntries(Object.entries(all).filter(([key]) => !dates.some((d) => d.whatsapp.template_key === key))));
        for (const date of dates) {
            out.closed = closed.current;
            out.stopped = inARow === STOP_AFTER;
            if (out.closed || out.stopped) break;
            mark(date, { step: 'sending' });
            const error = await prepare.mutateAsync(date.key).then(
                ({ whatsapp }) => {
                    // Meta ya lo había revisado antes y dijo que no: no quedó enviado.
                    if (whatsapp?.status === 'rejected' || whatsapp?.status === 'paused') return dateWhatsAppLine(t, { ...date, whatsapp })?.text ?? t('errors.generic');
                    const ready = whatsapp?.status === 'approved';
                    out.sent += 1;
                    out.ready += Number(ready);
                    mark(date, { step: 'sent', ready });
                    return null;
                },
                (e: unknown) => errorMessage(e, t),
            );
            inARow = error === null ? 0 : inARow + 1;
            if (error !== null) {
                out.errors.push(error);
                mark(date, { step: 'failed', error });
            }
        }
        out.closed = closed.current;
        setSending(false);
        void qc.invalidateQueries({ queryKey: ['ws', workspace.id, 'calendar'] });
        void qc.invalidateQueries({ queryKey: ['ws', workspace.id, 'templates'] });
        return out;
    };

    return { steps, sending, send };
}
