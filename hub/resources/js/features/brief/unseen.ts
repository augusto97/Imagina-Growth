import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { briefKeys, markBriefSeen, useBrief } from './api';
import type { Brief, BriefPoint } from './types';

/**
 * Lo de hoy que esta persona todavía no ha visto (0.89.0), para decírselo al abrir «Pregúntale a la IA» antes de que pregunte. La lista se queda
 * quieta mientras `active` y cuenta como vista: al volver a abrir no se repite. `waiting`: todavía no se sabe si hay algo.
 */
export function useUnseen(ws: string, active: boolean): { points: BriefPoint[]; more: number; waiting: boolean } {
    const client = useQueryClient();
    const brief = useBrief(ws, active);
    const [kept, setKept] = useState<{ points: BriefPoint[]; more: number } | null>(null);
    if (!active && kept !== null) setKept(null);
    if (active && kept === null && brief.data && !brief.isFetching) setKept({ points: brief.data.points.filter((p) => !p.seen), more: brief.data.more.length });

    useEffect(() => {
        if (kept === null || kept.points.length === 0) return;
        markBriefSeen(
            ws,
            kept.points.map((p) => p.key),
        );
        client.setQueryData<Brief>(briefKeys.list(ws), (now) => now && { ...now, points: now.points.map((p) => ({ ...p, seen: true })) });
    }, [kept, client, ws]);

    return { points: kept?.points ?? [], more: kept?.more ?? 0, waiting: active && kept === null && brief.isFetching };
}
