import type { TFunction } from 'i18next';
import type { LaterPresetKey } from '../later';
import { parseTarget, targetValue } from '../routing';
import type { QuickReply, ReplyDoes, ReplyStep, StepsResult } from '../types';

/*
 * «Y además» de una respuesta rápida (0.88.0, docs/diseno/equipo-en-orden.md §2.3): lo que se hace con el chat apenas sale el mensaje, o de una
 * vez si no lleva mensaje. Las reglas y las palabras son del hub (`QuickReplySteps`); aquí se edita, se junta y se dice cómo quedó. Lógica
 * pura, con pruebas en `steps.test.ts`.
 */

/** Lo que se puede agregar, en el orden en que corre. Poner y quitar etiquetas van aparte al editar y juntas al guardar. */
export const STEP_KEYS = ['add', 'remove', 'stage', 'assign', 'snooze', 'close'] as const;
export type StepKey = (typeof STEP_KEYS)[number];

/** Lo que cabe en cada lista de etiquetas (`QuickReplySteps::MAX_LABELS`). */
export const MAX_STEP_LABELS = 5;

/**
 * Lo que se está escribiendo. `stage` es «embudo:etapa» y `assign`, «user:usr_…» o «team:itm_…»; vacío: falta elegirlo. `close`, cómo termina el
 * chat; vacío, se cierra sin decirlo.
 */
export interface StepsDraft {
    add?: string[];
    remove?: string[];
    stage?: string;
    assign?: string;
    snooze?: LaterPresetKey;
    close?: string;
}

export function stepsDraft(steps: readonly ReplyStep[] | undefined): StepsDraft {
    const draft: StepsDraft = {};
    for (const step of steps ?? []) {
        if (step.type === 'labels') {
            if (step.add.length > 0) draft.add = step.add;
            if (step.remove.length > 0) draft.remove = step.remove;
        } else if (step.type === 'stage') draft.stage = `${step.pipeline}:${step.stage}`;
        else if (step.type === 'assign') draft.assign = targetValue(step);
        else if (step.type === 'snooze') draft.snooze = step.preset;
        else draft.close = step.outcome ?? '';
    }
    return draft;
}

/** Lo que ya está elegido, como lo guarda el hub. */
export function stepsBody(draft: StepsDraft): ReplyStep[] {
    const { add = [], remove = [], stage = '', assign = '', snooze, close } = draft;
    const at = stage.indexOf(':');
    return [
        ...(add.length + remove.length > 0 ? [{ type: 'labels' as const, add, remove }] : []),
        ...(at > 0 ? [{ type: 'stage' as const, pipeline: stage.slice(0, at), stage: stage.slice(at + 1) }] : []),
        ...(assign !== '' ? [{ type: 'assign' as const, ...parseTarget(assign) }] : []),
        ...(snooze ? [{ type: 'snooze' as const, preset: snooze }] : []),
        ...(close !== undefined ? [{ type: 'close' as const, ...(close !== '' ? { outcome: close } : {}) }] : []),
    ];
}

/**
 * Los que se agregaron y todavía no dicen a quién, qué etiqueta o qué etapa. Cerrar sin decir cómo terminó se puede, salvo que el negocio lo
 * pida (`mustSayOutcome`).
 */
export function blankSteps(draft: StepsDraft, mustSayOutcome = false): StepKey[] {
    return STEP_KEYS.filter((key) => draft[key]?.length === 0 && (key !== 'close' || mustSayOutcome));
}

/** Agrega uno. Posponer y cerrar no van juntos: el nuevo reemplaza al otro. */
export function withStep(draft: StepsDraft, key: StepKey): StepsDraft {
    if (key === 'snooze') return { ...withoutStep(draft, 'close'), snooze: 'tomorrow_9' };
    if (key === 'close') return { ...withoutStep(draft, 'snooze'), close: '' };
    return { ...draft, [key]: key === 'add' || key === 'remove' ? [] : '' };
}

export function withoutStep(draft: StepsDraft, key: StepKey): StepsDraft {
    return Object.fromEntries(Object.entries(draft).filter(([k]) => k !== key));
}

/** ¿Sigue como estaba guardado? Entonces no se manda: un paso que ya no se puede no impide corregir el texto. */
export function sameSteps(draft: StepsDraft, saved: readonly ReplyStep[] | undefined): boolean {
    return JSON.stringify(stepsBody(draft)) === JSON.stringify(stepsBody(stepsDraft(saved)));
}

/** No lleva mensaje, archivo ni ubicación: se usa de una vez (`QuickReply::hasMessage` del hub). */
export function actionOnly(reply: Pick<QuickReply, 'body' | 'attachment' | 'location' | 'steps'>): boolean {
    return reply.body.trim() === '' && reply.attachment == null && reply.location == null && (reply.steps?.length ?? 0) > 0;
}

/** Para quien entró porque la nombraron: las que llevan mensaje, sin lo que además hacen con el chat, que es de quien lo lleva. */
export function messageOnly(replies: readonly QuickReply[]): QuickReply[] {
    return replies.filter((r) => !actionOnly(r)).map((r) => ({ ...r, steps: [], does: [] }));
}

/** «etiqueta Demorado · pasa a Logística»: lo que sí se puede. */
export function doesText(does: readonly ReplyDoes[] | undefined): string {
    return (does ?? []).flatMap((d) => (d.problem === null ? [d.text] : [])).join(' · ');
}

/** Lo que ya no se puede y por qué, o null. */
export function problemsText(does: readonly ReplyDoes[] | undefined): string | null {
    return (does ?? []).flatMap((d) => (d.problem === null ? [] : [d.problem])).join('. ') || null;
}

export interface StepsText {
    title: string;
    detail?: string;
    /** Algo no se pudo: el aviso no va en verde. */
    partial: boolean;
}

/**
 * Lo que dice el aviso cuando corrieron. `result` null: el mensaje salió y el hub no encontró los pasos. `name`: de quién es el chat, si ya se
 * abrió otro.
 */
export function stepsText(result: StepsResult | null, { t, sent, name }: { t: TFunction; sent: boolean; name?: string }): StepsText {
    const does = result?.done.join(' · ') ?? '';
    const why = result === null ? t('inboxBulk.after.changed') : result.missing.map((w) => `${w}.`).join(' ');
    const gone = result?.gone ? t('inboxBulk.after.gone') : '';
    const partial = why !== '';
    const other = name === undefined ? null : t('inboxBulk.after.chatOf', { name });
    const say = (title: string, detail: string): StepsText => ({ title, detail: [detail, gone].filter(Boolean).join(gone !== '' && !partial ? '. ' : ' '), partial });
    if (!partial) return other === null ? say(t('inboxBulk.after.done'), does.charAt(0).toLocaleUpperCase('es') + does.slice(1)) : say(other, `${t('inboxBulk.after.done')}: ${does}`);
    if (does !== '') return say(other ?? t('inboxBulk.after.partly'), t('inboxBulk.after.partlyDetail', { does, why }));
    const none = t(sent ? 'inboxBulk.after.onlySent' : 'inboxBulk.after.nothing');
    return other === null ? say(none, why) : say(other, `${none}. ${why}`);
}

/** Lo que dice «Deshacer»: el chat vuelve a como estaba; el mensaje, no. */
export function undoStepsText({ undone }: { undone: number; kept: number }, { t, sent }: { t: TFunction; sent: boolean }): { title: string; detail?: string } {
    if (undone === 0) return { title: t('inboxBulk.after.undoNone') };
    return { title: t('inboxBulk.after.undone'), detail: sent ? t('inboxBulk.after.stillSent') : undefined };
}
