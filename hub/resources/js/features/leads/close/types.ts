/* El embudo que se llena solo (0.92.0): los datos que pide cada etapa, los motivos, «¿Cómo te fue?», en qué va y los archivos. */
import type { LeadTask, StageKind } from '../types';

/** Un dato que falta para llegar a una etapa, ya escrito si se sabe, con la frase de donde salió. */
export interface AskField {
    /** «value», «next_step»… o «custom.<clave>» si es un campo propio. */
    key: string;
    label: string;
    type: 'text' | 'money' | 'step' | 'number' | 'date' | 'bool' | 'enum';
    options: string[];
    must: boolean;
    value: string | number | boolean | null;
    /** El día del próximo paso que se propone. */
    at: string | null;
    quote: string | null;
    from: 'customer' | 'quote' | null;
}

export interface Asks {
    stage: string;
    label: string;
    kind: StageKind;
    fields: AskField[];
}

/** Lo que se contestó (`fill`): cada dato con su clave; los campos propios, aparte. */
export type StageFill = Record<string, unknown>;

/** Un dato que pide una etapa, en los ajustes. */
export interface StageAsk {
    field: string;
    must: boolean;
}

export interface AskStage {
    key: string;
    label: string;
    kind: StageKind;
    asks: StageAsk[];
}

export interface AskPipeline {
    id: string;
    name: string;
    is_default: boolean;
    stages: AskStage[];
    /** Lo que se recomienda para este negocio, por etapa. */
    suggested: Record<string, StageAsk[]>;
}

export interface AskSettings {
    can_manage: boolean;
    max: number;
    fields: { key: string; label: string; custom: boolean }[];
    pipelines: AskPipeline[];
}

/** En qué quedó una conversación, en una línea. */
export interface LeadStatus {
    kind: string;
    text: string;
    quote: string | null;
    tone: 'today' | 'cold' | null;
}

/** El motivo que se propone al perderlo, con la frase de donde salió. */
export interface LostHint {
    key: string;
    label: string;
    quote: string | null;
    from: 'quote' | 'customer' | 'silence';
}

export interface LostReason {
    key: string;
    label: string;
    off: boolean;
    used: number;
}

export interface LostReasonList {
    on: boolean;
    can_manage: boolean;
    max: number;
    /** Cuántas ventas perdidas tienen el motivo solo escrito a mano. */
    to_group: number;
    reasons: LostReason[];
}

export interface LostText {
    text: string;
    count: number;
}

/** Los motivos escritos a mano, agrupados para que alguien diga que sí. */
export interface LostGroups {
    total: number;
    groups: { key: string; label: string; count: number; texts: LostText[] }[];
    rest: LostText[];
    rest_more: number;
    batches: { id: string; count: number; at: string }[];
}

export interface LostSum {
    count: number;
    value: string;
}

export interface LostReasonRow extends LostSum {
    key: string | null;
    label: string;
    before: LostSum;
    stage: { key: string; label: string; count: number } | null;
    texts: LostText[];
}

export interface LostReport {
    on: boolean;
    total: LostSum;
    /** Cuántos de los perdidos no tienen valor. */
    no_value: number;
    before: LostSum;
    reasons: LostReasonRow[];
    to_group: number;
    tip: { reason: string; kind: 'follow_up' | 'revival'; count: number; share: number } | null;
    days: number;
    currency: string;
    can_manage: boolean;
}

/** Lo que se guardó de «¿Cómo te fue?»: la tarea terminada y la llamada que sigue. */
export interface OutcomeTold {
    task: LeadTask;
    next: LeadTask | null;
}

/** Un archivo guardado en la venta. */
export interface LeadFile {
    id: string;
    name: string;
    mime: string;
    size: number;
    image: boolean;
    from: 'chat' | 'upload';
    conversation: string | null;
    added_by: string | null;
    at: string;
}

export interface LeadFiles {
    files: LeadFile[];
    limits: { files: number; fileMb: number; totalMb: number; max: number };
}
