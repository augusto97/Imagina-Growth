import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { Brief, BriefPoint } from './types';

/* «Para hoy» fuera del Inicio y a dónde lleva cada punto (0.89.0). El Inicio trae los suyos en `GET home`. */

export const briefKeys = {
    list: (ws: string) => ['ws', ws, 'brief'] as const,
    /** Lo que se está viendo en la hoja: su propia raíz, para que renovar el Inicio no la cambie debajo de quien la lee. */
    fix: (ws: string, key: string, opening: number, input: object) => ['ws', ws, 'brief-fix', key, opening, input] as const,
};

/** La misma lista del Inicio, sin contar como una visita. */
export function useBrief(ws: string, enabled = true) {
    return useQuery({ queryKey: briefKeys.list(ws), queryFn: ({ signal }) => api.get<Brief>(`${wsPath(ws)}/home/brief`, signal), enabled, staleTime: 5 * 60_000 });
}

/** Ya los vio (en «Pregúntale a la IA»). Si falla, la próxima vez los ve otra vez: no se le dice nada. */
export function markBriefSeen(ws: string, keys: string[]): void {
    if (keys.length > 0) api.post(`${wsPath(ws)}/home/brief/seen`, { keys }).catch(() => undefined);
}

/** El ancla de «Para hoy» en el Inicio: quien llega con ella encuentra la lista abierta, no plegada. */
export const WHOLE_LIST = 'para-hoy';

/** Lo que abre el arreglo de un punto: el Inicio con la hoja encima (`FixHost`). */
const POINT = '?punto=';

/** A dónde lleva el botón de un punto: su arreglo o, si se resuelve en otra pantalla, esa pantalla. */
export function pointPath(point: Pick<BriefPoint, 'key' | 'fix'>): string {
    return point.fix.kind === 'link' ? point.fix.to : `${POINT}${encodeURIComponent(point.key)}`;
}

export function opensFix(path: string): boolean {
    return path.startsWith(POINT);
}

/** Una ruta del hub dentro del negocio. La que abre un arreglo llega como «?punto=…» y va pegada, sin barra. */
export function inWorkspace(base: string, path: string): string {
    return path === '' || path.startsWith('?') ? `${base}${path}` : `${base}/${path}`;
}
