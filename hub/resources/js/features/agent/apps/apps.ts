import type { ActionDown, ActionKind, ActionPermission, AgentAction } from '../actions';

/*
 * Otras apps conectadas con un enlace para que el agente use lo que saben hacer (0.90.0, docs/diseno/conexiones-abiertas.md §4): lo que manda el
 * hub (`AppView`) y la lógica pura de la pantalla, con pruebas (apps.test.ts). Lo que dice la app (`about`, los datos) es texto ajeno: se le muestra
 * a la persona como algo que dice la app, nunca como algo nuestro.
 */

export const APP_LIMITS = { name: 60, tool: 60, when: 600, label: 60, value: 500, link: 4000, header: 64 } as const;
/** Cuántas herramientas de cada grupo se ven de una vez (una app puede traer cientos). */
export const TOOLS_SHOWN = 20;

/** Las que un negocio pega más seguido, con sus pasos; cualquier otra sirve igual. */
export const APP_SERVICES = ['zapier', 'make', 'n8n', 'notion', 'other'] as const;
export type AppService = (typeof APP_SERVICES)[number];
export type AppStatus = 'on' | 'login' | 'down';
/** Quién pone un dato: el agente, la ficha del cliente (su teléfono, su correo o su nombre) o siempre lo mismo. */
export const FILLS = ['agent', 'phone', 'email', 'name', 'fixed'] as const;
export type Fill = (typeof FILLS)[number];

export interface AgentAppSummary {
    id: string;
    name: string;
    service: AppService;
    /** Lo único que se ve del enlace. */
    host: string;
    auth: 'none' | 'key' | 'login';
    status: AppStatus;
    problem: string | null;
    /** Qué pasó y qué hacer, en palabras (lo arma el hub). */
    problem_text: string | null;
    problem_at: string | null;
    checked_at: string | null;
    tools_count: number;
    /** false: la lista era tan larga que no llegó entera. */
    tools_complete: boolean;
    on: number;
    /** En pausa porque la app las cambió. */
    changed: number;
}

export interface AppField {
    key: string;
    label: string;
    type: string;
    type_text: string;
    required: boolean;
    about: string | null;
    options: string[];
    /** Puede salir de la ficha del cliente. */
    from_contact: boolean;
    /** Puede ir siempre igual. */
    fixable: boolean;
}

export interface ToolChangeRow {
    what: string;
    title: string;
    before: string | null;
    after: string | null;
}

/** Cómo quedó la que alguien prendió. */
export interface ToolAction {
    id: string;
    on: boolean;
    name: string;
    when: string;
    kind: ActionKind;
    permission: ActionPermission;
    labels: Record<string, string>;
    fill: Record<string, { from: Fill; value?: unknown }>;
    /** Lo que cambió desde que se prendió; `name`: cómo se llama ahora, si le cambiaron el nombre. */
    change: { at: string | null; rows: ToolChangeRow[]; name: string | null } | null;
    down: ActionDown | null;
    uses_30d: number;
    last_used_at: string | null;
}

export interface AppTool {
    /** Alguien la prendió y la app ya no la tiene. */
    gone: boolean;
    name: string;
    title: string;
    about: string | null;
    /** Lo que **dice** la app (null: no dice): sirve para proponer, no para decidir. */
    reads: boolean | null;
    destroys: boolean | null;
    /** Para saber si cambió mientras alguien la miraba. */
    hash: string;
    why: 'files' | 'too_many' | 'shape' | 'name' | null;
    why_text: string | null;
    /** Datos que pide además de los que leemos. */
    more: number;
    fields: AppField[];
    proposal: { name: string; when: string | null; kind: ActionKind; permission: ActionPermission; fill: Record<string, Fill> };
    action: ToolAction | null;
}

export interface AgentAppDetail extends AgentAppSummary {
    tools: AppTool[];
}

export interface AppsLimits {
    apps: number;
    connected: number;
    tools: number;
    on: number;
}

export interface AppsResponse {
    apps: AgentAppSummary[];
    limits: AppsLimits;
    /** El proveedor de IA no aceptó una de estas herramientas y se le ofrecen de otra forma: puede equivocarse más. */
    loose: boolean;
}

/** Lo que falta para conectar: entrar con la cuenta o una clave. */
export interface AppNeeds {
    needs: 'login' | 'key';
    service: AppService;
    name: string;
    host: string;
}

/* ---- La lista de lo que sabe hacer ---- */

const plain = (text: string | null | undefined): string =>
    (text ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase('es');

export interface ToolGroups {
    /** Cambiaron en la app: están en pausa hasta que alguien las revise. */
    review: AppTool[];
    on: AppTool[];
    off: AppTool[];
    /** Las que el agente no puede usar, con su motivo. */
    unusable: AppTool[];
}

const needsReview = (t: AppTool): boolean => t.action !== null && !t.action.on && t.action.change !== null;

/** Las herramientas en el orden en que importan, las que coinciden con lo que se busca. */
export function toolGroups(tools: readonly AppTool[], query = ''): ToolGroups {
    const wanted = plain(query).trim();
    // La que quedó con otro nombre ya se ve en su aviso.
    const renamed = new Set(tools.filter(needsReview).flatMap((t) => t.action?.change?.name ?? []));
    const groups: ToolGroups = { review: [], on: [], off: [], unusable: [] };
    for (const tool of tools) {
        if (wanted !== '' && ![tool.title, tool.name, tool.about, tool.action?.name].some((text) => plain(text).includes(wanted))) continue;
        if (needsReview(tool)) groups.review.push(tool);
        else if (tool.action?.on) groups.on.push(tool);
        else if (tool.gone || tool.why !== null) groups.unusable.push(tool);
        else if (!renamed.has(tool.name)) groups.off.push(tool);
    }
    return groups;
}

/** La que ahora ocupa su lugar, si la app le cambió el nombre. */
export function renamedTo(tool: AppTool, tools: readonly AppTool[]): AppTool | null {
    const name = tool.action?.change?.name ?? null;
    return name === null ? null : (tools.find((t) => t.name === name && !t.gone) ?? null);
}

/** Cómo es ahora una que cambió: ella misma, la que ocupa su lugar o nada si ya no hay cómo usarla. */
export function currentTool(tool: AppTool, tools: readonly AppTool[]): AppTool | null {
    const now = renamedTo(tool, tools) ?? (tool.gone ? null : tool);
    return now !== null && now.why === null ? now : null;
}

export type RowState = 'login' | 'down' | 'review' | 'on' | 'none';

/** Lo que más importa de una app en la lista. */
export function rowState(app: Pick<AgentAppSummary, 'status' | 'changed' | 'on'>): RowState {
    if (app.status !== 'on') return app.status;
    return app.changed > 0 ? 'review' : app.on > 0 ? 'on' : 'none';
}

/** Los que dicen que el enlace ya no es ese. */
const LINK_PROBLEMS = ['gone', 'moved', 'not_app', 'unsafe_url', 'bad_link'];

/** El botón que arregla una que no funciona. */
export function fixOf(app: Pick<AgentAppSummary, 'status' | 'auth' | 'service' | 'problem'>): 'login' | 'key' | 'link' | 'check' {
    if (app.status === 'login') return app.auth === 'login' ? 'login' : 'key';
    return (app.service === 'n8n' || app.service === 'other') && LINK_PROBLEMS.includes(app.problem ?? '') ? 'link' : 'check';
}

/* ---- Prender una ---- */

export interface FieldDraft {
    label: string;
    from: Fill;
    value: string;
}

export interface ToolDraft {
    name: string;
    when: string;
    kind: ActionKind;
    permission: ActionPermission;
    data: Record<string, FieldDraft>;
}

export interface ToolPayload {
    tool: string;
    on: true;
    /** Cómo se llamaba, si la app le cambió el nombre: es la misma acción. */
    was?: string;
    seen: string;
    name: string;
    when: string;
    kind: ActionKind;
    permission: ActionPermission;
    data: Record<string, { label: string; from: Fill; value?: string }>;
}

/** ¿Ese dato lo puede poner ella? (la app pudo cambiarlo desde que se prendió) */
export function canFill(field: Pick<AppField, 'from_contact' | 'fixable'>, from: Fill): boolean {
    return from === 'agent' || (from === 'fixed' ? field.fixable : field.from_contact);
}

const asText = (value: unknown): string => (typeof value === 'string' ? value : typeof value === 'number' || typeof value === 'boolean' ? String(value) : '');

const changedIn = (action: ToolAction | null, what: string): ToolChangeRow[] => action?.change?.rows.filter((r) => r.what === what) ?? [];

/** Dejó de decir que solo consulta y así la tenía la persona: ahora puede cambiar algo. */
const nowWrites = (action: ToolAction | null): boolean => action?.kind === 'read' && changedIn(action, 'reads').length > 0;

/**
 * Lo que se escribió de ella o, si nunca se ha prendido, lo que se propone. Un dato que antes no pedía llega con su propuesta, y si ya no dice que
 * solo consulta, también qué hace y el permiso. `action`: la de antes, si ahora se llama distinto.
 */
export function draftOf(tool: AppTool, action: ToolAction | null = tool.action): ToolDraft {
    const data: ToolDraft['data'] = {};
    const asked = changedIn(action, 'field_new').map((r) => r.title);
    for (const f of tool.fields) {
        const saved = action?.fill[f.key];
        const from = action === null || asked.includes(f.label) ? (tool.proposal.fill[f.key] ?? 'agent') : (saved?.from ?? 'agent');
        const allowed = canFill(f, from);
        data[f.key] = { label: action?.labels[f.key] ?? f.label, from: allowed ? from : 'agent', value: allowed ? asText(saved?.value) : '' };
    }
    const from = action ?? tool.proposal;
    const draft: ToolDraft = { name: from.name, when: from.when ?? '', kind: from.kind, permission: from.permission, data };
    return nowWrites(action) ? withKind(draft, 'write') : draft;
}

/** De dónde sale cada dato, para decirlo sin abrirlos: el chat, la ficha o siempre igual. */
export function sourcesOf(draft: ToolDraft, fields: readonly AppField[]): Record<'chat' | 'contact' | 'always', string[]> {
    const out: Record<'chat' | 'contact' | 'always', string[]> = { chat: [], contact: [], always: [] };
    for (const f of fields) {
        const d = draft.data[f.key];
        const from = d?.from ?? 'agent';
        out[from === 'agent' ? 'chat' : from === 'fixed' ? 'always' : 'contact'].push(d === undefined || d.label.trim() === '' ? f.label : d.label.trim());
    }
    return out;
}

/** Lo que se estaba escribiendo, sobre la herramienta como es ahora: la app la pudo cambiar mientras alguien la miraba. */
export function settle(draft: ToolDraft, tool: AppTool, action: ToolAction | null = tool.action): ToolDraft {
    const start = draftOf(tool, action);
    const data = Object.fromEntries(
        tool.fields.map((f) => {
            const mine = draft.data[f.key];
            const first = start.data[f.key] ?? { label: f.label, from: 'agent' as const, value: '' };
            return [f.key, mine === undefined ? first : canFill(f, mine.from) ? mine : { ...mine, from: 'agent' as const, value: '' }];
        }),
    );
    return { ...draft, data };
}

/**
 * Cambiar qué hace vuelve a proponer el permiso: una que cambia algo nunca queda en «La usa sola» sin que la persona lo elija, y a la que solo
 * consulta no se le pide confirmación al cliente.
 */
export function withKind(draft: ToolDraft, kind: ActionKind): ToolDraft {
    return draft.kind === kind ? draft : { ...draft, kind, permission: kind === 'read' ? 'alone' : 'team' };
}

/** Qué falta, por campo (los mismos nombres que usa el hub al responder). */
export function draftProblems(draft: ToolDraft, fields: readonly AppField[]): Record<string, 'name' | 'when' | 'value'> {
    const out: Record<string, 'name' | 'when' | 'value'> = {};
    if (draft.name.trim() === '') out.name = 'name';
    if (draft.when.trim() === '') out.when = 'when';
    for (const f of fields) {
        const d = draft.data[f.key];
        if (d?.from === 'fixed' && d.value.trim() === '') out[`data.${f.key}.value`] = 'value';
    }
    return out;
}

export function payloadOf(tool: AppTool, draft: ToolDraft, was?: string): ToolPayload {
    const data: ToolPayload['data'] = {};
    for (const f of tool.fields) {
        const d = draft.data[f.key];
        if (d) data[f.key] = { label: d.label.trim(), from: d.from, ...(d.from === 'fixed' ? { value: d.value.trim() } : {}) };
    }
    return { tool: tool.name, on: true, ...(was !== undefined ? { was } : {}), seen: tool.hash, name: draft.name.trim(), when: draft.when.trim(), kind: draft.kind, permission: draft.permission, data };
}

/**
 * «Volver a usarla»: como estaba, con lo que la app pide ahora. Null si ya no hay cómo, o si hay algo que tiene que elegir la persona y no la IA:
 * quién pone un dato que antes no pedía, qué va en uno que iba siempre igual o salía de la ficha y ya no lo permite, o si se usa sola una que dejó
 * de decir que solo consulta.
 */
export function againPayload(tool: AppTool, tools: readonly AppTool[]): ToolPayload | null {
    const now = currentTool(tool, tools);
    const action = tool.action;
    if (now === null || action === null || nowWrites(action) || changedIn(action, 'field_new').length > 0) return null;
    if (now.fields.some((f) => !canFill(f, action.fill[f.key]?.from ?? 'agent'))) return null;
    return payloadOf(now, draftOf(now, action), now.name !== tool.name ? tool.name : undefined);
}

/* ---- La vuelta de entrar con la cuenta ---- */

const LOGIN_REASONS = ['permiso', 'entrada', 'lenta', 'tope'] as const;
export type LoginReason = (typeof LOGIN_REASONS)[number];

export interface LoginReturn {
    status: 'ok' | 'cancelada' | 'error';
    app: string | null;
    reason: LoginReason | null;
    /** Cuál se estaba conectando, si todavía no está. */
    service: AppService | null;
}

/** Lo que pone el hub en la dirección al volver de la otra app (`AppLoginController`). */
export function loginReturn(params: URLSearchParams): LoginReturn | null {
    const status = params.get('entrada');
    if (status !== 'ok' && status !== 'cancelada' && status !== 'error') return null;
    const reason = params.get('motivo');
    const service = params.get('servicio');
    return {
        status,
        app: params.get('app'),
        reason: status === 'error' ? (LOGIN_REASONS.find((r) => r === reason) ?? 'entrada') : null,
        service: service === null ? null : (APP_SERVICES.find((s) => s === service) ?? 'other'),
    };
}

/** La app de una acción, si salió de una (`detail.app` del hub), o null. */
export function appOf(action: Pick<AgentAction, 'type' | 'detail'>): string | null {
    if (action.type !== 'mcp') return null;
    const app = action.detail.app;
    const id = typeof app === 'object' && app !== null ? (app as { id?: unknown }).id : null;
    return typeof id === 'string' ? id : null;
}
