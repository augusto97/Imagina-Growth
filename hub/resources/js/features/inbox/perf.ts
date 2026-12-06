/*
 * Qué tan rápida se siente la bandeja (0.19.0, competencia-experiencia.md §3 #30): abrir un chat, cambiar de chat y
 * enviar se miden en el navegador con `performance.mark/measure` contra 100 ms (lo que se siente instantáneo). Se guardan
 * las últimas mediciones de esta pestaña (nunca salen del navegador) y el diagnóstico de la bandeja las resume.
 */

export type PerfKind = 'open' | 'switch' | 'send';
export const PERF_KINDS: readonly PerfKind[] = ['open', 'switch', 'send'];
/** La meta: por debajo se siente instantáneo. */
export const PERF_BUDGET_MS = 100;
const KEEP = 50;

export interface PerfSummary {
    kind: PerfKind;
    count: number;
    p50: number | null;
    p95: number | null;
    /** Cuántas pasaron de la meta. */
    over: number;
    ok: boolean | null;
}

/** El percentil (redondeado al ms) de una lista de duraciones. */
export function percentile(values: readonly number[], p: number): number | null {
    if (values.length === 0) return null;
    const sorted = [...values].sort((a, b) => a - b);
    const index = Math.min(sorted.length - 1, Math.max(0, Math.ceil((p / 100) * sorted.length) - 1));
    return Math.round(sorted[index] ?? 0);
}

export function summarize(kind: PerfKind, values: readonly number[], budget = PERF_BUDGET_MS): PerfSummary {
    const p95 = percentile(values, 95);
    return {
        kind,
        count: values.length,
        p50: percentile(values, 50),
        p95,
        over: values.filter((v) => v > budget).length,
        ok: p95 === null ? null : p95 <= budget,
    };
}

const samples: Record<PerfKind, number[]> = { open: [], switch: [], send: [] };
const pending = new Map<string, { kind: PerfKind; mark: string }>();
let seq = 0;

function canMeasure(): boolean {
    return typeof performance !== 'undefined' && typeof performance.mark === 'function' && typeof performance.measure === 'function';
}

/** Empieza a medir (`key`: el chat, o el mensaje que se envía). Una medición nueva con la misma llave reemplaza la anterior. */
export function perfStart(kind: PerfKind, key: string): void {
    if (!canMeasure()) return;
    const mark = `igr-inbox-${kind}-${++seq}`;
    performance.mark(mark);
    pending.set(key, { kind, mark });
}

/** Termina la medición de esa llave en el siguiente cuadro pintado (lo que de verdad ve la persona). */
export function perfEnd(key: string): void {
    const started = pending.get(key);
    if (!started) return;
    pending.delete(key);
    const finish = () => {
        try {
            const m = performance.measure(`igr-inbox-${started.kind}`, started.mark);
            record(started.kind, m.duration);
        } catch {
            // Sin la marca (se limpió el buffer): no se cuenta.
        } finally {
            performance.clearMarks(started.mark);
        }
    };
    if (typeof requestAnimationFrame === 'function') requestAnimationFrame(() => finish());
    else finish();
}

export function record(kind: PerfKind, duration: number): void {
    if (!Number.isFinite(duration) || duration < 0) return;
    const list = samples[kind];
    list.push(duration);
    if (list.length > KEEP) list.splice(0, list.length - KEEP);
}

/** Lo medido en esta pestaña, por tipo. */
export function perfSummaries(): PerfSummary[] {
    return PERF_KINDS.map((kind) => summarize(kind, samples[kind]));
}

/** Solo para las pruebas. */
export function resetPerf(): void {
    for (const kind of PERF_KINDS) samples[kind].length = 0;
    pending.clear();
}
