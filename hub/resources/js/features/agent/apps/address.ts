import { useEffect } from 'react';
import { useSearchParams } from 'react-router';
import type { AgentAction } from '../actions';
import { appOf } from './apps';

/*
 * Qué app está abierta va en la dirección (`?app=`): los avisos y la vuelta de entrar con la cuenta abren la suya, y cualquier pantalla del
 * estudio abre «Conectar otra app» con `connect()` sin conocer lo de adentro.
 */

/** `?app=nueva`: conectar otra. */
export const NEW_APP = 'nueva';

export function useAppAddress() {
    const [params, setParams] = useSearchParams();
    const go = (app: string | null, replace = false) =>
        setParams(
            (now) => {
                const next = new URLSearchParams(now);
                if (app === null) next.delete('app');
                else next.set('app', app);
                return next;
            },
            { replace },
        );
    return {
        /** `NEW_APP`, el id de una (`apg_…`) o null. */
        opened: params.get('app'),
        connect: () => go(NEW_APP),
        open: (id: string) => go(id),
        /** Pasa a otra sin dejar en «Atrás» la que ya se terminó. */
        turnInto: (id: string) => go(id, true),
        close: () => go(null, true),
    };
}

/** `?accion=` de una que salió de una app (el aviso de que está fallando) abre esa app: ahí se ve y se cambia. */
export function useAppOfAction(actions: readonly AgentAction[] | undefined): void {
    const [params, setParams] = useSearchParams();
    const linked = params.get('accion');
    const found = linked === null ? undefined : actions?.find((a) => a.id === linked);
    const app = found === undefined ? null : appOf(found);
    useEffect(() => {
        if (app === null) return;
        setParams(
            (now) => {
                const next = new URLSearchParams(now);
                next.delete('accion');
                next.set('app', app);
                return next;
            },
            { replace: true },
        );
    }, [app, setParams]);
}
