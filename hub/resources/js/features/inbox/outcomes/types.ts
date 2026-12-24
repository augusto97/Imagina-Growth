import type { BoardColor } from '@/features/boards/types';

/* Cerrar un chat con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4). Formas de la API de `ChatOutcomeController` del hub. */

/** Cómo terminó un chat: lo que el negocio ofrece al cerrarlo, con su nombre y su color. */
export interface Outcome {
    key: string;
    name: string;
    color: BoardColor;
}

/** `ask`: preguntar cómo terminó · `skip`: cerrar sin preguntar · `required`: no se cierra sin decirlo. */
export type CloseMode = 'ask' | 'skip' | 'required';

/** Lo que necesita el chat para preguntar al instante (`close` de `GET inbox/settings`). `archived`: solo para mostrar los que ya se usaron. */
export interface CloseSettings {
    mode: CloseMode;
    outcomes: Outcome[];
    archived: Outcome[];
}

/** Por qué se propone uno: pagó desde el chat, tiene una cotización o un cobro sin pagar, lleva un día sin responder, o lo leyó la IA. */
export type OutcomeWhy = 'paid' | 'quoted' | 'silent' | 'ai';

/** `ai`: los datos no lo dicen y se le puede preguntar a la IA, aparte. */
export interface OutcomeProposal {
    proposed: string | null;
    why: OutcomeWhy | null;
    ai?: boolean;
}

/** Una fila de «Al cerrar un chat» en los ajustes. */
export interface OutcomeRow extends Outcome {
    archived: boolean;
    /** De fábrica: se le puede cambiar el nombre, y `factory_name` es el suyo. */
    factory: boolean;
    factory_name: string | null;
    /** Algún chat terminó así: al quitarlo se archiva y sus cifras quedan. */
    used: boolean;
}

export interface OutcomeSettings {
    mode: CloseMode;
    outcomes: OutcomeRow[];
    colors: BoardColor[];
    limits: { active: number; name: number };
}

/** «Cómo terminaron los chats»: cuántos por resultado, quién cerró (`ai`, `system` o una persona) y canal. */
export interface OutcomeStats {
    from: string;
    to: string;
    /** El día del primero que cuenta: los de antes no dicen cómo terminaron. Sin ninguno todavía, null. */
    since: string | null;
    total: number;
    outcomes: (Outcome & { archived: boolean })[];
    people: { id: string; name: string | null }[];
    channels: string[];
    cells: { outcome: string | null; by: string; channel: string; chats: number }[];
}
