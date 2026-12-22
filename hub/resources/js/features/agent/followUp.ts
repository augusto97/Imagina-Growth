import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agentKeys } from './api';
import type { AgentFollowUp, FollowUpOverview } from './types';

/**
 * El seguimiento automático (0.73.0, modulos.md M11): la lógica pura del editor de mensajes y la consulta de lo que logró.
 * Las esperas y los topes son los de `FollowUpRules` del hub.
 */
export const FOLLOW_WAITS = [1, 2, 4, 8, 12, 20, 24, 48, 72, 120, 168, 240, 336] as const;
export const FOLLOW_MAX_STEPS = 5;

/** «2 horas después», «al día siguiente» o «3 días después»: la clave de i18n y su cantidad. */
export function waitLabel(hours: number): { key: string; count: number } {
    if (hours < 24) return { key: 'agent.studio.followUp.wait.hours', count: hours };
    if (hours === 24) return { key: 'agent.studio.followUp.wait.nextDay', count: 1 };
    return { key: 'agent.studio.followUp.wait.days', count: Math.round(hours / 24) };
}

/** Qué hace cada mensaje: el primero retoma, los del medio dan otro motivo y el último se despide. */
export function stepRole(index: number, total: number): 'first' | 'middle' | 'last' | 'only' {
    if (total === 1) return 'only';
    if (index === 0) return 'first';
    return index === total - 1 ? 'last' : 'middle';
}

export function setStep(f: AgentFollowUp, index: number, hours: number): AgentFollowUp {
    return { ...f, steps: f.steps.map((h, i) => (i === index ? hours : h)) };
}

/** Otro mensaje al final: espera lo mismo que el último, y como mínimo un día. */
export function addStep(f: AgentFollowUp): AgentFollowUp {
    if (f.steps.length >= FOLLOW_MAX_STEPS) return f;
    return { ...f, steps: [...f.steps, Math.max(24, f.steps[f.steps.length - 1] ?? 24)] };
}

export function removeStep(f: AgentFollowUp, index: number): AgentFollowUp {
    return f.steps.length <= 1 ? f : { ...f, steps: f.steps.filter((_, i) => i !== index) };
}

/** ¿Algún mensaje cae después de las primeras 24 horas? (ahí hace falta permiso y, en el número oficial, plantilla) */
export function passesFirstDay(steps: number[]): boolean {
    return steps.reduce((sum, h) => sum + h, 0) > 24;
}

/**
 * Lo que le falta al negocio para los mensajes de después de un día: la plantilla de reactivación aprobada en el número
 * oficial, o ningún canal por dónde seguir. null: nada que avisar.
 */
export function followUpGap(f: AgentFollowUp, channels: FollowUpOverview['channels'] | undefined): 'template' | null {
    if (!channels || !f.enabled || !passesFirstDay(f.steps)) return null;
    return channels.official && !channels.template ? 'template' : null;
}

export function useFollowUpOverview(ws: string, days = 30) {
    return useQuery({
        queryKey: [...agentKeys.all(ws), 'follow-ups', days] as const,
        queryFn: ({ signal }) => api.get<{ data: FollowUpOverview }>(`${wsPath(ws)}/agent/follow-ups?days=${days}`, signal).then((r) => r.data),
        staleTime: 60_000,
    });
}
