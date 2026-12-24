import { addDays, localDate } from '@/features/agenda/model';
import { dateTimeFormat } from '@/lib/intlCache';
import { BRIEF_KEYS, type BoardColumn, type Brief, type BriefKey, type LeadFilters, type LeadRow, type Stage, type Temperature } from './types';

/* Lógica pura de la pantalla de leads (probada en leads.test.ts). */

/** Query string de los filtros, sin vacíos y en orden estable. */
export function filtersQuery(f: LeadFilters): string {
    const entries = Object.entries(f)
        .filter(([, v]) => v !== undefined && v !== null && v !== '')
        .sort(([a], [b]) => a.localeCompare(b))
        .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(String(v))}`);
    return entries.length > 0 ? `?${entries.join('&')}` : '';
}

/**
 * Mueve una tarjeta en el tablero de forma optimista: la saca de su columna, la
 * pone primera en la de destino y ajusta conteos. El valor de las columnas no se
 * toca (lo recalcula el servidor al refrescar).
 */
export function moveCard(columns: BoardColumn[], leadId: string, to: string): BoardColumn[] {
    const moved = columns.flatMap((c) => c.leads).find((l) => l.id === leadId);
    if (!moved) return columns;
    const card: LeadRow = { ...moved, stage: to };
    return columns
        .map((c) => (c.leads.some((l) => l.id === leadId) ? { ...c, count: Math.max(0, c.count - 1), leads: c.leads.filter((l) => l.id !== leadId) } : c))
        .map((c) => (c.key === to ? { ...c, count: c.count + 1, leads: [card, ...c.leads] } : c));
}

/** ¿Pedir valor o motivo antes de mover? Ganado pide valor; perdido, motivo. */
export function moveNeeds(stage: Stage | undefined): 'value' | 'reason' | null {
    if (!stage) return null;
    return stage.kind === 'won' ? 'value' : stage.kind === 'lost' ? 'reason' : null;
}

/**
 * ¿Hay que preguntar algo antes de mover este lead? (0.84.0) Además del valor y el motivo, sacar uno ganado se confirma: su venta
 * deja de contar. De una etapa ganada a otra es la misma venta y pasa directo.
 */
export function moveAsks(lead: Pick<LeadRow, 'won_at'>, stage: Stage): boolean {
    if (lead.won_at !== null) return stage.kind !== 'won';
    return moveNeeds(stage) !== null;
}

/** Cuánto va pagado de un negocio que se paga por partes y cuánto falta (0.85.0); null si no ha pagado, o si ya pagó todo. */
export function partlyPaid(lead: { value: string | null; paid?: string | null }): { paid: string; due: string; ratio: number } | null {
    const [paid, value] = [Number(lead.paid ?? 0), Number(lead.value ?? 0)];
    return paid > 0 && value - paid >= 0.01 ? { paid: String(lead.paid), due: (value - paid).toFixed(2), ratio: paid / value } : null;
}

/**
 * Lo que se busca mientras se escribe (0.33.0, K14): vacío limpia la búsqueda y desde 2 letras busca (el hub busca por
 * el comienzo de las palabras del nombre, el teléfono completo o el correo). Con 1 letra, null: todavía no.
 */
export function leadSearchTerm(text: string): string | null {
    const v = text.trim().replace(/\s+/g, ' ');
    if (v === '') return '';
    return v.length >= 2 ? v.slice(0, 120) : null;
}

/**
 * Cuántos filtros de la hoja «Filtros» están puestos (la búsqueda va aparte, siempre a la vista). En el escritorio el
 * embudo queda a la vista junto a la búsqueda (0.59.0) y no cuenta: `withPipeline` en falso.
 */
export function activeLeadFilters(f: LeadFilters, withPipeline = true): number {
    return ([...(withPipeline ? (['pipeline'] as const) : []), 'owner', 'temperature', 'source', 'service', 'reason', 'idle'] as const).filter((k) => (f[k] ?? '') !== '').length;
}

/**
 * Las zonas de cierre que aparecen abajo mientras se arrastra una tarjeta (0.33.0, K9): las etapas ganadas y perdidas
 * del embudo, en su orden y sin la etapa donde ya está la tarjeta. Así se cierra un lead aunque esas columnas queden
 * fuera de la pantalla.
 */
export function closingZones<S extends Pick<Stage, 'key' | 'kind'>>(stages: S[], from: string | null): S[] {
    return stages.filter((s) => (s.kind === 'won' || s.kind === 'lost') && s.key !== from);
}

/**
 * Cuánto lleva un lead abierto sin que nadie le responda (desde que llegó): null si ya le respondieron o está cerrado.
 * Urgente pasada una hora (la meta de primera respuesta de los indicadores es 15 minutos).
 */
export function waitingFor(lead: Pick<LeadRow, 'first_response_at' | 'won_at' | 'lost_at' | 'created_at'>, now: number): { since: string; urgent: boolean } | null {
    if (lead.first_response_at !== null || lead.won_at !== null || lead.lost_at !== null || lead.created_at === null) return null;
    const since = Date.parse(lead.created_at);
    if (Number.isNaN(since)) return null;
    return { since: lead.created_at, urgent: now - since > 3_600_000 };
}

/**
 * ¿Ya pasó el día del próximo paso? (0.78.0) La persona elige un día, no una hora: vence cuando termina ese día en la
 * zona del negocio, no a la hora en que quedó guardado.
 */
export function nextStepOverdue(at: string | null, now: number, tz: string): boolean {
    return at !== null && localDate(at, tz) < localDate(new Date(now).toISOString(), tz);
}

/** Lo que sigue con un lead (0.92.0): su próximo paso o su próxima tarea, lo que toque antes. Un próximo paso es de un día; una tarea tiene su hora. */
export function upNext(lead: Pick<LeadRow, 'next_step' | 'next_step_at' | 'task'>): { step: string; at: string | null; hour: boolean } | null {
    const step = lead.next_step ? { step: lead.next_step, at: lead.next_step_at, hour: false } : null;
    const task = lead.task ? { step: lead.task.title, at: lead.task.due_at, hour: true } : null;
    if (step === null || task === null) return step ?? task;
    return task.at !== null && (step.at === null || Date.parse(task.at) < Date.parse(step.at)) ? task : step;
}

/** El día en corto para la tarjeta («25 dic»), donde no cabe entero (0.92.0): el año sale solo si es otro. */
export function shortDay(at: string, locale: string, tz: string, now: number): string {
    const other = localDate(at, tz).slice(0, 4) !== localDate(new Date(now).toISOString(), tz).slice(0, 4);
    return dateTimeFormat(locale, { day: 'numeric', month: 'short', ...(other ? { year: 'numeric' } : {}), timeZone: tz }).format(new Date(at));
}

/** Cuándo toca, en corto (0.92.0): de lo que es hoy a una hora, la hora; de lo demás, el día. */
export function shortWhen(at: string, hour: boolean, locale: string, tz: string, now: number): string {
    if (!hour || localDate(at, tz) !== localDate(new Date(now).toISOString(), tz)) return shortDay(at, locale, tz, now);
    return dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone: tz }).format(new Date(at));
}

/** Mañana (YYYY-MM-DD) en la zona del negocio: la fecha que propone una tarea nueva. */
export function tomorrowIn(tz: string, now: Date = new Date()): string {
    return addDays(localDate(now.toISOString(), tz), 1);
}

/** Cuántas tarjetas se ven por columna antes de «Ver más» (el tablero trae hasta 50 por etapa). */
export const BOARD_PAGE = 12;

/** La etapa que abre la lista del celular: la primera abierta con leads, si no la primera. */
export function firstBusyStage(columns: Pick<BoardColumn, 'key' | 'kind' | 'count'>[]): string | null {
    return (columns.find((c) => c.kind === 'open' && c.count > 0) ?? columns[0])?.key ?? null;
}

/** Duración legible de la primera respuesta: «4 min», «2 h 5 min», «3 d». */
export function duration(seconds: number | null): { unit: 'none' | 'sec' | 'min' | 'hm' | 'day'; a: number; b: number } {
    if (seconds === null) return { unit: 'none', a: 0, b: 0 };
    if (seconds < 60) return { unit: 'sec', a: seconds, b: 0 };
    const min = Math.round(seconds / 60);
    if (min < 60) return { unit: 'min', a: min, b: 0 };
    if (min < 60 * 24) return { unit: 'hm', a: Math.floor(min / 60), b: min % 60 };
    return { unit: 'day', a: Math.round(min / (60 * 24)), b: 0 };
}

/** Clave de etapa a partir de un nombre («Visita técnica» → «visita_tecnica»), única en la lista. */
export function stageKey(label: string, taken: string[]): string {
    const base =
        label
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '_')
            .replace(/^_+|_+$/g, '')
            .replace(/^[^a-z]+/, '')
            .slice(0, 28) || 'etapa';
    let key = base;
    let i = 2;
    while (taken.includes(key)) key = `${base}_${i++}`;
    return key;
}

/** Errores del editor de pipelines, con las mismas reglas que el servidor. */
export function pipelineErrors(name: string, stages: Stage[]): string[] {
    const errors: string[] = [];
    if (name.trim() === '') errors.push('name');
    if (stages.length < 3 || stages.length > 12) errors.push('count');
    const kinds = stages.map((s) => s.kind);
    if (!kinds.includes('open') || kinds.filter((k) => k === 'won').length !== 1 || kinds.filter((k) => k === 'lost').length !== 1) errors.push('kinds');
    if (stages.some((s) => s.label.trim() === '')) errors.push('labels');
    if (new Set(stages.map((s) => s.key)).size !== stages.length) errors.push('keys');
    return errors;
}

/** Lista escrita por la persona («Bogotá, Chía ; Cota») a valores limpios y sin repetir. */
export function parseList(text: string, max = 300): string[] {
    const out: string[] = [];
    for (const part of text.split(/[,;\n]/)) {
        const v = part.trim();
        if (v !== '' && !out.includes(v)) out.push(v);
    }
    return out.slice(0, max);
}

/** Cuántos datos de la ficha tienen valor. */
export function briefFilled(brief: Brief | null | undefined): number {
    return brief ? BRIEF_KEYS.filter((k) => (brief[k]?.value ?? null) !== null).length : 0;
}

/** Valores de la ficha para el formulario (vacío = sin dato). */
export function briefDraft(brief: Brief): Record<BriefKey, string> {
    return Object.fromEntries(BRIEF_KEYS.map((k) => [k, brief[k]?.value ?? ''])) as Record<BriefKey, string>;
}

/** Solo lo que la persona cambió: un campo vacío se manda como null (queda vacío a propósito). */
export function briefEdits(brief: Brief, draft: Record<BriefKey, string>): Partial<Record<BriefKey, string | null>> {
    const out: Partial<Record<BriefKey, string | null>> = {};
    for (const k of BRIEF_KEYS) {
        const next = draft[k].trim();
        const current = brief[k]?.value ?? '';
        if (next !== current) out[k] = next === '' ? null : next;
    }
    return out;
}

/** Cambio en puntos porcentuales con su signo: «+25», «−5», «0». */
export function signedPoints(points: number): string {
    const rounded = Math.round(points * 10) / 10;
    const text = String(Math.abs(rounded)).replace('.', ',');
    return rounded > 0 ? `+${text}` : rounded < 0 ? `−${text}` : '0';
}

/**
 * La franja de cifras arriba del tablero (0.61.0, a lo Pipedrive): cuántos leads hay en proceso y cuánto suman, cuántos
 * están quietos, cuántos se ganaron y cuánto, y cuántos se perdieron. Sale de los totales de cada columna (no de las
 * tarjetas cargadas), así que cuadra con lo que dice cada encabezado.
 */
export function boardSummary(columns: Pick<BoardColumn, 'kind' | 'count' | 'value' | 'stale'>[]): {
    open: number;
    openValue: number;
    stale: number;
    won: number;
    wonValue: number;
    lost: number;
} {
    const sum = { open: 0, openValue: 0, stale: 0, won: 0, wonValue: 0, lost: 0 };
    for (const col of columns) {
        const value = Number(col.value);
        if (col.kind === 'won') {
            sum.won += col.count;
            sum.wonValue += Number.isFinite(value) ? value : 0;
        } else if (col.kind === 'lost') {
            sum.lost += col.count;
        } else {
            sum.open += col.count;
            sum.openValue += Number.isFinite(value) ? value : 0;
            sum.stale += col.stale ?? 0;
        }
    }
    return sum;
}

/** Las señales del lead de ejemplo de «Así se calcula el puntaje» (0.61.0): visitó precios, dejó el formulario y escribió. */
export const EXAMPLE_SIGNALS = ['pricing_page', 'form', 'whatsapp_click', 'service_area'] as const;

/**
 * El puntaje de un lead de ejemplo con los puntos y umbrales que se están editando, para ver el efecto antes de
 * guardar: cada señal con sus puntos (las apagadas, en 0, no cuentan), el total (máximo 100) y la temperatura.
 */
export function scoreExample(points: Record<string, number>, thresholds: { warm: number; hot: number }): {
    lines: { signal: string; points: number }[];
    total: number;
    temperature: Temperature;
} {
    const lines = EXAMPLE_SIGNALS.map((signal) => ({ signal, points: Math.max(0, points[signal] ?? 0) })).filter((l) => l.points > 0);
    const total = Math.min(100, lines.reduce((sum, l) => sum + l.points, 0));
    const temperature: Temperature = total >= thresholds.hot ? 'hot' : total >= thresholds.warm ? 'warm' : 'cold';
    return { lines, total, temperature };
}

/** Los periodos de los ganados y perdidos (0.81.0), los del hub (`LeadController::CLOSED_PERIODS`). */
export const CLOSED_PERIODS = ['7', '30', '90', '365', 'all'] as const;
