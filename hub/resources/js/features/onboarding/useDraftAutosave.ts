import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useRef, useState } from 'react';
import { onboardingKeys, saveAgentDraft } from './api';
import type { AgentStepDraft } from './types';

/*
 * «Tu avance se guarda solo» (0.81.0): guarda el borrador de «Tu agente aprende» al dejar de escribir, al cambiar de
 * paso o salir del asistente (al desmontarse) y al cerrar o esconder la pestaña. Los guardados van uno tras otro, para
 * que uno viejo no llegue después del nuevo.
 */

const WAIT_MS = 800;

export type DraftStatus = 'idle' | 'saved' | 'error';

export function useDraftAutosave(ws: string, draft: AgentStepDraft, ready: boolean) {
    const qc = useQueryClient();
    const [status, setStatus] = useState<DraftStatus>('idle');
    const [touches, setTouches] = useState(0);
    const latest = useRef(draft);
    const dirty = useRef(false);
    const queue = useRef<Promise<void>>(Promise.resolve());
    useEffect(() => {
        latest.current = draft;
    });

    const flush = useCallback(() => {
        if (!dirty.current) return;
        dirty.current = false;
        const body = latest.current;
        // Al volver a este paso se ve lo escrito aunque el guardado siga en camino.
        qc.setQueryData(onboardingKeys.draft(ws), body);
        queue.current = queue.current.then(() =>
            saveAgentDraft(ws, body).then(
                () => setStatus('saved'),
                () => {
                    dirty.current = true;
                    setStatus('error');
                },
            ),
        );
    }, [qc, ws]);

    // Mientras no se sepa qué había en el borrador no se guarda: lo pisaría.
    useEffect(() => {
        if (!ready || touches === 0) return;
        const id = window.setTimeout(flush, WAIT_MS);
        return () => window.clearTimeout(id);
    }, [flush, ready, touches]);

    useEffect(() => {
        const leave = () => {
            if (ready && document.visibilityState === 'hidden') flush();
        };
        document.addEventListener('visibilitychange', leave);
        return () => document.removeEventListener('visibilitychange', leave);
    }, [flush, ready]);

    const canFlush = useRef(ready);
    useEffect(() => {
        canFlush.current = ready;
    }, [ready]);
    useEffect(
        () => () => {
            if (canFlush.current) flush();
        },
        [flush],
    );

    /** La persona cambió algo. */
    const touch = useCallback(() => {
        dirty.current = true;
        setTouches((n) => n + 1);
    }, []);
    /** Antes de «Guardar y seguir»: espera lo que va en camino y no guarda más borradores (si falla, `touch` los retoma). */
    const settle = useCallback(async () => {
        dirty.current = false;
        await queue.current;
        dirty.current = false;
    }, []);

    return { status, touch, settle };
}
