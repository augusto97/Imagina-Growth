import type { WaState } from './WaStatus';

/*
 * La lista de plantillas de la 0.61.0 (modulos.md M08): cuadrícula o lista, y en WhatsApp los grupos de la aprobación de
 * Meta para filtrar (aprobadas, en revisión, con problemas y sin enviar). Lógica pura con pruebas (listView.test.ts).
 */

export type TemplatesView = 'grid' | 'list';

/** `?vista=lista` muestra la lista; cualquier otra cosa, la cuadrícula con miniaturas. */
export function templatesView(raw: string | null): TemplatesView {
    return raw === 'lista' ? 'list' : 'grid';
}

export type WaGroup = 'approved' | 'pending' | 'problem' | 'draft';
export const WA_GROUPS: readonly WaGroup[] = ['approved', 'pending', 'problem', 'draft'];

/** En qué grupo de la aprobación cae una plantilla de WhatsApp (las de solo texto, sin número oficial, cuentan como listas). */
export function waGroup(state: WaState | null): WaGroup | null {
    switch (state) {
        case null:
            return null;
        case 'approved':
        case 'text_only':
            return 'approved';
        case 'pending':
            return 'pending';
        case 'rejected':
        case 'paused':
        case 'disabled':
            return 'problem';
        default:
            return 'draft';
    }
}

/** Cuántas hay en cada grupo. */
export function waGroupCounts(states: readonly (WaState | null)[]): Record<WaGroup, number> {
    const out: Record<WaGroup, number> = { approved: 0, pending: 0, problem: 0, draft: 0 };
    for (const s of states) {
        const g = waGroup(s);
        if (g) out[g] += 1;
    }
    return out;
}
