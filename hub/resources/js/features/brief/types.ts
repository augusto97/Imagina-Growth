/*
 * «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2): los puntos del Inicio, del resumen de la mañana y de «Pregúntale a la IA», que son
 * los mismos (App\Domain\Home\Brief\BriefPresenter). Los textos llegan escritos: un módulo nuevo suma los suyos sin tocar el panel.
 */

/** Cómo se arregla: con una hoja lista para aprobar o, con `link`, en su propia pantalla. */
export type FixKind = 'campaign' | 'answer' | 'flow' | 'flow_change' | 'link';

export interface BriefPoint {
    key: string;
    /** De qué habla (`setup`, `money`, `flows`, `strategy`, `agent`, `insights`); un módulo puede traer el suyo. */
    group: string;
    /** `losing`: se pierde dinero ahora; `gain`: puede traer más; `improve`: deja algo mejor. */
    urgency: 'losing' | 'gain' | 'improve';
    /** Qué pasa, con su cifra; por qué importa; y lo que hace el botón. */
    title: string;
    why: string;
    action: string;
    /** `to`: ruta dentro del negocio (sin `/w/ws_…/`). */
    fix: { kind: FixKind; to: string };
    dismissible: boolean;
    /** Esta persona ya lo vio hoy. */
    seen: boolean;
    /** Quién se lo dejó a quien administra. */
    requested_by: string | null;
}

export interface Brief {
    /** Tres como mucho, de grupos distintos. */
    points: BriefPoint[];
    more: BriefPoint[];
}

/** Por qué se quita un punto (`DismissTodayItem::DAYS`: 3, 30 y 90 días). */
export const DISMISS_REASONS = ['later', 'done', 'not_relevant'] as const;
export type DismissReason = (typeof DISMISS_REASONS)[number];

/** Lo que lleva la dirección cuando la hoja se abre desde el Inicio: cerrarla es volver atrás. `title`, para mostrarlo mientras se prepara. */
export interface FixState {
    fix: true;
    title: string;
}

export function fixState(state: unknown): FixState | null {
    return typeof state === 'object' && state !== null && (state as Partial<FixState>).fix === true ? (state as FixState) : null;
}
