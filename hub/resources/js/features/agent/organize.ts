import type { TFunction } from 'i18next';
import type { OrganizeOp, OrganizeSettings } from './types';

/*
 * «Ordenar el chat» (0.24.0, inteligencia.md §6.19): cuando atiende solo, el agente pone etiquetas de una lista, guarda en
 * la ficha del contacto lo que el cliente escribió, deja una nota interna para el equipo y cierra el chat cuando cumplió
 * su objetivo; desde la 0.46.0 también pasa al lead a la etapa siguiente del embudo. Se guarda en los ajustes del agente (`organize`, en el borrador que se publica) y vale para todos los
 * agentes. La forma y los topes son los de `ChatOrganizing` del hub. Lógica pura con pruebas (organize.test.ts).
 */

/** Los topes del hub: 20 etiquetas de hasta 32 letras (las de la bandeja) y 300 para cada «cuándo». */
export const ORGANIZE_LIMITS = { labels: 20, label: 32, when: 300 } as const;

/** De fábrica: todo apagado (el dueño elige qué hace). */
export function defaultOrganize(): OrganizeSettings {
    return {
        labels: { enabled: false, list: [] },
        fields: { enabled: false },
        notes: { enabled: false, when: null },
        close: { enabled: false, when: null },
        stage: { enabled: false },
    };
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

const text = (value: unknown): string => (typeof value === 'string' ? value : '');

/** Lo que manda el hub (o nada, uno de antes) → ajustes completos. Los textos se respetan tal cual (se están escribiendo). */
export function normalizeOrganize(raw: unknown): OrganizeSettings {
    const base = defaultOrganize();
    if (!isRecord(raw)) return base;
    const part = (key: string): Record<string, unknown> => (isRecord(raw[key]) ? raw[key] : {});
    const labels = part('labels');
    const list = Array.isArray(labels.list) ? labels.list.filter(isRecord).map((l) => ({ name: text(l.name), when: text(l.when) })) : [];
    const when = (p: Record<string, unknown>): string | null => (typeof p.when === 'string' ? p.when : null);
    return {
        labels: { enabled: labels.enabled === true, list },
        fields: { enabled: part('fields').enabled === true },
        notes: { enabled: part('notes').enabled === true, when: when(part('notes')) },
        close: { enabled: part('close').enabled === true, when: when(part('close')) },
        stage: { enabled: part('stage').enabled === true },
    };
}

/** Lo que se guarda: sin filas vacías ni etiquetas repetidas (sin importar mayúsculas), con los textos limpios. */
export function organizePayload(o: OrganizeSettings): OrganizeSettings {
    const seen = new Set<string>();
    const list: OrganizeSettings['labels']['list'] = [];
    for (const row of o.labels.list) {
        const name = row.name.trim().replace(/\s+/g, ' ');
        const key = name.toLocaleLowerCase('es');
        if (name === '' || seen.has(key)) continue;
        seen.add(key);
        list.push({ name, when: row.when.trim() });
    }
    const when = (w: string | null): string | null => w?.trim() || null;
    return {
        labels: { enabled: o.labels.enabled, list },
        fields: { enabled: o.fields.enabled },
        notes: { enabled: o.notes.enabled, when: when(o.notes.when) },
        close: { enabled: o.close.enabled, when: when(o.close.when) },
        stage: { enabled: o.stage.enabled },
    };
}

/** Lo que el hub no va a aceptar, por ruta (`labels.list`, `labels.list.0.name`…), con la clave del texto en `agent.organize.problems`. */
export function organizeProblems(o: OrganizeSettings): Record<string, { key: string; values?: Record<string, number | string> }> {
    const out: Record<string, { key: string; values?: Record<string, number | string> }> = {};
    const rows = o.labels.list.filter((l) => l.name.trim() !== '' || l.when.trim() !== '');
    if (o.labels.enabled && !rows.some((l) => l.name.trim() !== '')) out['labels.list'] = { key: 'noLabels' };
    else if (rows.length > ORGANIZE_LIMITS.labels) out['labels.list'] = { key: 'tooMany', values: { max: ORGANIZE_LIMITS.labels } };
    const seen = new Set<string>();
    o.labels.list.forEach((l, i) => {
        const name = l.name.trim();
        const path = `labels.list.${String(i)}`;
        if (name === '' && l.when.trim() !== '') out[`${path}.name`] = { key: 'required' };
        else if (name.length > ORGANIZE_LIMITS.label) out[`${path}.name`] = { key: 'tooLong', values: { max: ORGANIZE_LIMITS.label } };
        else if (name !== '' && seen.has(name.toLocaleLowerCase('es'))) out[`${path}.name`] = { key: 'repeated' };
        if (name !== '') seen.add(name.toLocaleLowerCase('es'));
        if (l.when.trim().length > ORGANIZE_LIMITS.when) out[`${path}.when`] = { key: 'tooLong', values: { max: ORGANIZE_LIMITS.when } };
    });
    for (const k of ['notes', 'close'] as const) {
        if ((o[k].when ?? '').trim().length > ORGANIZE_LIMITS.when) out[`${k}.when`] = { key: 'tooLong', values: { max: ORGANIZE_LIMITS.when } };
    }
    return out;
}

/** ¿Ordena algo? (lo mismo que `ChatOrganizing::anyOn`: si nada está prendido, el agente no tiene estas herramientas) */
export function organizesSomething(o: OrganizeSettings): boolean {
    return (o.labels.enabled && o.labels.list.some((l) => l.name.trim() !== '')) || o.fields.enabled || o.notes.enabled || o.close.enabled || o.stage.enabled;
}

/** Las partes prendidas, para el resumen («Pone etiquetas · Llena datos»). */
export function organizeParts(o: OrganizeSettings): ('labels' | 'fields' | 'notes' | 'close' | 'stage')[] {
    return (['labels', 'fields', 'notes', 'close', 'stage'] as const).filter((k) => (k === 'labels' ? o.labels.enabled && o.labels.list.some((l) => l.name.trim() !== '') : o[k].enabled));
}

/** Un valor guardado en palabras (sí/no con texto). */
function valueText(t: TFunction, value: string | number | boolean | undefined): string {
    if (typeof value === 'boolean') return value ? t('agent.organize.ops.yes') : t('agent.organize.ops.no');
    return value === undefined ? '' : String(value);
}

/**
 * Cada cosa que el agente ordenó (o habría ordenado en «Pruébalo») en una línea. Las etiquetas del mismo turno van
 * juntas; un cierre que no se hizo dice por qué.
 */
export function organizeLines(ops: readonly OrganizeOp[] | undefined, t: TFunction): string[] {
    if (!ops || ops.length === 0) return [];
    const lines: string[] = [];
    const labels = ops.flatMap((o) => (o.kind === 'label' ? (o.labels ?? (o.label ? [o.label] : [])) : []));
    if (labels.length > 0) lines.push(t('agent.organize.ops.labels', { list: labels.join(', ') }));
    for (const o of ops) {
        if (o.kind === 'field') {
            const name = o.label ?? o.key;
            lines.push(o.value !== undefined ? t('agent.organize.ops.field', { name, value: valueText(t, o.value) }) : t('agent.organize.ops.fieldNoValue', { name }));
        } else if (o.kind === 'note') {
            lines.push(o.text ? t('agent.organize.ops.note', { text: o.text }) : t('agent.organize.ops.noteNoText'));
        } else if (o.kind === 'close') {
            const reason = o.reason?.trim() ? o.reason.trim() : null;
            if (o.skipped) lines.push(t('agent.organize.ops.closeSkipped', { why: t(`agent.organize.ops.skipped.${o.skipped}`) }));
            else if (o.result) lines.push(t(reason ? 'agent.organize.ops.closeAs' : 'agent.organize.ops.closeAsNoReason', { result: o.result, reason: reason ?? '' }));
            else lines.push(reason ? t('agent.organize.ops.close', { reason }) : t('agent.organize.ops.closeNoReason'));
        } else if (o.kind === 'stage') {
            const stage = o.label ?? o.to;
            const reason = o.reason?.trim() ? o.reason.trim() : null;
            if (o.skipped) lines.push(t(`agent.organize.ops.stageSkipped.${o.skipped}`, { stage }));
            else lines.push(reason ? t('agent.organize.ops.stage', { stage, reason }) : t('agent.organize.ops.stageNoReason', { stage }));
        }
    }
    return lines;
}

/** «Ver cambios» al publicar: lo que cambia de «Ordenar el chat» en frases (solo las partes que llegan). */
export function organizeChangeText(t: TFunction, value: unknown): string {
    if (!isRecord(value)) return t('agent.publish.empty');
    const o = normalizeOrganize(value);
    const state = (on: boolean) => t(on ? 'agent.organize.change.on' : 'agent.organize.change.off');
    const lines: string[] = [];
    if (isRecord(value.labels)) {
        const names = o.labels.list.map((l) => (l.when.trim() ? `${l.name} (${l.when.trim()})` : l.name)).join(', ');
        lines.push(`${t('agent.organize.labels.title')}: ${o.labels.enabled && names !== '' ? names : state(false)}`);
    }
    if (isRecord(value.fields)) lines.push(`${t('agent.organize.fields.title')}: ${state(o.fields.enabled)}`);
    if (isRecord(value.stage)) lines.push(`${t('agent.organize.stage.title')}: ${state(o.stage.enabled)}`);
    for (const k of ['notes', 'close'] as const) {
        if (!isRecord(value[k])) continue;
        const when = o[k].when?.trim();
        lines.push(`${t(`agent.organize.${k}.title`)}: ${state(o[k].enabled)}${o[k].enabled && when ? ` · ${when}` : ''}`);
    }
    return lines.length > 0 ? lines.join('\n') : t('agent.publish.empty');
}
