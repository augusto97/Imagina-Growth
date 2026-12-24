import { describe, expect, it } from 'vitest';
import {
    actionName,
    actionPayload,
    actionProblems,
    activationBlock,
    type ActionDraft,
    type AgentAction,
    draftOf,
    emptyField,
    errorKey,
    forbiddenHeader,
    insertText,
    lastTest,
    missingSamples,
    outgoingData,
    placeholdersIn,
    runTone,
    sampleValues,
    sandboxActionCalls,
    secretMovesTo,
    slugKey,
    stepsWithProblems,
    toolOptions,
    uniqueKey,
    urlAuthority,
    urlProblem,
    utf8Bytes,
} from './actions';

/* Acciones propias (0.22.0): la validación del editor espeja `SaveAgentAction` (docs/diseno/acciones-revisor.md §3.1). */

const action: AgentAction = {
    id: 'a1',
    key: 'rastreo',
    type: 'http',
    system: 'api.mitienda.co',
    detail: {},
    name: 'Consultar mi envío',
    kind: 'read',
    permission: 'alone',
    mode: 'off',
    status: 'draft',
    when: 'Cuando el cliente pregunta por su envío y da el número de guía.',
    fields: [{ key: 'guia', label: 'Número de guía', type: 'string', required: true, description: null, from_customer: true }],
    request: { method: 'GET', url: 'https://api.mitienda.co/envios/{{guia}}', headers: { 'X-Tienda': 'centro' }, body: null, test_url: null },
    auth_type: 'bearer',
    auth_header: null,
    auth_configured: true,
    auth_hint: '4f2a',
    response_fields: [{ path: 'estado', label: 'estado' }],
    confirm_template: null,
    done_template: null,
    tested_at: '2026-12-06T10:00:00Z',
    test_result: { ok: true, http_status: 200, ms: 320, error: null },
    tested_current: true,
    uses_30d: 12,
    last_used_at: null,
};

function draft(patch: Partial<ActionDraft> = {}): ActionDraft {
    return { ...draftOf(action), ...patch };
}

describe('acciones: los textos con {{…}}', () => {
    it('saca los nombres sin repetir y sin espacios', () => {
        expect(placeholdersIn('Hola {{ contacto.nombre }}, tu guía {{guia}} y {{guia}}')).toEqual(['contacto.nombre', 'guia']);
        expect(placeholdersIn(null)).toEqual([]);
    });

    it('arma claves desde un nombre y no repite', () => {
        expect(slugKey('Número de guía')).toBe('numero_de_guia');
        expect(slugKey('  ¿Cuál es tu pedido? ')).toBe('cual_es_tu_pedido');
        expect(slugKey('x'.repeat(40))).toHaveLength(32);
        expect(uniqueKey('guia', ['guia', 'guia_2'])).toBe('guia_3');
        expect(uniqueKey('', [])).toBe('dato');
        expect(uniqueKey('', ['dato'])).toBe('dato_2');
        expect(emptyField(['dato']).key).toBe('dato_2');
    });

    it('inserta una variable donde está el cursor', () => {
        expect(insertText('Hola !', '{{guia}}', 5, 5)).toEqual({ text: 'Hola {{guia}}!', cursor: 13 });
        expect(insertText('abc', 'X', null, null)).toEqual({ text: 'abcX', cursor: 4 });
        expect(insertText('abcdef', 'X', 1, 3)).toEqual({ text: 'aXdef', cursor: 2 });
    });
});

describe('acciones: la URL y los encabezados', () => {
    it('solo HTTPS, con un servidor de verdad y sin {{…}} en el servidor', () => {
        expect(urlProblem('https://api.mitienda.co/envios/{{guia}}?x={{guia}}')).toBeNull();
        expect(urlProblem('')).toBe('required');
        expect(urlProblem('http://api.mitienda.co/x')).toBe('https');
        expect(urlProblem('https://{{dominio}}.mitienda.co/x')).toBe('placeholderHost');
        expect(urlProblem('https://api.{{guia}}/x')).toBe('placeholderHost');
        expect(urlProblem('https://localhost/x')).toBe('invalid');
        expect(urlProblem('https://usuario:clave@api.mitienda.co/x')).toBe('invalid');
        expect(urlProblem(`https://api.mitienda.co/${'a'.repeat(2001)}`)).toBe('tooLong');
        expect(urlAuthority('https://api.mitienda.co:8443/envios?x=1')).toBe('api.mitienda.co:8443');
    });

    it('la autenticación, las cookies y lo que suena a secreto no van como encabezado suelto', () => {
        for (const name of ['Authorization', 'cookie', 'X-Api-Key', 'X-Token', 'client_secret', 'X-Auth-User']) expect(forbiddenHeader(name)).toBe(true);
        for (const name of ['Accept', 'X-Tienda', 'Content-Language']) expect(forbiddenHeader(name)).toBe(false);
    });

    it('cuenta el cuerpo en bytes (las tildes pesan doble)', () => {
        expect(utf8Bytes('á')).toBe(2);
        expect(utf8Bytes('abc')).toBe(3);
    });
});

describe('acciones: lo que impide guardar', () => {
    it('una acción bien hecha no tiene problemas', () => {
        expect(actionProblems(draft())).toEqual({});
    });

    it('la clave, el nombre, cuándo usarla y los topes', () => {
        const p = actionProblems(draft({ key: 'Rastreo!', name: '', when: 'x'.repeat(601) }));
        expect(p.key?.key).toBe('keyFormat');
        expect(p.name?.key).toBe('required');
        expect(p.when).toEqual({ key: 'tooLong', values: { max: 600 } });
    });

    it('hasta 8 datos, sin claves repetidas, y las listas con opciones', () => {
        const nine = Array.from({ length: 9 }, (_, i) => ({ ...emptyField(), key: `dato_${String(i)}`, label: `Dato ${String(i)}` }));
        expect(actionProblems(draft({ fields: nine })).fields).toEqual({ key: 'tooMany', values: { max: 8 } });
        const repeated = [
            { ...emptyField(), key: 'guia', label: 'Guía' },
            { ...emptyField(), key: 'guia', label: 'Otra' },
        ];
        expect(actionProblems(draft({ fields: repeated }))['fields.1.key']?.key).toBe('keyRepeated');
        const list = [{ ...emptyField(), key: 'guia', label: 'Guía', type: 'enum' as const, options: ' , ' }];
        expect(actionProblems(draft({ fields: list }))['fields.0.options']?.key).toBe('optionsRequired');
    });

    it('los {{…}} solo nombran datos, variables del chat o, en el mensaje final, la respuesta', () => {
        expect(actionProblems(draft({ url: 'https://api.mitienda.co/envios/{{pedido}}' }))['request.url']).toEqual({ key: 'unknownPlaceholder', values: { list: '{{pedido}}' } });
        expect(actionProblems(draft({ url: 'https://api.mitienda.co/envios/{{contacto.nombre}}' }))).toEqual({});
        // La respuesta solo vale en el mensaje de «hecho».
        const write = draft({ kind: 'write', method: 'POST', body: '{"guia":"{{guia}}"}', confirm_template: '¿Cambio la dirección de la guía {{guia}}?', done_template: 'Listo: {{respuesta.estado}}' });
        expect(actionProblems(write)).toEqual({});
        expect(actionProblems({ ...write, confirm_template: 'Quedó {{respuesta.estado}}' }).confirm_template?.key).toBe('unknownPlaceholder');
        // Las variables que manda el hub mandan.
        expect(actionProblems(draft({ url: 'https://api.mitienda.co/{{contacto.nombre}}' }), ['conversacion.id'])['request.url']?.key).toBe('unknownPlaceholder');
    });

    it('las que cambian algo piden el mensaje de confirmación, y el cuerpo es JSON de hasta 4 KB', () => {
        const write = draft({ kind: 'write', method: 'POST' });
        expect(actionProblems(write).confirm_template?.key).toBe('required');
        expect(actionProblems({ ...write, confirm_template: 'Ok', body: '{guia: 1}' })['request.body']?.key).toBe('bodyJson');
        expect(actionProblems({ ...write, confirm_template: 'Ok', body: `"${'á'.repeat(2100)}"` })['request.body']).toEqual({ key: 'bodyTooLarge', values: { max: 4 } });
        // Con GET no se manda cuerpo y no se revisa.
        expect(actionProblems(draft({ body: '{nada' }))).toEqual({});
    });

    it('encabezados prohibidos, repetidos o de más; y el secreto que falta', () => {
        const p = actionProblems(
            draft({
                headers: [
                    { name: 'Authorization', value: 'x' },
                    { name: 'Accept', value: 'x' },
                    { name: 'accept', value: 'y' },
                ],
            }),
        );
        expect(p['request.headers.0.name']?.key).toBe('headerSecret');
        expect(p['request.headers.2.name']?.key).toBe('headerRepeated');
        // Los encabezados no llevan datos del chat: el hub los rechaza igual.
        expect(actionProblems(draft({ headers: [{ name: 'X-Pedido', value: '{{pedido}}' }] }))['request.headers.0.value']?.key).toBe('headerPlaceholder');
        const eleven = Array.from({ length: 11 }, (_, i) => ({ name: `X-H${String(i)}`, value: '1' }));
        expect(actionProblems(draft({ headers: eleven }))['request.headers']).toEqual({ key: 'tooMany', values: { max: 10 } });
        expect(actionProblems(draft({ auth_type: 'header', auth_header: '' })).auth_header?.key).toBe('required');
        expect(actionProblems(draft({ secret: { mode: 'set', value: ' ', user: '', password: '' } })).auth_secret?.key).toBe('secretRequired');
        expect(actionProblems(draft({ auth_type: 'basic', secret: { mode: 'set', value: '', user: 'a:b', password: 'c' } })).auth_secret?.key).toBe('basicUser');
        expect(actionProblems(draft({ secret: { mode: 'remove', value: '', user: '', password: '' } })).auth_secret?.key).toBe('secretRemoved');
        expect(actionProblems(draft({ auth_type: 'none', secret: { mode: 'remove', value: '', user: '', password: '' } }))).toEqual({});
    });

    it('la ruta de un dato puede llevar el nombre de una columna, con espacios y signos (0.90.0)', () => {
        const path = (value: string) => actionProblems(draft({ response_fields: [{ path: value, label: 'precio' }] }))['response_fields.0.path']?.key;
        expect(path('records.0.fields.Precio de venta ($)')).toBeUndefined();
        expect(path('data.estado')).toBeUndefined();
        expect(path('.estado')).toBe('pathFormat');
        expect(path('data.{estado}')).toBe('pathFormat');
    });

    it('la fecha de hoy y el enlace del chat son datos del chat, y se dice que salen (0.90.0)', () => {
        const d = draft({ url: 'https://api.mitienda.co/pedidos?dia={{fecha.hoy}}&chat={{conversacion.enlace}}', fields: [], headers: [] });
        expect(actionProblems(d)).toEqual({});
        expect(outgoingData(d).variables).toEqual(['fecha.hoy', 'conversacion.enlace']);
    });

    it('dice en qué pasos hay algo por arreglar', () => {
        const p = actionProblems(draft({ name: '', url: 'http://x.co', response_fields: [{ path: '', label: 'estado' }] }));
        expect(stepsWithProblems(p)).toEqual(['what', 'call', 'response']);
    });
});

describe('acciones: lo que se guarda', () => {
    it('lo de una consulta, sin el secreto si no cambia', () => {
        const payload = actionPayload(draft());
        expect(payload).toMatchObject({
            key: 'rastreo',
            kind: 'read',
            confirm_template: null,
            done_template: null,
            request: { method: 'GET', url: 'https://api.mitienda.co/envios/{{guia}}', headers: { 'X-Tienda': 'centro' }, body: null, test_url: null },
            auth_type: 'bearer',
            auth_header: null,
        });
        expect('auth_secret' in payload).toBe(false);
        expect(payload.fields[0]).toEqual({ key: 'guia', label: 'Número de guía', type: 'string', required: true, description: null, from_customer: true });
    });

    it('el secreto nuevo, el de usuario y contraseña, y quitarlo', () => {
        expect(actionPayload(draft({ secret: { mode: 'set', value: ' tok ', user: '', password: '' } })).auth_secret).toBe('tok');
        expect(actionPayload(draft({ auth_type: 'basic', secret: { mode: 'set', value: '', user: 'ana', password: 'p:1' } })).auth_secret).toBe('ana:p:1');
        expect(actionPayload(draft({ secret: { mode: 'remove', value: '', user: '', password: '' } })).auth_secret).toBeNull();
        expect(actionPayload(draft({ auth_type: 'none' })).auth_secret).toBeUndefined();
    });

    it('las que cambian algo llevan cuerpo, URL de prueba y mensajes; las listas, sus opciones', () => {
        const payload = actionPayload(
            draft({
                kind: 'write',
                method: 'POST',
                body: ' {"a":1} ',
                test_url: 'https://pruebas.mitienda.co/x',
                confirm_template: ' ¿Confirmo? ',
                done_template: 'Hecho',
                fields: [{ ...emptyField(), key: 'talla', label: 'Talla', type: 'enum', options: 'S, M, m, L' }],
            }),
        );
        expect(payload.request.body).toBe('{"a":1}');
        expect(payload.request.test_url).toBe('https://pruebas.mitienda.co/x');
        expect(payload.confirm_template).toBe('¿Confirmo?');
        expect(payload.fields[0]?.options).toEqual(['S', 'M', 'L']);
    });

    it('una nueva empieza como consulta GET, y una guardada se puede editar sin perder nada', () => {
        expect(draftOf(null)).toMatchObject({ kind: 'read', method: 'GET', fields: [], secret: { mode: 'set' } });
        const again = draftOf({ ...action, request: { ...action.request, headers: [{ name: 'Accept', value: 'json' }] } });
        expect(again.headers).toEqual([{ name: 'Accept', value: 'json' }]);
        expect(again.secret.mode).toBe('keep');
    });

    it('dice qué datos salen hacia su sistema', () => {
        const d = draft({
            url: 'https://api.mitienda.co/envios/{{guia}}?c={{contacto.telefono}}',
            fields: [
                { ...emptyField(), key: 'guia', label: 'Número de guía' },
                { ...emptyField(), key: 'nota', label: 'Nota', from_customer: false },
            ],
            headers: [{ name: 'X-Nota', value: '{{nota}}' }],
        });
        expect(outgoingData(d)).toEqual({ host: 'api.mitienda.co', customer: ['Número de guía'], fields: ['Nota'], variables: ['contacto.telefono'] });
    });
});

describe('acciones: probar y activar', () => {
    it('se activa solo con la prueba de esta versión correcta y sin cambios', () => {
        expect(activationBlock(action, false)).toBeNull();
        expect(activationBlock(action, true)).toBe('unsaved');
        expect(activationBlock(null, false)).toBe('unsaved');
        expect(activationBlock({ ...action, tested_current: false }, false)).toBe('untested');
        expect(activationBlock({ ...action, test_result: null }, false)).toBe('untested');
        expect(activationBlock({ ...action, test_result: { ok: false, http_status: 500, ms: 10, error: 'http_5xx' } }, false)).toBe('failed');
    });

    it('la última prueba en palabras', () => {
        expect(lastTest(action)).toEqual({ state: 'ok', at: '2026-12-06T10:00:00Z', ms: 320, error: 'other', current: true });
        expect(lastTest({ ...action, test_result: null }).state).toBe('never');
        expect(lastTest({ ...action, test_result: { ok: false, http_status: null, ms: 8000, error: 'timeout' } }).error).toBe('timeout');
        // Las que se frenaron antes de llamar también dicen por qué en el historial (0.90.0).
        expect([errorKey('not_from_customer'), errorKey('already_done')]).toEqual(['not_from_customer', 'already_done']);
        expect(errorKey('inventado')).toBe('other');
        expect(errorKey(null)).toBe('other');
    });

    it('los valores de ejemplo con su tipo, y los que faltan', () => {
        const fields = [
            { key: 'guia', type: 'string' as const, required: true, label: 'Guía' },
            { key: 'cantidad', type: 'integer' as const, required: true, label: 'Cantidad' },
            { key: 'regalo', type: 'boolean' as const, required: false, label: 'Regalo' },
        ];
        expect(sampleValues(fields, { guia: ' 123 ', cantidad: '2', regalo: 'true' })).toEqual({ guia: '123', cantidad: 2, regalo: true });
        expect(missingSamples(fields, { guia: '1' })).toEqual(['Cantidad']);
    });

    it('el tono de cada estado de una ejecución', () => {
        expect(runTone('succeeded')).toBe('success');
        expect(runTone('failed')).toBe('destructive');
        expect(runTone('awaiting_confirmation')).toBe('warning');
        expect(runTone('simulated')).toBe('info');
        expect(runTone('expired')).toBe('secondary');
    });
});

describe('acciones en el resto del estudio', () => {
    it('los procedimientos pueden usar las acciones activas por su nombre', () => {
        const list = [action, { ...action, key: 'cambio', status: 'active' as const, name: 'Cambiar dirección' }];
        expect(toolOptions(['search_products'], list)).toEqual(['search_products', 'action_cambio']);
        expect(toolOptions(['action_cambio'], list)).toEqual(['action_cambio']);
        expect(actionName('action_cambio', list)).toBe('Cambiar dirección');
        expect(actionName('action_borrada', list)).toBe('borrada');
        expect(actionName('search_products', list)).toBeNull();
    });

    it('lo que hizo cada acción en «Pruébalo»', () => {
        const calls = sandboxActionCalls(
            [
                { name: 'search_products', input: {}, output: '[]', error: null },
                { name: 'action_rastreo', input: { guia: '1' }, output: '{"ok":true,"values":{"estado":"En camino"}}', error: null },
                { name: 'action_cambio', input: {}, output: '{"needs_confirmation":true,"summary":"¿Cambio la dirección a Calle 1?"}', error: null },
                { name: 'action_rastreo', input: {}, output: '{"ok":false,"error":"timeout"}', error: null },
                { name: 'action_rastreo', input: {}, output: '{"ok":false,"note":"El cliente no dijo la guía"}', error: null },
            ],
            [action],
        );
        expect(calls.map((c) => [c.name, c.kind, c.ok])).toEqual([
            ['Consultar mi envío', 'read', true],
            ['cambio', 'confirm', true],
            ['Consultar mi envío', 'read', false],
            ['Consultar mi envío', 'rejected', false],
        ]);
        expect(calls[1]?.summary).toBe('¿Cambio la dirección a Calle 1?');
        expect(calls[2]?.error).toBe('timeout');
    });
});

describe('la clave guardada es de un sitio (0.90.0)', () => {
    const saved = { ...action, request: { ...action.request, test_url: 'https://pruebas.mitienda.co/envios' } };
    const moved = (patch: Partial<ActionDraft>) => secretMovesTo({ ...draftOf(saved), ...patch }, saved);

    it('no va a otro sitio, a otro puerto ni a un subdominio; dentro del mismo, sí', () => {
        expect(moved({})).toBeNull();
        expect(moved({ url: 'https://API.mitienda.co/v2/envios?x=1' })).toBeNull();
        expect(moved({ url: 'https://pruebas.mitienda.co/v2' })).toBeNull();
        expect(moved({ url: 'https://otra.co/envios/{{guia}}' })).toBe('otra.co');
        expect(moved({ url: 'https://api.mitienda.co:8443/envios' })).toBe('api.mitienda.co:8443');
        expect(moved({ url: 'https://robo.api.mitienda.co/envios' })).toBe('robo.api.mitienda.co');
        // La de prueba solo cuenta en las que cambian algo; sin clave o a medio escribir, no hay nada que decir.
        expect(moved({ kind: 'write', test_url: 'https://otra.co/prueba' })).toBe('otra.co');
        expect(moved({ kind: 'read', test_url: 'https://otra.co/prueba' })).toBeNull();
        expect(moved({ auth_type: 'none', url: 'https://otra.co/envios' })).toBeNull();
        expect(moved({ url: 'https://ot' })).toBeNull();
        expect(secretMovesTo(draftOf(saved), null)).toBeNull();
        expect(secretMovesTo({ ...draftOf(saved), url: 'https://otra.co/envios' }, { ...saved, auth_configured: false })).toBeNull();
    });

    it('no deja guardar hasta escribir la del sitio nuevo', () => {
        const other = { ...draftOf(saved), url: 'https://otra.co/envios/{{guia}}' };
        expect(actionProblems(other, undefined, saved).auth_secret).toEqual({ key: 'secretMoved', values: { host: 'otra.co' } });
        expect(actionProblems({ ...other, secret: { mode: 'set', value: 'la-de-otra', user: '', password: '' } }, undefined, saved)).toEqual({});
    });
});
