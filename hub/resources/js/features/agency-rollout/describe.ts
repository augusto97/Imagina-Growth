import type { TFunction } from 'i18next';
import { settingChangeText } from '@/features/agent/changeText';
import { eventLabel, triggerText } from '@/features/flows/catalog';
import { describeNode } from '@/features/flows/builder/describe';
import { messageParts } from '@/features/flows/builder/messagePreview';
import { completeGroup } from '@/features/flows/definition';
import type { FlowOptions, Goal, GraphNode, Trigger } from '@/features/flows/types';
import { describeTargeting, rulesSentence } from '@/features/onsite/rules';
import type { Targeting, WidgetKind } from '@/features/onsite/types';
import { describe as describeSegment } from '@/features/segments/humanize';
import type { Condition, Group } from '@/features/segments/types';
import type { ChangedPart } from './types';

/*
 * El antes y el después de algo que cambia, con las mismas palabras de su editor (0.94.0): el hub dice qué es («Cambia la espera antes del
 * mensaje 2») y aquí se lee cómo está y cómo queda. Un grupo o un mensaje ya viene por su nombre. Lo que esta pantalla no conoce se queda en la
 * frase: nunca sale una clave técnica.
 */

/** Los ajustes del agente que su estudio sabe decir opción por opción. */
const SETTINGS = ['personality', 'handoff_rules', 'skills', 'review', 'organize'];

const TARGETING: Targeting = {
    trigger: { type: 'immediate', value: null },
    pages: { include: [], exclude: [] },
    page_types: [],
    devices: [],
    new_visitors: null,
    utm: {},
    referral: false,
    countries: [],
    segments: [],
    cart_value_min: null,
    hide_for_subscribers: false,
    frequency: { max_views: 0, cooldown_days: 0 },
};

function read(t: TFunction, row: ChangedPart, value: unknown): string {
    switch (row.show) {
        case 'text':
            return messageParts(t, String(value))
                .map((part) => (part.kind === 'var' ? `[${part.label}]` : part.text))
                .join('');
        case 'setting':
            return SETTINGS.includes(row.kind ?? '') ? settingChangeText(t, row.kind ?? '', value, row.fields) : '';
        case 'step': {
            const { type, config } = value as Pick<GraphNode, 'type'> & Partial<GraphNode>;
            const node = describeNode(t, { id: row.key, type, config: config ?? {} }, { options: undefined });
            if (node.title === type) return '';
            // El texto de un mensaje va en su propia fila: aquí, solo lo que hace el paso.
            const lines = type.startsWith('send_') && type !== 'send_push' ? node.details : [node.summary || node.title, node.message ?? '', ...node.details];
            return lines.filter((line) => line !== '').join(' · ');
        }
        case 'trigger': {
            const trigger = value as Trigger;
            const group = trigger.type === 'segment' ? trigger.segment_id : null;
            return triggerText(t, trigger, group === null ? undefined : ({ segments: [{ id: group, name: group }] } as unknown as FlowOptions));
        }
        case 'goal': {
            const event = (value as Goal).event;
            const label = eventLabel(t, event);
            return label === event ? '' : label;
        }
        case 'rule': {
            const rule = value as Condition | Group;
            return describeSegment(t, 'conditions' in rule ? completeGroup(rule) : rule);
        }
        case 'targeting': {
            const own = value as Partial<Targeting>;
            const rules = { ...TARGETING, ...own, pages: { ...TARGETING.pages, ...own.pages }, frequency: { ...TARGETING.frequency, ...own.frequency } };
            const named = { segments: rules.segments.map((name) => ({ id: name, name })) } as Parameters<typeof describeTargeting>[3];
            return rulesSentence(describeTargeting((row.kind ?? 'popup') as WidgetKind, rules, t, named));
        }
        case 'none':
            return '';
    }
}

/** Un valor sin nombre en esta versión de la app: i18n devuelve la clave tal cual. */
const RAW_KEY = /\b(?:flows|agent|onsite|segments|campaigns|loyalty)\.\w+(?:\.\w+)*/;

export interface Sides {
    before: string | null;
    after: string | null;
}

/** Cómo está y cómo queda; los dos nulos si no hay nada que mostrar aparte de la frase. */
export function sides(t: TFunction, row: ChangedPart): Sides {
    const say = (value: unknown): string | null => {
        if (value === null || value === undefined) return null;
        try {
            const text = read(t, row, value).trim();
            return text === '' || (row.show !== 'text' && RAW_KEY.test(text)) ? null : text;
        } catch {
            return null; // algo de otra versión que esta pantalla no sabe leer
        }
    };
    const out = { before: say(row.before), after: say(row.after) };
    return out.before === out.after ? { before: null, after: null } : out;
}

/** Con textos largos (un correo), solo lo que rodea a lo que cambia: el resto se ve en su editor. */
export const AROUND = 70;

export function near<T extends { text: string; changed: boolean }>(parts: T[]): T[] {
    return parts.map((part, i) => {
        if (part.changed || part.text.length <= AROUND * 2 + 20) return part;
        const head = i === 0 ? '' : part.text.slice(0, AROUND).trimEnd();
        const tail = i === parts.length - 1 ? '' : part.text.slice(-AROUND).trimStart();
        return { ...part, text: `${head}${head === '' ? '' : ' '}…${tail === '' ? '' : ' '}${tail}` };
    });
}

/** En un kit, los cambios de cada pieza bajo su nombre. La que se agrega o se quita entera ya lo dice en su frase. */
export function byPiece(rows: ChangedPart[]): { piece: string | null; rows: ChangedPart[] }[] {
    const kit = new Set(rows.map((r) => r.unit ?? '')).size > 1;
    const out: { unit: string; piece: string | null; rows: ChangedPart[] }[] = [];
    for (const row of rows) {
        const whole = row.group === 'piece';
        const unit = !kit ? '' : whole ? '*' : (row.unit ?? '');
        const last = out.find((g) => g.unit === unit);
        if (last) last.rows.push(row);
        else out.push({ unit, piece: kit && !whole ? (row.piece ?? null) : null, rows: [row] });
    }
    // Las piezas enteras van al final: primero, qué cambia en las que ya tienen.
    return out.sort((a, b) => Number(a.unit === '*') - Number(b.unit === '*')).map(({ piece, rows: list }) => ({ piece, rows: list }));
}
