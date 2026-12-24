import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Las etiquetas de los chats, aparte del resto de la bandeja (0.93.0): también las elige «Etiquetar el chat» de una automatización, y esa
 * pantalla no tiene por qué cargar las consultas y los textos de toda la bandeja. `api.ts`, `lib.ts` y `bulk/steps.ts` las siguen dando.
 */

export const labelsKey = (ws: string) => ['ws', ws, 'inbox', 'labels'] as const;

/** Lo que cabe en cada lista de etiquetas que se elige antes de guardar (`QuickReplySteps::MAX_LABELS`). */
export const MAX_STEP_LABELS = 5;

/** Las etiquetas de los chats que la persona ve, las más usadas primero (el filtro de la lista, C8 0.27.0). */
export function useInboxLabels(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: labelsKey(ws),
        queryFn: ({ signal }) => api.get<{ data: string[] }>(`${wsPath(ws)}/inbox/labels`, signal),
        enabled,
        staleTime: 60_000,
        select: (r) => r.data,
    });
}

/** Para comparar etiquetas: sin tildes, sin mayúsculas y con un solo espacio («Mayorista » y «mayorista» son la misma). */
const labelKey = (label: string) =>
    label
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();

/**
 * Lo que ofrece el menú de etiquetas (0.81.0): las del chat primero y luego las que ya usa el equipo, filtradas por lo
 * escrito; `create` es la que se puede crear, si no hay una igual.
 */
export function labelChoices(current: readonly string[], known: readonly string[], text: string): { options: string[]; create: string | null } {
    const all = [...new Set([...current, ...known])];
    const typed = text.replace(/\s+/g, ' ').trim();
    const q = labelKey(typed);
    if (q === '') return { options: all, create: null };
    const options = all.filter((l) => labelKey(l).includes(q)).sort((a, b) => Number(labelKey(b) === q) - Number(labelKey(a) === q));
    return { options, create: options.some((l) => labelKey(l) === q) ? null : typed };
}
