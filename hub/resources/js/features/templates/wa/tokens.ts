import type { VariableGroup } from '../api';

/*
 * Los datos de un WhatsApp como fichas legibles (0.28.0, revisión M9): en el editor se escribe «[Nombre del cliente]»
 * y se guarda «{{ contacto.nombre | default: 'hola' }}». Lógica pura con pruebas (tokens.test.ts).
 */

export interface WaToken {
    label: string;
    expr: string;
    example: string;
}

const EXPR = /\{\{[\s\S]*?\}\}/g;
const TOKEN = /\[([^[\]\n]{1,80})\]/g;

/** La expresión sin espacios de más dentro de las llaves, para comparar. */
export function normExpr(expr: string): string {
    const m = /^\{\{\s*([\s\S]*?)\s*\}\}$/.exec(expr.trim());
    return m ? `{{ ${(m[1] ?? '').replace(/\s+/g, ' ')} }}` : expr.trim();
}

/** `{{ contacto.nombre | default: 'hola' }}` → `contacto.nombre`. */
export function exprPath(expr: string): string {
    const m = /^\{\{\s*([a-z_]+(?:\.[a-z_]+)*)/i.exec(expr.trim());
    return m?.[1] ?? '';
}

function unique(label: string, taken: Set<string>): string {
    let candidate = label;
    for (let i = 2; taken.has(candidate); i++) candidate = `${label} ${i}`;
    taken.add(candidate);
    return candidate;
}

/**
 * Los datos del catálogo con un nombre único cada uno (sin las listas de `{% for %}`, que Meta no acepta).
 * `friendly` cambia el nombre de algunas expresiones (p. ej. «Nombre del cliente»); un nombre repetido lleva su grupo.
 */
export function buildDictionary(groups: VariableGroup[], friendly: Record<string, string> = {}): WaToken[] {
    const counts = new Map<string, number>();
    const items = groups.flatMap((g) => g.items.filter((i) => !i.expr.includes('{%')).map((i) => ({ group: g.label, item: i })));
    for (const { item } of items) {
        const base = friendly[exprPath(item.expr)] ?? item.label;
        counts.set(base, (counts.get(base) ?? 0) + 1);
    }
    const taken = new Set<string>();
    return items.map(({ group, item }) => {
        const base = friendly[exprPath(item.expr)] ?? item.label;
        const label = (counts.get(base) ?? 0) > 1 ? `${base} · ${group}` : base;
        return { label: unique(label, taken), expr: normExpr(item.expr), example: item.example };
    });
}

/**
 * Suma al diccionario las expresiones del texto que no están en el catálogo (p. ej. otro respaldo del nombre), con el
 * nombre de su dato si se conoce, así siempre se vuelve a la misma expresión. Si el texto usa ese dato de una sola manera, se
 * llama igual que en el catálogo (0.84.0): «[Nombre del cliente 2]» solo sale si de verdad hay dos distintos.
 */
export function extendDictionary(dict: WaToken[], liquid: string): WaToken[] {
    const out = [...dict];
    const taken = new Set(out.map((d) => d.label));
    const used = new Set((liquid.match(EXPR) ?? []).map(normExpr));
    for (const expr of used) {
        if (out.some((d) => d.expr === expr)) continue;
        const i = out.findIndex((d) => exprPath(d.expr) === exprPath(expr));
        const same = out[i];
        if (same && !used.has(same.expr)) out[i] = { ...same, expr };
        else out.push({ label: unique(same?.label ?? (exprPath(expr) || expr), taken), expr, example: same?.example ?? '' });
    }
    return out;
}

/** La ficha de un dato del selector: la misma expresión o, si el texto ya usa ese dato con otro respaldo, la que tiene. */
export function findToken(dict: WaToken[], expr: string): WaToken | undefined {
    const norm = normExpr(expr);
    return dict.find((d) => d.expr === norm) ?? dict.find((d) => exprPath(norm) !== '' && exprPath(d.expr) === exprPath(norm));
}

/** Liquid → texto con fichas. Lo que no está en el diccionario queda tal cual. */
export function toTokens(liquid: string, dict: WaToken[]): string {
    return liquid.replace(EXPR, (raw) => {
        const found = dict.find((d) => d.expr === normExpr(raw));
        return found ? `[${found.label}]` : raw;
    });
}

/** Texto con fichas → Liquid. Un «[…]» que no es un dato queda como texto. */
export function toLiquid(text: string, dict: WaToken[]): string {
    return text.replace(TOKEN, (whole, label: string) => dict.find((d) => d.label === label)?.expr ?? whole);
}

/** Los datos que usa el texto, en orden y sin repetir. */
export function usedTokens(text: string, dict: WaToken[]): WaToken[] {
    const out: WaToken[] = [];
    for (const m of text.matchAll(TOKEN)) {
        const found = dict.find((d) => d.label === m[1]);
        if (found && !out.includes(found)) out.push(found);
    }
    return out;
}

/** El texto con el ejemplo de cada dato (la burbuja mientras llega la vista previa del hub). */
export function sampleText(text: string, dict: WaToken[]): string {
    return text.replace(TOKEN, (whole, label: string) => {
        const found = dict.find((d) => d.label === label);
        return found ? found.example || found.label : whole;
    });
}

export type WaIssue = 'empty' | 'long' | 'starts' | 'ends' | 'adjacent' | 'loop';

/** Lo que Meta rechazaría sin mirar más (el hub revisa lo mismo al enviar): para avisarlo mientras se escribe. */
export function waIssues(liquid: string): WaIssue[] {
    const text = liquid.trim();
    if (text === '') return ['empty'];
    const issues: WaIssue[] = [];
    if (text.includes('{%')) issues.push('loop');
    if (text.length > 1024) issues.push('long');
    if (/^\{\{/.test(text)) issues.push('starts');
    if (/\}\}[\s.!?¡¿,;:]*$/.test(text)) issues.push('ends');
    if (/\}\}\s*\{\{/.test(text)) issues.push('adjacent');
    return issues;
}

/** Inserta una ficha donde está el cursor, con un espacio si hace falta. */
export function insertToken(text: string, start: number, end: number, label: string): { value: string; caret: number } {
    const before = text.slice(0, start);
    const after = text.slice(end);
    const pad = before !== '' && !/\s$/.test(before) ? ' ' : '';
    const token = `${pad}[${label}]`;
    return { value: before + token + after, caret: before.length + token.length };
}

/** El cuerpo de la IA con `{{n}}` cuando le faltó el dato de alguna variable: «[lo que significa]» para elegirlo. */
export function bracketMeanings(body: string, variables: { index: number; meaning: string }[]): string {
    return body.replace(/\{\{\s*(\d+)\s*\}\}/g, (whole, n: string) => {
        const v = variables.find((x) => x.index === Number(n));
        return v ? `[${v.meaning}]` : whole;
    });
}
