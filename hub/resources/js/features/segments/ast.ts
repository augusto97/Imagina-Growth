import type { ChatCondition, Condition, ConditionType, Group, Node, Window } from './types';
import { isGroup } from './types';

/*
 * Edición inmutable del AST: cada nodo se ubica por su ruta de índices
 * dentro de `conditions` (la raíz es []).
 */

export type Path = number[];

export const MAX_DEPTH = 4;

export function emptyGroup(op: Group['op'] = 'and'): Group {
    return { op, conditions: [] };
}

export function defaultCondition(type: ConditionType): Condition {
    switch (type) {
        case 'attribute':
            return { type: 'attribute', field: 'city', operator: 'in', value: [] };
        case 'purchase':
            return { type: 'purchase', scope: 'any', ids: [], operator: 'count_gte', value: 1, window: { kind: 'last_days', days: 90 } };
        case 'event':
            return { type: 'event', event: 'product.viewed', filters: [], measure: 'events', operator: 'count_gte', value: 1, window: { kind: 'last_days', days: 30 } };
        case 'cart':
            return { type: 'cart', operator: 'abandoned', window: { kind: 'last_days', days: 7 } };
        case 'prediction':
            return { type: 'prediction', field: 'rfm_segment', operator: 'in', value: [] };
        case 'consent':
            return { type: 'consent', channel: 'whatsapp', purpose: 'marketing', status: 'granted' };
        case 'segment':
            return { type: 'segment', segment_id: '', operator: 'in' };
        case 'messaging':
            return { type: 'messaging', action: 'clicked', channel: 'any', kind: 'marketing', operator: 'ever', window: { kind: 'last_days', days: 30 } };
        case 'loyalty':
            return { type: 'loyalty', field: 'points_balance', operator: 'gte', value: 500 };
        case 'lead':
            return { type: 'lead', field: 'has_open_lead', operator: 'is_true' };
        case 'service':
            return { type: 'service', field: 'has_upcoming', operator: 'is_true' };
        case 'case':
            return { type: 'case', field: 'has_open', operator: 'is_true' };
        case 'chat':
            return { type: 'chat', field: 'wrote', channel: 'any', operator: 'ever', window: { kind: 'last_days', days: 30 } };
    }
}

/** La condición de chats al cambiar de dato (0.32.0, K5), con el operador y el valor que le tocan. */
export function chatCondition(field: ChatCondition['field'], maxDays = 90): ChatCondition {
    switch (field) {
        case 'wrote':
            return defaultCondition('chat') as ChatCondition;
        case 'intent':
            return { type: 'chat', field, operator: 'in', value: ['purchase'], window: { kind: 'last_days', days: 30 } };
        case 'topic':
            return { type: 'chat', field, operator: 'in', value: [], window: { kind: 'last_days', days: 30 } };
        case 'label':
            return { type: 'chat', field, operator: 'contains_any', value: [] };
        case 'ai_attended':
            return { type: 'chat', field, operator: 'is_true', window: { kind: 'last_days', days: 30 } };
        case 'rating':
            return { type: 'chat', field, operator: 'lte', value: 2, window: { kind: 'last_days', days: 30 } };
        case 'asked_no_purchase':
            return { type: 'chat', field, operator: 'days', value: Math.min(7, maxDays) };
        case 'outcome':
            return { type: 'chat', field, operator: 'in', value: [], window: { kind: 'last_days', days: 90 } };
    }
}

export function getAt(root: Group, path: Path): Node | undefined {
    let node: Node | undefined = root;
    for (const i of path) {
        if (node === undefined || !isGroup(node)) {
            return undefined;
        }
        node = node.conditions[i];
    }
    return node;
}

/** Reemplaza el nodo en `path` por lo que devuelva `fn`. */
export function updateAt(root: Group, path: Path, fn: (node: Node) => Node): Group {
    if (path.length === 0) {
        const next = fn(root);
        return isGroup(next) ? next : root;
    }
    const [head, ...rest] = path;
    return {
        ...root,
        conditions: root.conditions.map((child, i) => {
            if (i !== head) {
                return child;
            }
            if (rest.length === 0) {
                return fn(child);
            }
            return isGroup(child) ? updateAt(child, rest, fn) : child;
        }),
    };
}

export function removeAt(root: Group, path: Path): Group {
    if (path.length === 0) {
        return root;
    }
    const parentPath = path.slice(0, -1);
    const index = path[path.length - 1] ?? -1;
    return updateAt(root, parentPath, (parent) => (isGroup(parent) ? { ...parent, conditions: parent.conditions.filter((_, i) => i !== index) } : parent));
}

export function appendTo(root: Group, path: Path, node: Node): Group {
    return updateAt(root, path, (target) => (isGroup(target) ? { ...target, conditions: [...target.conditions, node] } : target));
}

export function depthOf(path: Path): number {
    return path.length + 1;
}

export function countConditions(node: Node): number {
    return isGroup(node) ? node.conditions.reduce((n, child) => n + countConditions(child), 0) : 1;
}

/** Quita grupos vacíos y condiciones incompletas antes de pedir la vista previa. */
export function prune(group: Group): Group {
    return {
        ...group,
        conditions: group.conditions
            .map((child) => (isGroup(child) ? prune(child) : child))
            .filter((child) => (isGroup(child) ? child.conditions.length > 0 : isComplete(child))),
    };
}

export function isComplete(c: Condition): boolean {
    switch (c.type) {
        case 'attribute':
        case 'prediction':
            return hasValue(c.operator, c.value);
        case 'purchase':
            if ('scope' in c) {
                return ['any', 'coupon'].includes(c.scope) || c.ids.length > 0;
            }
            return hasValue(c.operator, c.value);
        case 'event':
            return c.event !== '' && c.filters.every((f) => (Array.isArray(f.value) ? f.value.length > 0 : f.value !== ''));
        case 'segment':
            return c.segment_id !== '';
        case 'messaging':
            return c.action === 'engagement' ? hasValue(c.operator, c.value) : true;
        case 'loyalty':
        case 'lead':
        case 'service':
        case 'case':
            return hasValue(c.operator, c.value);
        case 'chat':
            if (c.field === 'wrote' || c.field === 'ai_attended') {
                return c.field === 'ai_attended' || ['ever', 'never'].includes(c.operator) || typeof c.value === 'number';
            }
            if (c.field === 'asked_no_purchase') {
                return typeof c.value === 'number' && c.value >= 1;
            }
            return hasValue(c.operator, c.value);
        default:
            return true;
    }
}

const NO_VALUE = ['is_set', 'is_not_set', 'this_month', 'is_true', 'is_false'];

function hasValue(operator: string, value: unknown): boolean {
    if (NO_VALUE.includes(operator)) {
        return true;
    }
    if (Array.isArray(value)) {
        return value.length > 0 && value.every((v) => v !== '' && v !== null);
    }
    return value !== undefined && value !== null && value !== '';
}

export function windowLabelKey(w: Window | undefined): string {
    return `segments.window.${w?.kind ?? 'ever'}`;
}
