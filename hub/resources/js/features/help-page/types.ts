/*
 * La página de ayuda del negocio (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): lo que devuelve el hub en `agent/help-page…`.
 */

/** `on`: se ve; `held`: la eligieron y espera a que alguien lea algo que parece interno; `off`: no se muestra. */
export type HelpState = 'on' | 'held' | 'off';

export interface HelpTopic {
    key: string;
    name: string;
}

export interface HelpSettings {
    on: boolean;
    title: string | null;
    intro: string | null;
    /** Si puede salir en Google. */
    index: boolean;
    topics: HelpTopic[];
}

export interface HelpCounts {
    on: number;
    held: number;
    off: number;
}

export interface HelpPage {
    settings: HelpSettings;
    default_title: string;
    url: string;
    counts: HelpCounts;
    /** Por dónde escribe quien no encontró lo que buscaba. */
    ways: { key: string; label: string }[];
    /** La web conectada y si su plugin ya trae el bloque. Con `plugin_site` falso (0.95.0) no hay plugin: se pone un enlace en su menú. */
    site: { url: string; plugin: string | null; plugin_site?: boolean; ready: boolean; needs: string } | null;
    can_manage: boolean;
}

/** Algo que parece interno: por qué, dónde y la marca con la que se dice «ya lo leí». */
export interface HelpFinding {
    kind: string;
    why: string;
    text: string;
    mark: string;
}

export interface HelpVotes {
    yes: number;
    no: number;
    wanted: string[];
}

export interface HelpItem {
    id: string;
    kind: 'faq' | 'text' | 'profile';
    title: string;
    lead: string;
    topic: string | null;
    state: HelpState;
    findings: HelpFinding[];
    url: string | null;
    updated_at: string | null;
    votes: HelpVotes;
}

export interface HelpSearch {
    id: string;
    query: string;
    times: number;
    last_at: string | null;
    /** Lo que el agente ya sabe sobre eso: basta con mostrarlo. */
    known: { id: string; title: string } | null;
}

/** Cómo está una respuesta de la biblioteca o una política de la ficha, al lado de ella. */
export interface HelpBrief {
    state: HelpState;
    topic: string | null;
    url: string | null;
}

/** Lo que se manda al guardar una respuesta. */
export interface HelpChange {
    show: boolean;
    topic?: string;
    reviewed?: string[];
}
