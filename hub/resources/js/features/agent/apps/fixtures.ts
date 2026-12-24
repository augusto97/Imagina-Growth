import type { AgentAppDetail, AgentAppSummary, AppField, AppTool, ToolAction } from './apps';

/* Una app de mentira para las pruebas de esta carpeta: lo que manda el hub (`AppView`), con lo que cada prueba cambia. */

export const appSummary = (patch: Partial<AgentAppSummary> = {}): AgentAppSummary => ({
    id: 'apg_1',
    name: 'Zapier',
    service: 'zapier',
    host: 'mcp.zapier.com',
    auth: 'key',
    status: 'on',
    problem: null,
    problem_text: null,
    problem_at: null,
    checked_at: new Date(Date.now() - 3 * 3_600_000).toISOString(),
    tools_count: 3,
    tools_complete: true,
    on: 0,
    changed: 0,
    ...patch,
});

export const appField = (patch: Partial<AppField> = {}): AppField => ({
    key: 'customer_email',
    label: 'Correo del cliente',
    type: 'string',
    type_text: 'Un texto',
    required: true,
    about: null,
    options: [],
    from_contact: true,
    fixable: true,
    ...patch,
});

export const appTool = (patch: Partial<AppTool> = {}): AppTool => ({
    gone: false,
    name: 'search_orders',
    title: 'Buscar pedidos',
    about: 'Find orders by number.',
    reads: true,
    destroys: null,
    hash: 'h1',
    why: null,
    why_text: null,
    more: 0,
    fields: [appField({ key: 'number', label: 'Número', from_contact: true })],
    proposal: { name: 'Buscar pedidos', when: 'Cuando haga falta buscar pedidos para contestarle al cliente.', kind: 'read', permission: 'alone', fill: {} },
    action: null,
    ...patch,
});

export const toolAction = (patch: Partial<ToolAction> = {}): ToolAction => ({
    id: 'aga_1',
    on: true,
    name: 'Buscar pedidos',
    when: 'Cuando pregunte por su pedido.',
    kind: 'read',
    permission: 'alone',
    labels: {},
    fill: {},
    change: null,
    down: null,
    uses_30d: 4,
    last_used_at: null,
    ...patch,
});

export const INVOICE = appTool({
    name: 'create_invoice',
    title: 'Crear factura',
    about: 'Create an invoice for a customer.',
    reads: null,
    hash: 'h2',
    fields: [appField(), appField({ key: 'amount', label: 'Valor', type: 'number', type_text: 'Un número', from_contact: false }), appField({ key: 'tags', label: 'Etiquetas', type: 'list', type_text: 'Una lista', required: false, from_contact: false, fixable: false })],
    proposal: { name: 'Crear factura', when: 'Cuando haga falta crear factura y ya tengas los datos.', kind: 'write', permission: 'team', fill: { customer_email: 'email' } },
});

export const appDetail = (tools: AppTool[] = [appTool(), INVOICE], patch: Partial<AgentAppSummary> = {}): AgentAppDetail => ({
    ...appSummary({ tools_count: tools.length, on: tools.filter((t) => t.action?.on).length, changed: tools.filter((t) => t.action !== null && !t.action.on && t.action.change !== null).length, ...patch }),
    tools,
});
