import { couponIfNeeded } from '../catalog';
import type { Graph, NodeStats } from '../types';
import { layoutGraph } from './layout';

/** Un paso en «Paso a paso» de los resultados: cuántos llegaron y qué parte de los que entraron es. */
export interface FunnelStep {
    id: string;
    type: string;
    reached: number;
    /** Llegaron ÷ entraron (0 a 1); null si nadie entró en el periodo. */
    share: number | null;
    /** Mensajes enviados en el paso (o lo que registró el paso si todavía no hay estado del mensaje). */
    sent: number;
    /** No se enviaron (sin consentimiento, sin número, falló). */
    notSent: number;
    /** Un «Cupón» solo para quien lo necesita: cuántas personas siguieron sin él porque compran sin descuento (0.94.0). */
    spared: number;
    clicked: number;
    converted: number;
}

/**
 * Los resultados del flujo paso por paso (0.61.0), en el orden en que se ven en el lienzo (de arriba hacia abajo y, en
 * un mismo nivel, de izquierda a derecha). El disparador no va: su número es «Entraron», arriba.
 */
export function stepFunnel(graph: Graph, stats: Record<string, NodeStats> | null | undefined, entered: number): FunnelStep[] {
    if (!stats) {
        return [];
    }
    const positions = layoutGraph(graph);
    const order = (id: string) => positions[id] ?? { x: 0, y: 0 };
    return graph.nodes
        .filter((n) => n.type !== 'trigger')
        .sort((a, b) => order(a.id).y - order(b.id).y || order(a.id).x - order(b.id).x)
        .map((n) => {
            const s = stats[n.id];
            const reached = s?.reached ?? 0;
            return {
                id: n.id,
                type: n.type,
                reached,
                share: entered > 0 ? Math.min(1, reached / entered) : null,
                sent: s ? (s.messages.sent ?? s.outcomes.sent ?? 0) : 0,
                notSent: s ? (s.outcomes.denied ?? 0) + (s.outcomes.failed ?? 0) : 0,
                spared: couponIfNeeded(n) ? (s?.outcomes.skipped ?? 0) : 0,
                clicked: s?.messages.clicked ?? 0,
                converted: s?.converted ?? 0,
            };
        });
}
