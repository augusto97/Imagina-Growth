import { z } from 'zod';
import { parseApiDate } from '@/lib/format';
import type { ToolCall } from './types';

/*
 * Acciones propias del agente (0.22.0, docs/diseno/acciones-revisor.md): tipos de la API (§3.4), los topes de
 * `SaveAgentAction` (§3.1) y la lógica pura del editor con pruebas (actions.test.ts). Lo que aquí se revisa también lo
 * revisa el hub: la SPA solo avisa antes, en palabras.
 */

export const ACTION_LIMITS = {
    name: 60,
    when: 600,
    confirm: 300,
    done: 300,
    fields: 8,
    fieldLabel: 60,
    fieldDescription: 200,
    options: 20,
    optionLength: 60,
    headers: 10,
    headerValue: 500,
    bodyBytes: 4096,
    responseFields: 20,
    responseLabel: 40,
    responsePath: 200,
    url: 2000,
} as const;

/** La clave de una acción (la herramienta es `action_<clave>`) y la de un campo o un tema. */
export const ACTION_KEY_RE = /^[a-z0-9_]{2,32}$/;
export const ACTION_TOOL_PREFIX = 'action_';

export const ACTION_KINDS = ['read', 'write'] as const;
export type ActionKind = (typeof ACTION_KINDS)[number];
export const ACTION_STATUSES = ['draft', 'active', 'paused'] as const;
export type ActionStatus = (typeof ACTION_STATUSES)[number];
/** Quién la hace (0.90.0, docs/diseno/conexiones-abiertas.md §10): una llamada, una hoja de Google o una herramienta de otra app. */
export const ACTION_TYPES = ['http', 'sheet_lookup', 'sheet_append', 'mcp'] as const;
export type ActionType = (typeof ACTION_TYPES)[number];
/** Qué hace antes de usarla: nada, preguntarle al cliente o preguntarle al equipo. «Apagada» es la acción en pausa y recuerda su permiso. */
export const ACTION_PERMISSIONS = ['alone', 'customer', 'team'] as const;
export type ActionPermission = (typeof ACTION_PERMISSIONS)[number];
export type ActionMode = ActionPermission | 'off';
export const FIELD_TYPES = ['string', 'number', 'integer', 'boolean', 'date', 'enum'] as const;
export type FieldType = (typeof FIELD_TYPES)[number];
export const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH'] as const;
export type HttpMethod = (typeof HTTP_METHODS)[number];
export const AUTH_TYPES = ['none', 'bearer', 'header', 'basic'] as const;
export type AuthType = (typeof AUTH_TYPES)[number];
/**
 * Los motivos de una que falló (`ActionOutcome::ERRORS` del hub) y de una que se frenó antes de hacerla: el cliente no había dicho ese dato o esto
 * mismo ya estaba hecho. Cada uno tiene su texto en `agent.actions.errors`.
 */
export const ACTION_ERRORS = ['timeout', 'unsafe_url', 'http_4xx', 'http_5xx', 'not_json', 'too_large', 'connection', 'auth', 'gone', 'changed', 'busy', 'refused', 'no_result', 'no_turn', 'not_from_customer', 'already_done'] as const;
export const RUN_STATUSES = ['succeeded', 'failed', 'awaiting_confirmation', 'confirmed', 'declined', 'expired', 'simulated', 'rejected'] as const;
export type RunStatus = (typeof RUN_STATUSES)[number];
/** Las variables del chat que puede usar el dueño (el hub manda las vigentes en `variables`). */
export const CHAT_VARIABLES = ['contacto.nombre', 'contacto.telefono', 'contacto.correo', 'conversacion.id', 'conversacion.enlace', 'fecha.hoy'] as const;
export const RESPONSE_PREFIX = 'respuesta.';

export interface ActionField {
    key: string;
    label: string;
    type: FieldType;
    required: boolean;
    description: string | null;
    options?: string[];
    /** «Debe decirlo el cliente»: el valor tiene que aparecer en lo que escribió (la guía, el número de pedido). */
    from_customer: boolean;
}

export interface ActionHeader {
    name: string;
    value: string;
}

export interface ActionRequest {
    method: HttpMethod;
    url: string;
    /** Encabezados que no son secretos: `{nombre: valor}` (se aceptan también como lista al leer). */
    headers?: Record<string, string> | ActionHeader[] | null;
    body?: string | null;
    test_url?: string | null;
}

export interface ResponseField {
    path: string;
    label: string;
}

export interface ActionTestResult {
    ok: boolean;
    http_status: number | null;
    ms: number | null;
    error: string | null;
    error_text?: string | null;
    preview?: string | null;
}

/** Una acción que se pausó sola porque su sistema está fallando (0.87.0, `ActionHealth::view` del hub). */
export interface ActionDown {
    since: string;
    /** Hasta esa hora el agente no la ofrece. */
    until: string | null;
    /** Ya pasó la espera: la ofrece otra vez y falta una que funcione. */
    retrying: boolean;
    error: string | null;
    http_status: number | null;
    /** Qué revisar, en palabras (lo arma el hub). */
    check: string;
}

/** ¿El agente ya la ofrece otra vez? (con la página abierta la espera se cumple sin volver a pedir la lista) */
export function offeredAgain(down: Pick<ActionDown, 'until' | 'retrying'>, now = Date.now()): boolean {
    return down.retrying || down.until === null || parseApiDate(down.until).getTime() <= now;
}

export interface AgentAction {
    id: string;
    key: string;
    type: ActionType;
    /** Con quién habla («Google Sheets», «tienda.co»); null si esta versión no sabe hacerla. */
    system: string | null;
    /** Lo propio de su tipo (la hoja y sus columnas, la app y su herramienta). */
    detail: Record<string, unknown>;
    name: string;
    kind: ActionKind;
    permission: ActionPermission;
    /** El permiso, o «Apagada». */
    mode: ActionMode;
    status: ActionStatus;
    when: string;
    fields: ActionField[];
    request: ActionRequest;
    auth_type: AuthType;
    auth_header: string | null;
    auth_configured: boolean;
    /** Los últimos 4 del secreto («configurado ··· 4f2a»); nunca el secreto. */
    auth_hint: string | null;
    response_fields: ResponseField[];
    confirm_template: string | null;
    done_template: string | null;
    tested_at: string | null;
    test_result: ActionTestResult | null;
    /** La última prueba es de la versión actual de la llamada. */
    tested_current: boolean;
    uses_30d: number;
    last_used_at: string | null;
    /** 0.87.0: null si no está fallando. */
    down?: ActionDown | null;
}

export interface ActionsResponse {
    actions: AgentAction[];
    limits: { max: number; used: number };
    variables: string[];
}

export interface ActionTestResponse extends ActionTestResult {
    values: Record<string, unknown> | null;
    /** Cómo quedó la acción después de la prueba. */
    action?: AgentAction;
}

export interface ActionRun {
    id: string;
    status: RunStatus;
    created_at: string | null;
    ms: number | null;
    http_status: number | null;
    error: string | null;
    conversation_id: string | null;
    is_test: boolean;
    /** Quién del equipo la autorizó o dijo que no (0.90.0); null si la decidió el cliente o la hizo la IA sola. */
    decided_by?: string | null;
}

export interface ActionRunsResponse {
    runs: ActionRun[];
    next_cursor: string | null;
}

/** El detalle de una ejecución (solo para quien gestiona la bandeja): con la entrada y la salida. */
export interface ActionRunDetail extends ActionRun {
    input: Record<string, unknown> | null;
    output: unknown;
}

/* ---- El borrador del editor ---- */

export interface FieldDraft {
    key: string;
    label: string;
    type: FieldType;
    required: boolean;
    description: string;
    /** Las opciones de una lista, separadas por comas. */
    options: string;
    from_customer: boolean;
    /** La clave sale del nombre mientras nadie la cambie a mano. */
    keyTouched: boolean;
}

/** El secreto: se deja como está, se cambia por uno nuevo o se quita (`auth_secret: null`). */
export interface SecretDraft {
    mode: 'keep' | 'set' | 'remove';
    value: string;
    user: string;
    password: string;
}

export interface ActionDraft {
    key: string;
    keyTouched: boolean;
    name: string;
    kind: ActionKind;
    when: string;
    confirm_template: string;
    fields: FieldDraft[];
    method: HttpMethod;
    url: string;
    test_url: string;
    headers: ActionHeader[];
    body: string;
    auth_type: AuthType;
    auth_header: string;
    secret: SecretDraft;
    response_fields: ResponseField[];
    done_template: string;
}

export interface ActionPayload {
    key: string;
    name: string;
    kind: ActionKind;
    when: string;
    confirm_template: string | null;
    fields: ActionField[];
    request: { method: HttpMethod; url: string; headers: Record<string, string>; body: string | null; test_url: string | null };
    auth_type: AuthType;
    auth_header: string | null;
    /** Solo si cambia; `null` lo quita. Con `basic`, «usuario:contraseña». */
    auth_secret?: string | null;
    response_fields: ResponseField[];
    done_template: string | null;
}

/** Los `{{…}}` de un texto, sin espacios a los lados y sin repetir. */
export function placeholdersIn(text: string | null | undefined): string[] {
    const out: string[] = [];
    for (const m of (text ?? '').matchAll(/\{\{\s*([^{}]*?)\s*\}\}/g)) {
        const name = m[1] ?? '';
        if (!out.includes(name)) out.push(name);
    }
    return out;
}

/** Una clave a partir de un nombre: «Número de guía» → `numero_de_guia` (sin tildes, hasta 32). */
export function slugKey(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 32)
        .replace(/_+$/g, '');
}

/** La clave sin repetir otra de la lista (`guia`, `guia_2`…); vacía o de una letra, `fallback`. */
export function uniqueKey(base: string, taken: readonly string[], fallback = 'dato'): string {
    const root = base.length >= 2 ? base : fallback;
    if (!taken.includes(root)) return root;
    for (let n = 2; n < 100; n++) {
        const suffix = `_${String(n)}`;
        const candidate = `${root.slice(0, 32 - suffix.length)}${suffix}`;
        if (!taken.includes(candidate)) return candidate;
    }
    return root;
}

/** El servidor de una URL (lo que va entre `https://` y la primera `/`, `?` o `#`), tal como está escrito. */
export function urlAuthority(url: string): string {
    const rest = url.trim().replace(/^[a-z][a-z0-9+.-]*:\/\//i, '');
    const end = rest.search(/[/?#]/);
    return end === -1 ? rest : rest.slice(0, end);
}

/** Lo que hay de malo en la URL de la llamada, o null: HTTPS, un servidor de verdad y sin `{{…}}` en el servidor. */
export function urlProblem(url: string): 'required' | 'https' | 'invalid' | 'placeholderHost' | 'tooLong' | null {
    const value = url.trim();
    if (value === '') return 'required';
    if (value.length > ACTION_LIMITS.url) return 'tooLong';
    if (!/^https:\/\//i.test(value)) return 'https';
    if (urlAuthority(value).includes('{{')) return 'placeholderHost';
    try {
        const parsed = new URL(value.replace(/\{\{[^{}]*\}\}/g, 'x'));
        if (parsed.hostname === '' || !parsed.hostname.includes('.') || parsed.username !== '' || parsed.password !== '') return 'invalid';
    } catch {
        return 'invalid';
    }
    return null;
}

/** Un encabezado que no va suelto: la autenticación, las cookies y todo lo que suena a secreto va en «Autenticación». */
export function forbiddenHeader(name: string): boolean {
    const n = name.trim().toLowerCase();
    return n === 'authorization' || n === 'proxy-authorization' || n === 'cookie' || n === 'set-cookie' || ['key', 'token', 'secret', 'auth'].some((w) => n.includes(w));
}

const HEADER_NAME_RE = /^[A-Za-z0-9!#$%&'*+.^_`|~-]{1,64}$/;

/** El largo en bytes (UTF-8) de un texto: el tope del cuerpo es de 4 KB. */
export function utf8Bytes(text: string): number {
    return new TextEncoder().encode(text).length;
}

/** ¿Es un JSON válido? (los `{{campo}}` van entre comillas: `"{{guia}}"`). */
export function isJson(text: string): boolean {
    try {
        JSON.parse(text);
        return true;
    } catch {
        return false;
    }
}

/** Los nombres que puede usar cada texto: los campos, las variables del chat y, en el mensaje de «hecho», la respuesta. */
export function allowedNames(draft: Pick<ActionDraft, 'fields' | 'response_fields'>, variables: readonly string[], scope: 'request' | 'confirm' | 'done'): string[] {
    const names = [...draft.fields.map((f) => f.key.trim()).filter((k) => k !== ''), ...variables];
    if (scope === 'done') names.push(...draft.response_fields.map((r) => `${RESPONSE_PREFIX}${r.label.trim()}`).filter((n) => n !== RESPONSE_PREFIX));
    return names;
}

/** Los `{{…}}` de un texto que no nombran nada conocido. */
export function unknownPlaceholders(text: string, allowed: readonly string[]): string[] {
    return placeholdersIn(text).filter((name) => !allowed.includes(name));
}

/** Mete un texto donde está el cursor (o al final) y dice dónde queda el cursor. */
export function insertText(text: string, insert: string, start: number | null, end: number | null): { text: string; cursor: number } {
    const from = start ?? text.length;
    const to = end ?? from;
    return { text: `${text.slice(0, from)}${insert}${text.slice(to)}`, cursor: from + insert.length };
}

/** Los encabezados como lista, lleguen como objeto o como lista. */
export function headerList(headers: ActionRequest['headers']): ActionHeader[] {
    if (!headers) return [];
    if (Array.isArray(headers)) return headers.map((h) => ({ name: h.name, value: h.value }));
    return Object.entries(headers).map(([name, value]) => ({ name, value }));
}

export function emptyField(taken: readonly string[] = []): FieldDraft {
    return { key: uniqueKey('', taken), label: '', type: 'string', required: true, description: '', options: '', from_customer: true, keyTouched: false };
}

export function emptySecret(mode: SecretDraft['mode'] = 'keep'): SecretDraft {
    return { mode, value: '', user: '', password: '' };
}

/** El borrador de una acción para el editor (una nueva: de consulta, con GET y sin campos). */
export function draftOf(action: AgentAction | null): ActionDraft {
    if (action === null) {
        return {
            key: '',
            keyTouched: false,
            name: '',
            kind: 'read',
            when: '',
            confirm_template: '',
            fields: [],
            method: 'GET',
            url: '',
            test_url: '',
            headers: [],
            body: '',
            auth_type: 'none',
            auth_header: '',
            secret: emptySecret('set'),
            response_fields: [],
            done_template: '',
        };
    }
    return {
        key: action.key,
        keyTouched: true,
        name: action.name,
        kind: action.kind,
        when: action.when,
        confirm_template: action.confirm_template ?? '',
        fields: action.fields.map((f) => ({
            key: f.key,
            label: f.label,
            type: f.type,
            required: f.required,
            description: f.description ?? '',
            options: (f.options ?? []).join(', '),
            from_customer: f.from_customer,
            keyTouched: true,
        })),
        method: action.request.method,
        url: action.request.url,
        test_url: action.request.test_url ?? '',
        headers: headerList(action.request.headers),
        body: action.request.body ?? '',
        auth_type: action.auth_type,
        auth_header: action.auth_header ?? '',
        secret: emptySecret(action.auth_configured ? 'keep' : 'set'),
        response_fields: action.response_fields.map((r) => ({ path: r.path, label: r.label })),
        done_template: action.done_template ?? '',
    };
}

/** Las opciones de una lista escritas con comas → lista limpia y sin repetir. */
export function parseOptions(text: string): string[] {
    const out: string[] = [];
    for (const raw of text.split(',')) {
        const option = raw.trim();
        if (option !== '' && !out.some((o) => o.toLowerCase() === option.toLowerCase())) out.push(option);
    }
    return out;
}

/** El cuerpo solo va con POST, PUT o PATCH. */
export function hasBody(method: HttpMethod): boolean {
    return method !== 'GET';
}

/** Lo de una acción guardada que dice a qué sitios se escribió su clave. */
export type SecretHome = Pick<AgentAction, 'auth_configured' | 'request'>;

/** El sitio nuevo al que iría la clave guardada, o null: una clave solo viaja al sitio para el que se escribió (el hub también lo revisa). */
export function secretMovesTo(draft: Pick<ActionDraft, 'kind' | 'url' | 'test_url' | 'auth_type'>, saved: SecretHome | null | undefined): string | null {
    if (!saved?.auth_configured || draft.auth_type === 'none') return null;
    const place = (url: string) => urlAuthority(url).toLowerCase();
    const known = [saved.request.url, saved.request.test_url ?? ''].map(place);
    // Mientras se escribe la dirección todavía no se sabe a qué sitio va.
    const now = [draft.url, draft.kind === 'write' ? draft.test_url : ''].filter((url) => urlProblem(url) === null).map(place);
    return now.find((host) => !known.includes(host)) ?? null;
}

/** El secreto que se manda: nada si no cambia, null si se quita y «usuario:contraseña» con `basic`. */
export function secretPayload(draft: Pick<ActionDraft, 'auth_type' | 'secret'>): { auth_secret?: string | null } {
    // Sin autenticación solo se manda algo si había un secreto guardado y se quita.
    if (draft.auth_type === 'none') return draft.secret.mode === 'remove' ? { auth_secret: null } : {};
    if (draft.secret.mode === 'remove') return { auth_secret: null };
    if (draft.secret.mode === 'keep') return {};
    return { auth_secret: draft.auth_type === 'basic' ? `${draft.secret.user.trim()}:${draft.secret.password}` : draft.secret.value.trim() };
}

/** Lo que se manda al guardar (`POST|PUT agent/actions`). */
export function actionPayload(draft: ActionDraft): ActionPayload {
    const write = draft.kind === 'write';
    const headers: Record<string, string> = {};
    for (const h of draft.headers) if (h.name.trim() !== '') headers[h.name.trim()] = h.value.trim();
    return {
        key: draft.key.trim(),
        name: draft.name.trim(),
        kind: draft.kind,
        when: draft.when.trim(),
        confirm_template: write ? draft.confirm_template.trim() || null : null,
        fields: draft.fields.map((f) => ({
            key: f.key.trim(),
            label: f.label.trim(),
            type: f.type,
            required: f.required,
            description: f.description.trim() || null,
            ...(f.type === 'enum' ? { options: parseOptions(f.options) } : {}),
            from_customer: f.type === 'boolean' ? false : f.from_customer,
        })),
        request: {
            method: draft.method,
            url: draft.url.trim(),
            headers,
            body: hasBody(draft.method) && draft.body.trim() !== '' ? draft.body.trim() : null,
            test_url: write && draft.test_url.trim() !== '' ? draft.test_url.trim() : null,
        },
        auth_type: draft.auth_type,
        auth_header: draft.auth_type === 'header' ? draft.auth_header.trim() || null : null,
        ...secretPayload(draft),
        response_fields: draft.response_fields.filter((r) => r.path.trim() !== '' || r.label.trim() !== '').map((r) => ({ path: r.path.trim(), label: r.label.trim() })),
        done_template: write ? draft.done_template.trim() || null : null,
    };
}

/* ---- Validación (la misma que `SaveAgentAction`, en palabras) ---- */

/** Un problema del borrador: la clave del texto (`agent.actions.problems.<clave>`) y sus valores. */
export interface ActionProblem {
    key: string;
    values?: Record<string, string | number>;
}

const text = (max: number) => z.string().max(max, 'tooLong');

const draftSchema = z.object({
    key: z.string().regex(ACTION_KEY_RE, 'keyFormat'),
    name: z.string().trim().min(1, 'required').max(ACTION_LIMITS.name, 'tooLong'),
    when: z.string().trim().min(1, 'required').max(ACTION_LIMITS.when, 'tooLong'),
    confirm_template: text(ACTION_LIMITS.confirm),
    done_template: text(ACTION_LIMITS.done),
    fields: z
        .array(
            z.object({
                key: z.string().regex(ACTION_KEY_RE, 'keyFormat'),
                label: z.string().trim().min(1, 'required').max(ACTION_LIMITS.fieldLabel, 'tooLong'),
                description: text(ACTION_LIMITS.fieldDescription),
            }),
        )
        .max(ACTION_LIMITS.fields, 'tooMany'),
    headers: z.array(z.object({ name: z.string(), value: text(ACTION_LIMITS.headerValue) })).max(ACTION_LIMITS.headers, 'tooMany'),
    response_fields: z
        .array(z.object({ path: z.string().trim().min(1, 'required').max(ACTION_LIMITS.responsePath, 'tooLong'), label: z.string().trim().min(1, 'required').max(ACTION_LIMITS.responseLabel, 'tooLong') }))
        .max(ACTION_LIMITS.responseFields, 'tooMany'),
});

/**
 * Lo que impide guardar el borrador, por ruta (`name`, `fields.0.key`, `request.url`…), con la clave del texto. Vacío:
 * se puede guardar. `variables`: las del chat que manda el hub. `saved`: la acción como está guardada, si ya existe.
 */
export function actionProblems(draft: ActionDraft, variables: readonly string[] = CHAT_VARIABLES, saved: SecretHome | null = null): Record<string, ActionProblem> {
    const out: Record<string, ActionProblem> = {};
    const add = (path: string, key: string, values?: Record<string, string | number>) => {
        if (!(path in out)) out[path] = values ? { key, values } : { key };
    };
    const parsed = draftSchema.safeParse(draft);
    if (!parsed.success) {
        for (const issue of parsed.error.issues) {
            const raw = issue.path.map(String).join('.');
            // Los encabezados del borrador van en `request` en lo que se guarda (y en los errores del hub).
            const path = raw.startsWith('headers') ? `request.${raw}` : raw;
            const max = issue.code === 'too_big' ? Number(issue.maximum) : undefined;
            add(path === '' ? 'form' : path, issue.message, max !== undefined ? { max } : undefined);
        }
    }
    const write = draft.kind === 'write';
    // Los campos: claves sin repetir y las opciones de una lista.
    const seen = new Set<string>();
    draft.fields.forEach((f, i) => {
        if (seen.has(f.key)) add(`fields.${String(i)}.key`, 'keyRepeated');
        seen.add(f.key);
        if (f.type === 'enum') {
            const options = parseOptions(f.options);
            if (options.length === 0) add(`fields.${String(i)}.options`, 'optionsRequired');
            else if (options.length > ACTION_LIMITS.options) add(`fields.${String(i)}.options`, 'tooMany', { max: ACTION_LIMITS.options });
            else if (options.some((o) => o.length > ACTION_LIMITS.optionLength)) add(`fields.${String(i)}.options`, 'optionTooLong', { max: ACTION_LIMITS.optionLength });
        }
    });
    // La llamada.
    const url = urlProblem(draft.url);
    if (url) add('request.url', `url_${url}`, url === 'tooLong' ? { max: ACTION_LIMITS.url } : undefined);
    if (write && draft.test_url.trim() !== '') {
        const test = urlProblem(draft.test_url);
        if (test) add('request.test_url', `url_${test}`, test === 'tooLong' ? { max: ACTION_LIMITS.url } : undefined);
    }
    const headerNames = new Set<string>();
    draft.headers.forEach((h, i) => {
        const name = h.name.trim();
        if (name === '') add(`request.headers.${String(i)}.name`, 'required');
        else if (forbiddenHeader(name)) add(`request.headers.${String(i)}.name`, 'headerSecret');
        else if (!HEADER_NAME_RE.test(name)) add(`request.headers.${String(i)}.name`, 'headerName');
        else if (headerNames.has(name.toLowerCase())) add(`request.headers.${String(i)}.name`, 'headerRepeated');
        headerNames.add(name.toLowerCase());
    });
    if (hasBody(draft.method) && draft.body.trim() !== '') {
        if (utf8Bytes(draft.body.trim()) > ACTION_LIMITS.bodyBytes) add('request.body', 'bodyTooLarge', { max: 4 });
        else if (!isJson(draft.body.trim())) add('request.body', 'bodyJson');
    }
    // La autenticación: el nombre del encabezado y el secreto que falta.
    if (draft.auth_type === 'header') {
        const name = draft.auth_header.trim();
        if (name === '') add('auth_header', 'required');
        else if (!HEADER_NAME_RE.test(name) || name.toLowerCase() === 'cookie') add('auth_header', 'headerName');
    }
    const moved = draft.secret.mode === 'keep' ? secretMovesTo(draft, saved) : null;
    if (moved !== null) add('auth_secret', 'secretMoved', { host: moved });
    if (draft.auth_type !== 'none' && draft.secret.mode !== 'keep') {
        if (draft.secret.mode === 'remove') add('auth_secret', 'secretRemoved');
        else if (draft.auth_type === 'basic' ? draft.secret.user.trim() === '' || draft.secret.password === '' : draft.secret.value.trim() === '') add('auth_secret', 'secretRequired');
        else if (draft.auth_type === 'basic' && draft.secret.user.includes(':')) add('auth_secret', 'basicUser');
    }
    // Lo que confirma el cliente es obligatorio en las que cambian algo.
    if (write && draft.confirm_template.trim() === '') add('confirm_template', 'required');
    // Los {{…}} solo nombran lo que existe.
    const check = (path: string, value: string, scope: 'request' | 'confirm' | 'done') => {
        const unknown = unknownPlaceholders(value, allowedNames(draft, variables, scope));
        if (unknown.length > 0) add(path, 'unknownPlaceholder', { list: unknown.map((n) => `{{${n}}}`).join(', ') });
    };
    if (!('request.url' in out)) check('request.url', draft.url, 'request');
    if (write && !('request.test_url' in out)) check('request.test_url', draft.test_url, 'request');
    // Los encabezados no llevan datos del chat (el hub los rechaza): van en la dirección o en el cuerpo.
    draft.headers.forEach((h, i) => {
        if (h.value.includes('{{')) add(`request.headers.${String(i)}.value`, 'headerPlaceholder');
    });
    if (hasBody(draft.method) && !('request.body' in out)) check('request.body', draft.body, 'request');
    if (write) {
        check('confirm_template', draft.confirm_template, 'confirm');
        check('done_template', draft.done_template, 'done');
    }
    const labels = new Set<string>();
    draft.response_fields.forEach((r, i) => {
        const label = r.label.trim().toLowerCase();
        if (label !== '' && labels.has(label)) add(`response_fields.${String(i)}.label`, 'labelRepeated');
        labels.add(label);
        if (r.path.trim() !== '' && !/^[^{}.\s][^{}]*$/.test(r.path.trim())) add(`response_fields.${String(i)}.path`, 'pathFormat');
    });
    return out;
}

/** Los pasos del editor (`agent.actions.steps.<paso>`). */
export const EDITOR_STEPS = ['what', 'data', 'call', 'response', 'test'] as const;
export type EditorStep = (typeof EDITOR_STEPS)[number];

/** En qué paso del editor se arregla cada problema. */
export function stepOfPath(path: string): EditorStep {
    if (path.startsWith('fields')) return 'data';
    if (path.startsWith('request.test_url')) return 'test';
    if (path.startsWith('request') || path.startsWith('auth')) return 'call';
    if (path.startsWith('response_fields') || path === 'done_template') return 'response';
    return 'what';
}

/** Los pasos que tienen algo por arreglar. */
export function stepsWithProblems(problems: Record<string, unknown>): EditorStep[] {
    const steps = new Set(Object.keys(problems).map(stepOfPath));
    return EDITOR_STEPS.filter((s) => steps.has(s));
}

/* ---- Probar y activar ---- */

/**
 * Por qué todavía no se puede activar, o null: hay cambios sin guardar, nunca se probó esta versión de la llamada o la
 * última prueba falló. (El hub responde 422 `untested` en los mismos casos.)
 */
export function activationBlock(action: Pick<AgentAction, 'status' | 'tested_current' | 'test_result'> | null, dirty: boolean): 'unsaved' | 'untested' | 'failed' | null {
    if (action === null || dirty) return 'unsaved';
    if (!action.tested_current || action.test_result === null) return 'untested';
    if (!action.test_result.ok) return 'failed';
    return null;
}

/** La clave del motivo de un error en palabras (uno que no conocemos: `other`). */
export function errorKey(error: string | null | undefined): string {
    if (!error) return 'other';
    return (ACTION_ERRORS as readonly string[]).includes(error) ? error : 'other';
}

/** Lo que dice la lista de la última prueba: sin probar, correcta (con su tiempo) o falló (con el motivo). */
export function lastTest(action: Pick<AgentAction, 'tested_at' | 'test_result' | 'tested_current'>): { state: 'never' | 'ok' | 'failed'; at: string | null; ms: number | null; error: string; current: boolean } {
    const r = action.test_result;
    if (r === null) return { state: 'never', at: null, ms: null, error: 'other', current: false };
    return { state: r.ok ? 'ok' : 'failed', at: action.tested_at, ms: r.ms, error: errorKey(r.error), current: action.tested_current };
}

/** Los valores de ejemplo para probar: un texto por campo (sí/no como `true`/`false`, números como número). */
export function sampleValues(fields: readonly Pick<ActionField, 'key' | 'type'>[], raw: Record<string, string>): Record<string, string | number | boolean> {
    const out: Record<string, string | number | boolean> = {};
    for (const f of fields) {
        const value = (raw[f.key] ?? '').trim();
        if (value === '') continue;
        if (f.type === 'boolean') out[f.key] = value === 'true';
        else if ((f.type === 'number' || f.type === 'integer') && Number.isFinite(Number(value.replace(',', '.')))) out[f.key] = Number(value.replace(',', '.'));
        else out[f.key] = value;
    }
    return out;
}

/** Los campos obligatorios sin valor de ejemplo (no se puede probar sin ellos). */
export function missingSamples(fields: readonly Pick<ActionField, 'key' | 'required' | 'label'>[], raw: Record<string, string>): string[] {
    return fields.filter((f) => f.required && (raw[f.key] ?? '').trim() === '').map((f) => f.label || f.key);
}

/** Un valor que leyó el agente, en texto corto. */
export function valueText(value: unknown): string {
    if (value === null || value === undefined) return '—';
    if (typeof value === 'string') return value;
    if (typeof value === 'number' || typeof value === 'boolean') return String(value);
    return JSON.stringify(value);
}

/* ---- Lo que sale hacia su sistema ---- */

/**
 * Qué datos salen hacia el sistema del dueño (la hoja lo dice en palabras): el servidor, los campos que usa la llamada
 * (los que dice el cliente aparte) y las variables del chat.
 */
export function outgoingData(draft: ActionDraft): { host: string; customer: string[]; fields: string[]; variables: string[] } {
    const used = new Set([
        ...placeholdersIn(draft.url),
        ...draft.headers.flatMap((h) => placeholdersIn(h.value)),
        ...(hasBody(draft.method) ? placeholdersIn(draft.body) : []),
    ]);
    const customer: string[] = [];
    const fields: string[] = [];
    for (const f of draft.fields) {
        if (!used.has(f.key)) continue;
        (f.from_customer && f.type !== 'boolean' ? customer : fields).push(f.label.trim() || f.key);
    }
    const variables = [...used].filter((n) => /^(contacto|conversacion|fecha)\./.test(n));
    return { host: urlAuthority(draft.url), customer, fields, variables };
}

/* ---- Las acciones en el resto del estudio ---- */

/** ¿Es la herramienta de una acción? */
export function isActionTool(name: string): boolean {
    return name.startsWith(ACTION_TOOL_PREFIX);
}

/** Las herramientas de un procedimiento: las de siempre y las acciones activas (`action_<clave>`), sin repetir. */
export function toolOptions(base: readonly string[], actions: readonly Pick<AgentAction, 'key' | 'status'>[]): string[] {
    const out = [...base];
    for (const a of actions) {
        const tool = `${ACTION_TOOL_PREFIX}${a.key}`;
        if (a.status === 'active' && !out.includes(tool)) out.push(tool);
    }
    return out;
}

/** El nombre de una acción por su herramienta (`action_rastreo` → «Consultar mi envío»), o null. */
export function actionName(tool: string, actions: readonly Pick<AgentAction, 'key' | 'name'>[]): string | null {
    if (!isActionTool(tool)) return null;
    const key = tool.slice(ACTION_TOOL_PREFIX.length);
    return actions.find((a) => a.key === key)?.name ?? key;
}

/** Lo que hizo una acción en una respuesta de «Pruébalo»: consultó (bien o mal), pediría confirmar o se habría hecho sola (sin ejecutarse). */
export interface SandboxActionCall {
    tool: string;
    name: string;
    kind: 'read' | 'confirm' | 'simulated' | 'rejected';
    ok: boolean;
    summary: string | null;
    error: string | null;
    note: string | null;
}

function parseOutput(output: string | null): Record<string, unknown> | null {
    if (output === null || output.trim() === '') return null;
    try {
        const value: unknown = JSON.parse(output);
        return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
    } catch {
        return null;
    }
}

/** Las llamadas a acciones de un turno de prueba, en el orden en que pasaron. */
export function sandboxActionCalls(calls: readonly ToolCall[], actions: readonly Pick<AgentAction, 'key' | 'name'>[]): SandboxActionCall[] {
    return calls
        .filter((c) => isActionTool(c.name))
        .map((c) => {
            const out = parseOutput(c.output);
            const name = actionName(c.name, actions) ?? c.name;
            // Un resumen de varias líneas (el nombre y un dato por línea) se cuenta en una.
            const lines = typeof out?.summary === 'string' ? out.summary.split('\n').map((l) => l.trim()).filter((l) => l !== '') : null;
            const summary = lines === null ? null : lines.join(' · ');
            const error = typeof out?.error === 'string' ? out.error : c.error;
            const note = typeof out?.note === 'string' ? out.note : null;
            if (out?.needs_confirmation === true) return { tool: c.name, name, kind: 'confirm', ok: true, summary, error: null, note: null };
            // «La usa sola» en la prueba (0.90.0): lo que se habría mandado, sin repetir el nombre.
            if (out?.ok === true && out.simulated === true) return { tool: c.name, name, kind: 'simulated', ok: true, summary: (lines ?? []).filter((l, i) => i > 0 || l !== name).join(' · '), error: null, note: null };
            const ok = c.error === null && out?.ok !== false;
            // Sin llamar al sistema: faltaba que el cliente dijera un dato o se pasó del tope.
            if (!ok && error === null && note !== null) return { tool: c.name, name, kind: 'rejected', ok: false, summary: null, error: null, note };
            return { tool: c.name, name, kind: 'read', ok, summary: null, error: ok ? null : error, note };
        });
}

/** El tono de la insignia del estado de una ejecución. */
export function runTone(status: RunStatus): 'success' | 'destructive' | 'warning' | 'secondary' | 'info' {
    switch (status) {
        case 'succeeded':
        case 'confirmed':
            return 'success';
        case 'failed':
        case 'rejected':
            return 'destructive';
        case 'awaiting_confirmation':
            return 'warning';
        case 'simulated':
            return 'info';
        default:
            return 'secondary';
    }
}
