import { GAP_X, layoutGraph, NODE_WIDTH } from './builder/layout';
import type { FlowShape, Graph } from './types';

/** Un paso de la miniatura: su nivel (de izquierda a derecha) y su carril (de arriba hacia abajo). */
export interface MiniStep {
    id: string;
    type: string;
    channel?: string | undefined;
    level: number;
    lane: number;
}

export interface MiniDiagramModel {
    steps: MiniStep[];
    links: { from: MiniStep; to: MiniStep; branch: string | null }[];
    /** Cuántos niveles y cuántos carriles ocupa (para el tamaño del dibujo). */
    levels: number;
    lanes: number;
}

/**
 * La miniatura de un recorrido de la biblioteca (0.61.0): el mismo acomodo del lienzo (`layoutGraph`), acostado para
 * que quepa en una tarjeta. El nivel es la fila del lienzo (el orden en el tiempo) y el carril, la columna (las ramas).
 * Los carriles pueden caer en medias columnas (un padre centrado sobre dos hijos): se conservan para que las ramas se
 * abran en abanico.
 */
export function miniDiagram(shape: FlowShape | null | undefined): MiniDiagramModel | null {
    if (!shape || shape.nodes.length === 0) {
        return null;
    }
    const graph: Graph = {
        nodes: shape.nodes.map((n) => ({ id: n.id, type: n.type, config: {} })),
        edges: shape.edges.map((e) => ({ from: e.from, to: e.to, branch: e.branch })),
    };
    // Todos del mismo alto: las filas del lienzo quedan en saltos iguales.
    const positions = layoutGraph(graph);
    const ys = [...new Set(Object.values(positions).map((p) => p.y))].sort((a, b) => a - b);
    const xs = Object.values(positions).map((p) => p.x);
    const minX = Math.min(...xs);
    // Una columna del lienzo = el ancho de un paso más el espacio entre pasos.
    const unit = NODE_WIDTH + GAP_X;
    const byId = new Map<string, MiniStep>();
    for (const node of shape.nodes) {
        const p = positions[node.id];
        if (!p) {
            continue;
        }
        byId.set(node.id, { id: node.id, type: node.type, channel: node.channel, level: ys.indexOf(p.y), lane: Math.round(((p.x - minX) / unit) * 2) / 2 });
    }
    const steps = [...byId.values()];
    const links = shape.edges.flatMap((e) => {
        const from = byId.get(e.from);
        const to = byId.get(e.to);
        return from && to && from !== to ? [{ from, to, branch: e.branch }] : [];
    });
    return {
        steps,
        links,
        levels: ys.length,
        lanes: Math.max(...steps.map((s) => s.lane)) + 1,
    };
}
