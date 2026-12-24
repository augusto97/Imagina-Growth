import type { FlowOptions, Graph, TemplateOption, Trigger } from './types';

/*
 * Qué mensajes sirven en un paso de envío (0.84.0): cada inicio trae unos datos (dejó un carrito → el carrito) y cada mensaje
 * muestra otros. La misma cuenta la hace el hub al publicar (`TriggerData`, `TemplateNeeds`).
 */

/** Los datos que trae el inicio; null si no se sabe (los manda otro sistema): ahí no se descarta ninguno. */
export function triggerData(trigger: Trigger | null | undefined, options: Pick<FlowOptions, 'event_data' | 'date_data' | 'watches'>): string[] | null {
    switch (trigger?.type) {
        case 'event':
            return trigger.event?.startsWith('custom.') ? null : (options.event_data?.[trigger.event ?? ''] ?? []);
        case 'date':
            return options.date_data?.[trigger.attribute ?? ''] ?? [];
        case 'watch':
            return options.watches?.find((w) => w.key === trigger.moment)?.data ?? [];
        case 'segment':
        case 'threshold':
        case 'manual':
        case 'says':
            return [];
        default:
            return null;
    }
}

/** ¿Hay un paso «Cupón» por el que se pasa antes de llegar a este? */
export function couponBefore(graph: Graph, nodeId: string): boolean {
    const types = new Map(graph.nodes.map((n) => [n.id, n.type]));
    const seen = new Set([nodeId]);
    const queue = [nodeId];
    while (queue.length > 0) {
        const to = queue.shift();
        for (const edge of graph.edges) {
            if (edge.to !== to || seen.has(edge.from)) continue;
            if (types.get(edge.from) === 'coupon') return true;
            seen.add(edge.from);
            queue.push(edge.from);
        }
    }
    return false;
}

export interface FittedTemplate {
    template: TemplateOption;
    /** Lo que muestra y esta automatización no tiene: vacío si sirve. */
    missing: string[];
}

/** Los mensajes del paso, primero los que sirven: los que hablan de lo que trae el inicio, los de siempre y los que necesitan otra cosa. */
export function fitTemplates(templates: TemplateOption[], data: string[] | null, coupon: boolean): FittedTemplate[] {
    const has = (d: string) => (d === 'cupon' ? coupon : data === null || data.includes(d));
    return templates
        .map((template, i) => {
            const about = template.about ?? [];
            const missing = (template.needs ?? []).filter((d) => !has(d));
            const rank = missing.length > 0 ? 3 : about.length > 0 && about.every(has) && data !== null ? 0 : about.some((d) => !has(d)) ? 2 : 1;
            return { template, missing, rank, i };
        })
        .sort((a, b) => a.rank - b.rank || a.i - b.i)
        .map(({ template, missing }) => ({ template, missing }));
}
