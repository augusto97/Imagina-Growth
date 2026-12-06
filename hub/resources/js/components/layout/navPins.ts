import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo } from 'react';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';
import { api } from '@/lib/api';
import { freshTools } from './nav';

/*
 * «Fijar en el menú» y el punto de «nuevo» de las herramientas de Estrategias (0.15.0, docs/diseno/enfoque-v3.md §3).
 * Lo fijado es por persona y por espacio de trabajo (`PUT nav-pins`, viene en `workspace.nav_pins` de /api/me); lo
 * visto, por navegador (localStorage): solo sirve para no repetir el punto.
 */

/** Lo fijado con la herramienta agregada o quitada (sin repetir, en el orden en que se fijó). */
export function togglePin(pins: readonly string[], key: string): string[] {
    return pins.includes(key) ? pins.filter((k) => k !== key) : [...pins, key];
}

function withPins(me: Me | null | undefined, ws: string, pins: string[]): Me | null | undefined {
    if (!me) {
        return me;
    }
    return {
        ...me,
        workspaces: me.workspaces.map((w) => (w.id === ws ? { ...w, nav_pins: pins } : w)),
    };
}

/** Fija o quita una herramienta del menú. El menú cambia en el momento y vuelve atrás si el servidor no lo guarda. */
export function useNavPin(ws: string, current: readonly string[]) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (key: string) => api.put<{ pins: string[] }>(`/api/w/${encodeURIComponent(ws)}/nav-pins`, { pins: togglePin(current, key) }),
        onMutate: async (key: string) => {
            await qc.cancelQueries({ queryKey: keys.me });
            const before = qc.getQueryData<Me | null>(keys.me);
            qc.setQueryData<Me | null | undefined>(keys.me, (me) => withPins(me, ws, togglePin(current, key)));
            return { before };
        },
        onError: (_error, _key, context) => {
            if (context?.before !== undefined) {
                qc.setQueryData(keys.me, context.before);
            }
        },
        onSuccess: (data) => {
            qc.setQueryData<Me | null | undefined>(keys.me, (me) => withPins(me, ws, data.pins));
        },
    });
}

const storageKey = (ws: string) => `igr:nav-seen:${ws}`;

function readSeen(ws: string): string[] | null {
    try {
        const raw = window.localStorage.getItem(storageKey(ws));
        const parsed: unknown = raw === null ? null : JSON.parse(raw);
        return Array.isArray(parsed) ? parsed.filter((k): k is string => typeof k === 'string') : null;
    } catch {
        return null;
    }
}

/**
 * Las herramientas que acaban de aparecer en el menú (al activar una estrategia, por ejemplo) y todavía no se abrieron
 * en este navegador. Abrirla quita el punto.
 */
export function useFreshTools(ws: string, shown: readonly string[], visiting: string | null): ReadonlySet<string> {
    // Lo visto vive en el navegador (por espacio de trabajo) y se lee al calcular: volver a calcular con lo ya guardado da
    // lo mismo, así no hace falta estado propio y la barra lateral y la subnavegación de arriba coinciden.
    const shownKey = shown.join(',');
    const result = useMemo(() => freshTools(shownKey === '' ? [] : shownKey.split(','), readSeen(ws), visiting), [ws, shownKey, visiting]);
    const nextKey = result.seen.join(',');
    useEffect(() => {
        try {
            window.localStorage.setItem(storageKey(ws), JSON.stringify(nextKey === '' ? [] : nextKey.split(',')));
        } catch {
            // Sin almacenamiento (modo privado): el punto sale mientras dure la pestaña.
        }
    }, [ws, nextKey]);
    const freshKey = result.fresh.join(',');
    return useMemo(() => new Set(freshKey === '' ? [] : freshKey.split(',')), [freshKey]);
}
