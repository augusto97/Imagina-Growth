import type { Vertical } from '@/features/strategies/types';

/* «Negocio listo por oficio» (0.89.0, docs/diseno/se-mantiene-solo.md §5): lo que responde App\Domain\Onboarding\Kits. */

export interface KitHead {
    key: string;
    name: string;
    /** Clave de `kitIcon`. */
    icon: string;
    /** Para quién es: «Peluquerías, barberías, uñas y spa». */
    examples: string;
    /** Qué hace el agente, en una frase que empieza por el verbo. */
    summary: string;
    vertical: Vertical;
}

/** Un oficio de la lista: si es de su tipo de negocio y cuánto se le parece (las palabras del oficio que salen en su nombre, su web y su ficha). */
export interface KitOption extends KitHead {
    fits: boolean;
    score: number;
    /** Con qué más se busca: el comienzo de sus palabras («odonto») y sus frases («salon de belleza»). */
    words: string[];
    /** Su tipo de negocio: «Salud y bienestar». */
    type: string;
}

/** El oficio que ya se aplicó. */
export interface AppliedKit {
    kit: string;
    name: string;
    icon: string;
    applied_at: string | null;
    undo_until: string | null;
    can_undo: boolean;
    /** Cuántos datos le faltan (solo en la lista). */
    missing?: number;
}

export interface KitList {
    kits: KitOption[];
    applied: AppliedKit | null;
}

/** De dónde sale un dato que ya se sabe (`KitAnswers`). */
export type BlankSource = 'hours' | 'typed' | 'profile' | 'question' | 'business';

/** Uno de «Completa estos 7 datos». */
export interface KitBlank {
    key: string;
    label: string;
    question: string;
    example: string;
    /** Respuestas que se ponen con un toque («efectivo», «tarjeta»). */
    chips: string[];
    /** A qué parte de la ficha va. */
    profile: string;
    value: string;
    source: BlankSource | null;
    /** Lo que esa parte de la ficha ya dice, cuando no sirve como respuesta. */
    note: string | null;
}

export const KIT_PARTS = ['agent', 'procedures', 'faqs', 'tests', 'pipeline', 'labels', 'fields', 'flows', 'templates', 'quick_replies', 'services'] as const;
export type KitPartKey = (typeof KIT_PARTS)[number];
export type KitGroup = 'agent' | 'customers' | 'messages' | 'bookings';

/** Qué pasa con cada cosa al aplicar el oficio (`KitItem`). */
export type KitItemState = 'new' | 'update' | 'have' | 'waiting' | 'ask' | 'asked' | 'gone' | 'skip' | 'full';

export interface KitItem {
    key: string;
    title: string;
    state: KitItemState;
    /** Lo que trae, con sus espacios como `[clave]`. */
    detail: { label: string | null; text: string }[];
    /** Los datos que usa. */
    needs: string[];
    reason: string | null;
}

export interface KitPart {
    key: KitPartKey;
    group: KitGroup;
    /** Por qué el plan no la trae; null si la trae. */
    blocked: string | null;
    /** Cambia algo que el equipo ya usa: no viene elegida y `notice` dice qué cambia. */
    optional: boolean;
    notice: string | null;
    items: KitItem[];
}

export interface KitPreview {
    kit: KitHead & { practice: string[]; address: 'tu' | 'usted' };
    applied: AppliedKit | null;
    /** Otro oficio que ya se aplicó en este negocio. */
    other: AppliedKit | null;
    blanks: KitBlank[];
    parts: KitPart[];
    /** ¿Se puede probar al agente al terminar? `reason` es el motivo de `AiAvailability`; `live`, que ya les responde a los clientes. */
    try: { included: boolean; available: boolean; reason: string | null; live: boolean };
}

export interface KitApplyInput {
    /** Las partes elegidas; sin ella, todas menos las `optional`. */
    parts?: KitPartKey[];
    answers?: Record<string, string>;
    /** Lo que decía cada dato cuando la persona lo cambió: solo se reemplaza lo que vio. */
    shown?: Record<string, string>;
}

export interface KitFailure {
    part: KitPartKey | 'profile';
    message: string;
}

export interface KitApplied {
    done: Partial<Record<KitPartKey, { added: number; updated: number; asked: number; waiting: number }>>;
    failed: KitFailure[];
    preview: KitPreview;
}

export interface KitUndone {
    removed: number;
    /** Lo que se quedó porque alguien lo cambió o ya se usa. */
    kept: string[];
    failed: KitFailure[];
    preview: KitPreview;
}
