import { describe, expect, it } from 'vitest';
import { againPayload, draftOf, draftProblems, fixOf, loginReturn, payloadOf, renamedTo, rowState, settle, toolGroups, withKind } from './apps';
import { appField, appSummary, appTool, INVOICE, toolAction } from './fixtures';

/* La lógica de las apps conectadas (0.90.0, docs/diseno/conexiones-abiertas.md §4). */

const change = (patch = {}) => ({ at: '2026-12-24T10:00:00Z', rows: [{ what: 'about', title: 'Lo que la app dice de ella', before: 'Antes', after: 'Ahora' }], name: null, ...patch });

describe('toolGroups', () => {
    const on = appTool({ action: toolAction() });
    const off = appTool({ name: 'list_orders', title: 'Ver pedidos' });
    const changed = { ...INVOICE, action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', change: change() }) };
    const files = appTool({ name: 'upload', title: 'Subir archivo', why: 'files', why_text: 'Pide un archivo.' });

    it('primero lo que cambió, después lo prendido, lo apagado y lo que no se puede usar', () => {
        const g = toolGroups([off, files, on, changed]);
        expect(g.review).toEqual([changed]);
        expect(g.on).toEqual([on]);
        expect(g.off).toEqual([off]);
        expect(g.unusable).toEqual([files]);
    });

    it('una que alguien prendió y la app quitó se revisa, y la que solo está apagada no pide nada', () => {
        const gone = { ...on, gone: true, action: toolAction({ on: false, change: change({ rows: [{ what: 'gone', title: 'Ya no está en esa app', before: 'search_orders', after: null }] }) }) };
        const forgotten = { ...gone, name: 'otra', action: toolAction({ on: false }) };
        const g = toolGroups([gone, forgotten]);
        expect(g.review).toEqual([gone]);
        expect(g.unusable).toEqual([forgotten]);
        expect(g.off).toEqual([]);
    });

    it('la que quedó con otro nombre no sale también entre las apagadas', () => {
        const gone = { ...on, gone: true, action: toolAction({ on: false, change: change({ name: 'find_orders' }) }) };
        const renamed = appTool({ name: 'find_orders', hash: 'h9' });
        const g = toolGroups([gone, renamed, off]);
        expect(g.off).toEqual([off]);
        expect(renamedTo(gone, [gone, renamed, off])).toEqual(renamed);
    });

    it('busca sin tildes ni mayúsculas por cómo la llamamos, cómo la llama la app y lo que dice de ella', () => {
        const all = [on, off, { ...INVOICE, title: 'Cotización rápida' }];
        expect(toolGroups(all, 'cotizacion').off).toHaveLength(1);
        expect(toolGroups(all, 'LIST_ORD').off).toEqual([off]);
        expect(toolGroups(all, 'invoice for a').off).toHaveLength(1);
        expect(toolGroups(all, 'nada de esto')).toEqual({ review: [], on: [], off: [], unusable: [] });
    });
});

describe('el formulario de una herramienta', () => {
    it('parte de la propuesta: la que no dice que solo consulta le pregunta al equipo', () => {
        expect(draftOf(appTool())).toMatchObject({ name: 'Buscar pedidos', kind: 'read', permission: 'alone' });
        const d = draftOf(INVOICE);
        expect(d).toMatchObject({ kind: 'write', permission: 'team', when: 'Cuando haga falta crear factura y ya tengas los datos.' });
        expect(d.data).toEqual({
            customer_email: { label: 'Correo del cliente', from: 'email', value: '' },
            amount: { label: 'Valor', from: 'agent', value: '' },
            tags: { label: 'Etiquetas', from: 'agent', value: '' },
        });
    });

    it('la que ya se prendió vuelve con lo que se escribió, no con la propuesta', () => {
        const d = draftOf({ ...INVOICE, action: toolAction({ name: 'Facturar', when: 'Si paga.', kind: 'write', permission: 'customer', labels: { amount: 'Total' }, fill: { amount: { from: 'fixed', value: 90000 } } }) });
        expect(d).toMatchObject({ name: 'Facturar', when: 'Si paga.', permission: 'customer' });
        expect(d.data.amount).toEqual({ label: 'Total', from: 'fixed', value: '90000' });
        // Quitó la ficha a propósito: la propuesta no vuelve sola.
        expect(d.data.customer_email).toEqual({ label: 'Correo del cliente', from: 'agent', value: '' });
    });

    it('al cambiar qué hace vuelve al permiso que se propone: una que cambia algo nunca queda sola sin elegirlo', () => {
        const read = draftOf(appTool());
        expect(withKind(read, 'write').permission).toBe('team');
        expect(withKind({ ...read, kind: 'write', permission: 'customer' }, 'read').permission).toBe('alone');
        expect(withKind({ ...read, permission: 'team' }, 'read').permission).toBe('team');
    });

    it('dice qué falta antes de mandarlo', () => {
        const d = draftOf(INVOICE);
        expect(draftProblems(d, INVOICE.fields)).toEqual({});
        const bad = { ...d, name: ' ', when: '', data: { ...d.data, amount: { label: 'Valor', from: 'fixed' as const, value: ' ' } } };
        expect(draftProblems(bad, INVOICE.fields)).toEqual({ name: 'name', when: 'when', 'data.amount.value': 'value' });
    });

    it('manda lo que se vio y solo los datos que se cambiaron', () => {
        const d = draftOf(INVOICE);
        expect(payloadOf(INVOICE, d)).toEqual({
            tool: 'create_invoice',
            on: true,
            seen: 'h2',
            name: 'Crear factura',
            when: 'Cuando haga falta crear factura y ya tengas los datos.',
            kind: 'write',
            permission: 'team',
            data: { customer_email: { label: 'Correo del cliente', from: 'email' }, amount: { label: 'Valor', from: 'agent' }, tags: { label: 'Etiquetas', from: 'agent' } },
        });
        const fixed = payloadOf(INVOICE, { ...d, name: ' Facturar ', data: { ...d.data, amount: { label: '', from: 'fixed', value: '90000' } } }, 'viejo');
        expect(fixed).toMatchObject({ name: 'Facturar', was: 'viejo', data: { amount: { label: '', from: 'fixed', value: '90000' } } });
    });
});

describe('la app la cambió mientras alguien la miraba', () => {
    it('lo escrito se queda, lo nuevo parte de la propuesta y lo que ya no se puede llenar igual vuelve al agente', () => {
        const mine = { ...draftOf(INVOICE), when: 'Si ya pagó.', data: { ...draftOf(INVOICE).data, amount: { label: 'Total', from: 'fixed' as const, value: '90000' } } };
        const now = { ...INVOICE, fields: [appField(), appField({ key: 'amount', label: 'Valor', type: 'list', from_contact: false, fixable: false }), appField({ key: 'phone', label: 'Teléfono' })], proposal: { ...INVOICE.proposal, fill: { phone: 'phone' as const } } };
        const draft = settle(mine, now);
        expect(draft.when).toBe('Si ya pagó.');
        expect(draft.data).toEqual({
            customer_email: { label: 'Correo del cliente', from: 'email', value: '' },
            amount: { label: 'Total', from: 'agent', value: '' },
            phone: { label: 'Teléfono', from: 'phone', value: '' },
        });
    });
});

describe('volver a usar una que cambió', () => {
    const action = toolAction({ on: false, name: 'Facturar', when: 'Si paga.', kind: 'write', permission: 'customer', labels: { amount: 'Total', viejo: 'Ya no está' }, change: change() });

    it('con lo que ya tenía y como está ahora', () => {
        const tool = { ...INVOICE, action };
        expect(againPayload(tool, [tool])).toMatchObject({ tool: 'create_invoice', seen: 'h2', name: 'Facturar', permission: 'customer', data: { amount: { label: 'Total', from: 'agent' } } });
        expect(againPayload(tool, [tool])?.was).toBeUndefined();
    });

    it('si le cambiaron el nombre, con el nuevo', () => {
        const gone = { ...INVOICE, gone: true, action: { ...action, change: change({ name: 'make_invoice' }) } };
        const now = appTool({ ...INVOICE, name: 'make_invoice', hash: 'h3' });
        expect(againPayload(gone, [gone, now])).toMatchObject({ tool: 'make_invoice', was: 'create_invoice', seen: 'h3', name: 'Facturar' });
    });

    it('si ya no está o ya no se puede usar, no se ofrece', () => {
        const gone = { ...INVOICE, gone: true, action };
        expect(againPayload(gone, [gone])).toBeNull();
        const files = { ...INVOICE, why: 'files' as const, action };
        expect(againPayload(files, [files])).toBeNull();
    });

    it('si iba siempre lo mismo y ese dato ya no lo permite, hay que mirarla: no queda en manos de la IA sin que nadie lo diga', () => {
        const fill = { amount: { from: 'fixed' as const, value: 5 }, customer_email: { from: 'email' as const } };
        const list = { ...INVOICE, fields: [appField({ key: 'amount', label: 'Valor', type: 'list', fixable: false })], action: { ...action, fill } };
        expect(againPayload(list, [list])).toBeNull();
        const contact = { ...INVOICE, fields: [appField({ type: 'number', from_contact: false })], action: { ...action, fill } };
        expect(againPayload(contact, [contact])).toBeNull();
        // El que ya no recibe no estorba: no se manda.
        const less = { ...INVOICE, fields: [appField()], action: { ...action, fill } };
        expect(againPayload(less, [less])).toMatchObject({ data: { customer_email: { from: 'email' } } });
    });

    it('si pide un dato nuevo, alguien elige quién lo pone: en el formulario llega con lo que se propone', () => {
        const rows = [{ what: 'field_new', title: 'Teléfono', before: 'No lo pedía', after: 'Ahora es obligatorio' }];
        const asks = { ...INVOICE, fields: [...INVOICE.fields, appField({ key: 'phone', label: 'Teléfono' })], proposal: { ...INVOICE.proposal, fill: { customer_email: 'email' as const, phone: 'phone' as const } }, action: { ...action, change: change({ rows }) } };
        expect(againPayload(asks, [asks])).toBeNull();
        const draft = draftOf(asks);
        expect(draft.data.phone?.from).toBe('phone');
        // Los que ya pedía siguen como los dejó la persona.
        expect(draft.data.customer_email?.from).toBe('agent');
        expect(draft).toMatchObject({ name: 'Facturar', permission: 'customer' });
    });

    it('si ya no dice que solo consulta, no vuelve a usarse sola sin que alguien lo elija', () => {
        const rows = [{ what: 'reads', title: 'Lo que hace', before: 'La app decía que solo consulta', after: 'Ahora dice que también cambia algo' }];
        const writes = appTool({ reads: false, action: toolAction({ on: false, kind: 'read', permission: 'alone', change: change({ rows }) }) });
        expect(againPayload(writes, [writes])).toBeNull();
        expect(draftOf(writes)).toMatchObject({ kind: 'write', permission: 'team' });
        // Si ya estaba como «Cambia algo», eso lo eligió la persona.
        const chosen = appTool({ reads: false, action: toolAction({ on: false, kind: 'write', permission: 'customer', change: change({ rows }) }) });
        expect(draftOf(chosen)).toMatchObject({ kind: 'write', permission: 'customer' });
        expect(againPayload(chosen, [chosen])).toMatchObject({ permission: 'customer' });
    });
});

describe('una app en la lista', () => {
    it('dice lo que más importa: entrar, que no contesta, lo que cambió o cuánto usa', () => {
        expect(rowState(appSummary({ status: 'login', changed: 2 }))).toBe('login');
        expect(rowState(appSummary({ status: 'down', changed: 2 }))).toBe('down');
        expect(rowState(appSummary({ changed: 2, on: 1 }))).toBe('review');
        expect(rowState(appSummary({ on: 1 }))).toBe('on');
        expect(rowState(appSummary())).toBe('none');
    });
});

describe('el botón que arregla una app caída', () => {
    const of = (patch: Parameters<typeof appSummary>[0]) => fixOf(appSummary(patch));

    it('volver a entrar, cambiar la clave, cambiar el enlace o revisar', () => {
        expect(of({ status: 'login', auth: 'login', service: 'make', problem: 'auth' })).toBe('login');
        expect(of({ status: 'login', auth: 'key', problem: 'auth' })).toBe('key');
        expect(of({ status: 'login', auth: 'none', service: 'n8n', problem: 'auth' })).toBe('key');
        expect(of({ status: 'down', auth: 'key', service: 'n8n', problem: 'gone' })).toBe('link');
        expect(of({ status: 'down', auth: 'key', service: 'n8n', problem: 'timeout' })).toBe('check');
        // Las que tienen un solo enlace para todos no lo cambian.
        expect(of({ status: 'down', auth: 'login', service: 'make', problem: 'gone' })).toBe('check');
    });
});

describe('la vuelta de entrar con la cuenta', () => {
    const at = (query: string) => loginReturn(new URLSearchParams(query));

    it('lee cómo salió y para cuál app', () => {
        expect(at('seccion=atiende&parte=acciones')).toBeNull();
        expect(at('app=apg_1&entrada=ok')).toEqual({ status: 'ok', app: 'apg_1', reason: null, service: null });
        expect(at('entrada=cancelada&servicio=make')).toEqual({ status: 'cancelada', app: null, reason: null, service: 'make' });
        expect(at('entrada=error&motivo=tope&servicio=notion')).toEqual({ status: 'error', app: null, reason: 'tope', service: 'notion' });
    });

    it('lo que no conoce no se muestra tal cual', () => {
        expect(at('entrada=error&motivo=%3Cb%3E&servicio=otra')).toEqual({ status: 'error', app: null, reason: 'entrada', service: 'other' });
        expect(at('entrada=loquesea')).toBeNull();
    });
});
