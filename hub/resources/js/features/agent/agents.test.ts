import { beforeAll, describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import {
    accountChannelTag,
    type AgentLookup,
    type AgentRow,
    agentBadge,
    agentChangeText,
    agentDraftProblem,
    agentLabel,
    agentSettingsView,
    agentState,
    agentUpdatePayload,
    applySettingsPatch,
    byAgentRows,
    customizeStart,
    draftOfAgent,
    emptyConditions,
    inherits,
    isEmptyUpdate,
    limitError,
    limitState,
    moveItem,
    normalizeAgents,
    normalizeConditions,
    partScope,
    procedureAgentsText,
    procedureForAgent,
    resolvedShare,
    roleLine,
    ruleAlways,
    ruleParts,
    rulePayload,
    ruleProblem,
    rulesSummary,
    ruleText,
    templateTitle,
    sandboxAgentLines,
    selectedAgent,
    sharedSections,
    simulateSummary,
    skippedRule,
    transferTargets,
    withAgent,
} from './agents';
import type { AgentSettings } from './types';

/* Varios agentes por función (0.23.0): la lógica pura del estudio (herencia, reglas, nombres, plan y respuestas). */

const t = i18n.t.bind(i18n);

beforeAll(async () => {
    await loadAllTexts();
    await i18n.changeLanguage('es-CO');
});

function agent(patch: Partial<AgentRow> = {}): AgentRow {
    return {
        key: 'soporte',
        name: 'Soporte',
        role: 'support',
        avatar: '🧰',
        description: 'Pedidos, envíos y cambios.',
        status: 'active',
        is_new: false,
        pending_delete: false,
        own: { persona_name: null, personality: null, scope: null, instruction_sections: null, skills: null, actions: null, discount_rules: null, follow_up: null, max_steps: null },
        transfer: { enabled: true, to: null, when: null },
        handoff_assignees: [],
        stats_30d: { chats: 10, resolved: 7, handoffs: 2, cases: 0, transfers_out: 1, transfers_in: 0, avg_score: 4.2, revenue: '350000', orders: 3 },
        ...patch,
    };
}

const principal = {
    enabled: true,
    default_mode: 'auto',
    persona_name: 'Sofía',
    avatar: '🤖',
    scope: null,
    personality: { style: 'friendly', address: 'tu', emojis: 'few', length: 'short' },
    instruction_sections: [
        { key: 'general', title: 'General', body: 'Saluda por el nombre.', conditions: null, shared: false },
        { key: 'marca', title: 'Marca', body: 'Nunca prometas tiempos de entrega.', conditions: null, shared: true },
    ],
    skills: { products: true, cart: true, orders: true, loyalty: false, booking: false, qualification: false, quotes: false, knowledge: true, files: true, reviews: true },
    discount_rules: { enabled: false, coupon_code: null, min_subtotal: null, description: null },
    follow_up: { enabled: false },
    max_steps: 6,
} as unknown as AgentSettings;

const lookup: AgentLookup = {
    main: { key: 'main', name: 'Principal', avatar: '🤖' },
    agents: [
        { key: 'soporte', name: 'Soporte', avatar: '🧰' },
        { key: 'cobranza', name: 'Cobranza', avatar: '💳' },
    ],
    accounts: [{ id: 'cha_1', channel: 'whatsapp', name: 'Ventas Bogotá' }],
};

describe('nombres y respuestas de la API', () => {
    it('agentLabel pone el robot si no tiene emoji y agentBadge cae al principal o a la clave', () => {
        expect(agentLabel({ name: 'Soporte', avatar: '🧰' })).toBe('🧰 Soporte');
        expect(agentLabel({ name: 'Ventas', avatar: '  ' })).toBe('🤖 Ventas');
        expect(agentBadge('main', lookup)).toBe(lookup.main);
        expect(agentBadge(null, lookup)).toBe(lookup.main);
        expect(agentBadge('borrado', lookup)).toEqual({ key: 'borrado', name: 'borrado', avatar: null });
    });

    it('normalizeAgents deja todo en su forma y un hub sin la 0.23.0 se ve «sin agentes»', () => {
        expect(normalizeAgents(undefined)).toEqual({ agents: [], main_stats: null, routing: [], limits: { max: 0, used: 0, upgrade_plan: null }, templates: [], topics: [], accounts: [] });
        expect(normalizeAgents({ main_stats_30d: { chats: 4, resolved: 3, revenue: '9000' } }).main_stats).toMatchObject({ chats: 4, resolved: 3, handoffs: 0, revenue: '9000', avg_score: null });
        const data = normalizeAgents({
            agents: [{ key: 'soporte', name: 'Soporte', role: 'otro', status: 'paused', own: { scope: 'Pedidos' } }, { name: 'sin clave' }],
            routing: [{ agent: 'soporte', conditions: { channels: ['whatsapp', 'fax'], topic: 'custom', topic_text: 'devoluciones' } }, { conditions: {} }],
            limits: { max: 3, used: 1, upgrade_plan: { name: 'Crecer' } },
            templates: [{ role: 'sales', name: 'Ventas', available: false, reason: 'Necesita tienda' }],
        });
        expect(data.agents).toHaveLength(1);
        expect(data.agents[0]).toMatchObject({ key: 'soporte', role: 'custom', status: 'paused', transfer: { enabled: true, to: null, when: null } });
        expect(data.agents[0]?.own.scope).toBe('Pedidos');
        expect(data.agents[0]?.own.skills).toBeNull();
        expect(data.routing).toEqual([
            { agent: 'soporte', conditions: { channels: ['whatsapp'], accounts: [], source: 'any', customer: 'any', hours: 'any', topic: 'custom', topic_text: 'devoluciones' } },
        ]);
        expect(data.limits).toEqual({ max: 3, used: 1, upgrade_plan: 'Crecer' });
        expect(data.templates[0]).toMatchObject({ role: 'sales', available: false, reason: 'Necesita tienda' });
    });

    it('normalizeConditions solo guarda el texto del tema si es propio', () => {
        expect(normalizeConditions({ topic: 'order', topic_text: 'x', source: 'ad', hours: 'closed' })).toMatchObject({ topic: 'order', topic_text: null, source: 'ad', hours: 'closed' });
        expect(normalizeConditions(null)).toEqual(emptyConditions());
    });
});

describe('herencia: «Usa lo del principal» y «Personalizar»', () => {
    it('null o sin llegar es heredar', () => {
        expect(inherits({ scope: null }, 'scope')).toBe(true);
        expect(inherits({}, 'skills')).toBe(true);
        expect(inherits({ max_steps: 4 }, 'max_steps')).toBe(false);
    });

    it('personalizar empieza con lo del principal; las instrucciones sin las compartidas y las acciones con las activas', () => {
        const sections = customizeStart('instruction_sections', principal);
        expect(sections.map((s) => s.key)).toEqual(['general']);
        expect(sections[0]?.shared).toBe(false);
        expect(customizeStart('actions', principal, ['rastreo', 'garantia'])).toEqual(['rastreo', 'garantia']);
        const skills = customizeStart('skills', principal);
        skills.cart = false;
        expect(principal.skills.cart).toBe(true);
    });

    it('la vista del agente es lo del principal con lo suyo encima; las secciones compartidas van aparte', () => {
        const draft = draftOfAgent(agent({ own: { ...agent().own, persona_name: 'Tomás', max_steps: 3 } }));
        const view = agentSettingsView(principal, draft);
        expect(view.persona_name).toBe('Tomás');
        expect(view.max_steps).toBe(3);
        expect(view.avatar).toBe('🧰');
        expect(view.skills).toBe(principal.skills);
        expect(view.instruction_sections?.map((s) => s.key)).toEqual(['general']);
        expect(sharedSections(principal).map((s) => s.key)).toEqual(['marca']);
    });

    it('un cambio de la pantalla del principal llega solo a lo propio y al emoji', () => {
        const draft = draftOfAgent(agent());
        const next = applySettingsPatch(draft, { avatar: '🛠️', scope: 'Garantías', enabled: false });
        expect(next.avatar).toBe('🛠️');
        expect(next.own.scope).toBe('Garantías');
        expect(next).not.toHaveProperty('enabled');
    });

    it('al guardar solo va lo que cambió; volver a heredar manda null y las secciones van sin la marca de compartir', () => {
        const original = agent({ own: { ...agent().own, scope: 'Pedidos' } });
        const draft = draftOfAgent(original);
        expect(isEmptyUpdate(agentUpdatePayload(original, draft))).toBe(true);
        draft.name = '  Soporte y envíos ';
        draft.own.scope = null;
        draft.own.instruction_sections = [
            { key: 'a', title: ' Cambios ', body: ' Pide la foto. ', conditions: null, shared: true } as never,
            { key: 'b', title: 'Vacía', body: '   ', conditions: null } as never,
        ];
        draft.transfer = { enabled: true, to: null, when: '  ' };
        const payload = agentUpdatePayload(original, draft);
        expect(payload.name).toBe('Soporte y envíos');
        expect(payload.own?.scope).toBeNull();
        expect(payload.own?.instruction_sections).toEqual([{ key: 'a', title: 'Cambios', body: 'Pide la foto.', conditions: null }]);
        expect(payload).not.toHaveProperty('transfer');
        expect(payload).not.toHaveProperty('description');
    });

    it('agentDraftProblem pide el nombre y respeta los topes', () => {
        const draft = draftOfAgent(agent());
        expect(agentDraftProblem(draft)).toBeNull();
        expect(agentDraftProblem({ ...draft, name: '  ' })).toBe('name');
        expect(agentDraftProblem({ ...draft, name: 'x'.repeat(41) })).toBe('nameLong');
        expect(agentDraftProblem({ ...draft, transfer: { ...draft.transfer, when: 'x'.repeat(301) } })).toBe('whenLong');
    });
});

describe('el estudio con varios agentes', () => {
    it('partScope: lo de cada agente, lo compartido y lo del estudio entero', () => {
        expect(partScope('conocimiento', 'instrucciones')).toBe('agent');
        expect(partScope('conocimiento', 'procedimientos')).toBe('agent');
        expect(partScope('conocimiento', 'biblioteca')).toBe('shared');
        // La página de ayuda es una por negocio, no por agente (0.91.0).
        expect(partScope('conocimiento', 'ayuda')).toBe('shared');
        expect(partScope('atiende', 'personalidad')).toBe('agent');
        expect(partScope('atiende', 'horario')).toBe('shared');
        expect(partScope('atiende', 'avisos')).toBe('shared');
        expect(partScope('atiende', 'ordenar')).toBe('shared');
        // Los comentarios de las redes tienen una sola forma de responder para todo el negocio (0.86.0).
        expect(partScope('atiende', 'comentarios')).toBe('shared');
        expect(partScope('probar', 'chat')).toBe('agent');
        expect(partScope('probar', 'casos')).toBe('global');
        expect(partScope('revisar', null)).toBe('shared');
        expect(partScope('agentes', null)).toBe('global');
    });

    it('el agente de la URL: solo uno que existe; el principal va sin `agente`', () => {
        const agents = [{ key: 'soporte' }];
        expect(selectedAgent(new URLSearchParams('seccion=atiende&agente=soporte'), agents)).toBe('soporte');
        expect(selectedAgent(new URLSearchParams('agente=borrado'), agents)).toBe('main');
        expect(withAgent(new URLSearchParams('seccion=atiende'), 'soporte').toString()).toBe('seccion=atiende&agente=soporte');
        expect(withAgent(new URLSearchParams('seccion=atiende&agente=soporte'), 'main').toString()).toBe('seccion=atiende');
    });

    it('estado, orden y a quién puede pasar el chat', () => {
        expect(agentState(agent({ pending_delete: true, is_new: true }))).toBe('deleting');
        expect(agentState(agent({ is_new: true }))).toBe('new');
        expect(agentState(agent({ status: 'paused' }))).toBe('paused');
        expect(moveItem(['a', 'b', 'c'], 0, 1)).toEqual(['b', 'a', 'c']);
        expect(moveItem(['a', 'b'], 0, -1)).toEqual(['a', 'b']);
        const agents = [agent(), agent({ key: 'cobranza', status: 'paused' }), agent({ key: 'ventas' })];
        expect(transferTargets('soporte', agents)).toEqual(['main', 'ventas']);
        expect(transferTargets('main', agents)).toEqual(['soporte', 'ventas']);
    });

    it('procedimientos: null es de todos; una lista vacía, de ninguno', () => {
        expect(procedureForAgent(null, 'soporte')).toBe(true);
        expect(procedureForAgent(undefined, 'soporte')).toBe(true);
        expect(procedureForAgent(['main'], 'soporte')).toBe(false);
        expect(procedureForAgent(['main', 'soporte'], 'soporte')).toBe(true);
        expect(procedureAgentsText(t, null, lookup)).toBe('Todos los agentes');
        expect(procedureAgentsText(t, [], lookup)).toBe('Ningún agente');
        expect(procedureAgentsText(t, ['main', 'cobranza'], lookup)).toBe('🤖 Principal, 💳 Cobranza');
    });
});

describe('«A quién va cada chat»', () => {
    it('una regla se lee como una frase', () => {
        const rule = {
            agent: 'soporte',
            conditions: { ...emptyConditions(), channels: ['whatsapp', 'instagram'] as never, customer: 'returning' as const, topic: 'order' as const },
        };
        expect(ruleText(t, rule, lookup)).toBe('Si llega por WhatsApp o Instagram y es un cliente que ya compró y pregunta por un pedido que ya hizo → 🧰 Soporte');
        expect(ruleParts(t, rule.conditions, lookup).map((p) => p.key)).toEqual(['channels', 'customer', 'topic']);
        expect(ruleText(t, { agent: 'cobranza', conditions: emptyConditions() }, lookup)).toBe('Todos los chats → 💳 Cobranza');
    });

    it('cuentas, anuncio, horario y un tema propio', () => {
        const c = { ...emptyConditions(), accounts: ['cha_1', 'cha_x'], source: 'ad' as const, hours: 'closed' as const, topic: 'custom' as const, topic_text: 'devoluciones' };
        expect(ruleText(t, { agent: 'soporte', conditions: c }, lookup)).toBe(
            'Si llega a Ventas Bogotá o un número que ya no está y viene de un anuncio y fuera de tu horario y habla de devoluciones → 🧰 Soporte',
        );
        expect(rulesSummary(t, 'soporte', [{ agent: 'soporte', conditions: c }, { agent: 'cobranza', conditions: emptyConditions() }], lookup)).toEqual([
            'Ventas Bogotá o un número que ya no está · un anuncio · fuera de tu horario · devoluciones',
        ]);
    });

    it('el horario no repite «llega» después del canal, pero sí lo dice solo', () => {
        const web = { ...emptyConditions(), channels: ['web'] as never, hours: 'closed' as const };
        expect(ruleText(t, { agent: 'soporte', conditions: web }, lookup)).toBe('Si llega por Chat de la web y fuera de tu horario → 🧰 Soporte');
        expect(ruleText(t, { agent: 'soporte', conditions: { ...emptyConditions(), hours: 'open' } }, lookup)).toBe('Si llega en tu horario → 🧰 Soporte');
    });

    it('la función bajo el nombre solo si dice algo, y la plantilla en blanco se llama «En blanco»', () => {
        expect(roleLine(t, { name: 'Ventas', role: 'sales' })).toBeNull();
        expect(roleLine(t, { name: ' ventas ', role: 'sales' })).toBeNull();
        expect(roleLine(t, { name: 'Laura', role: 'sales' })).toBe('Ventas');
        expect(templateTitle(t, { role: 'custom', name: 'Nuevo agente' })).toBe('En blanco');
        expect(templateTitle(t, { role: 'support', name: 'Soporte' })).toBe('Soporte');
        expect(templateTitle(t, { role: 'booking', name: '' })).toBe('Citas');
        expect(accountChannelTag(t, { name: 'WhatsApp (demo)', channel: 'whatsapp' })).toBeNull();
        expect(accountChannelTag(t, { name: 'Chat de la web · tusitio.co', channel: 'web' })).toBeNull();
        expect(accountChannelTag(t, { name: 'Ventas Bogotá', channel: 'whatsapp' })).toBe('WhatsApp');
    });

    it('validación, forma al guardar y reglas que se saltan', () => {
        expect(ruleProblem({ agent: '', conditions: emptyConditions() })).toBe('agent');
        expect(ruleProblem({ agent: 'main', conditions: emptyConditions() })).toBe('agent');
        expect(ruleProblem({ agent: 'soporte', conditions: { ...emptyConditions(), topic: 'custom', topic_text: ' ' } })).toBe('topicText');
        expect(ruleProblem({ agent: 'soporte', conditions: { ...emptyConditions(), topic: 'custom', topic_text: 'x'.repeat(201) } })).toBe('topicTextLong');
        expect(ruleAlways(emptyConditions())).toBe(true);
        expect(rulePayload({ agent: 'soporte', conditions: { ...emptyConditions(), channels: ['whatsapp', 'whatsapp'], topic: 'order', topic_text: 'sobra' } }).conditions).toMatchObject({
            channels: ['whatsapp'],
            topic_text: null,
        });
        const agents = [agent(), agent({ key: 'cobranza', status: 'paused' }), agent({ key: 'ventas', pending_delete: true })];
        expect(skippedRule({ agent: 'soporte', conditions: emptyConditions() }, agents)).toBeNull();
        expect(skippedRule({ agent: 'cobranza', conditions: emptyConditions() }, agents)).toBe('paused');
        expect(skippedRule({ agent: 'ventas', conditions: emptyConditions() }, agents)).toBe('missing');
        expect(skippedRule({ agent: 'otro', conditions: emptyConditions() }, agents)).toBe('missing');
    });

    it('«Probar una situación» en palabras', () => {
        expect(simulateSummary(t, { agent: 'soporte', rule: 1, topic: 'order', confidence: 0.9, why: 'Pregunta por su envío.' }, lookup)).toEqual({
            title: 'Lo atendería 🧰 Soporte por la regla 2',
            detail: 'Tema: un pedido que ya hizo',
        });
        expect(simulateSummary(t, { agent: 'main', rule: null, topic: null, confidence: null, why: 'Se cumple la regla 1, pero Ventas no está atendiendo.' }, lookup).detail).toBe(
            'Se cumple la regla 1, pero Ventas no está atendiendo.',
        );
        expect(simulateSummary(t, { agent: 'main', rule: null, topic: null, confidence: null, why: null }, lookup)).toEqual({
            title: 'Lo atendería 🤖 Principal: ninguna regla se cumple',
            detail: null,
        });
    });
});

describe('plan, prueba, desempeño y publicar', () => {
    it('el tope cuenta los que no se borran y el 422 dice el plan que da más', () => {
        expect(limitState({ max: 2, used: 1, upgrade_plan: null }, [agent(), agent({ key: 'b' }), agent({ key: 'c', pending_delete: true })])).toEqual({ used: 2, max: 2, full: true });
        const err = new ApiError(422, 'validation', 'Tu plan da 2 agentes.', {}, { message: 'Tu plan da 2 agentes.', code: 'limit', upgrade_plan: 'Crecer' });
        expect(limitError(err)).toEqual({ upgrade_plan: 'Crecer', message: 'Tu plan da 2 agentes.' });
        expect(limitError(new ApiError(422, 'validation', 'Otro', {}, { message: 'Otro' }))).toBeNull();
        expect(limitError('nada')).toBeNull();
    });

    it('«Pruébalo»: quién tomó el chat y cada traspaso', () => {
        const lines = sandboxAgentLines(
            t,
            { agent: { key: 'cobranza', name: 'Cobranza', avatar: '💳' }, routed: { rule: 0, topic: 'payment' }, transfers: [{ from: 'soporte', to: 'cobranza', reason: 'Pregunta por un pago.' }] },
            lookup,
            true,
        );
        expect(lines).toEqual(['Lo tomó 🧰 Soporte por la regla 1', '🧰 Soporte le pasó el chat a 💳 Cobranza: Pregunta por un pago.']);
        expect(sandboxAgentLines(t, { agent: { key: 'main', name: 'Principal', avatar: null }, routed: null }, lookup, true)).toEqual(['Lo tomó 🤖 Principal: ninguna regla se cumplió']);
        expect(sandboxAgentLines(t, { agent: { key: 'soporte', name: 'Soporte', avatar: '🧰' } }, lookup, false)).toEqual([]);
    });

    it('«Por agente» en su forma: el principal primero y los demás por chats', () => {
        const rows = byAgentRows([
            { key: 'soporte', name: 'Soporte', avatar: '🧰', chats: 4, resolved: 2, revenue: 10 },
            { key: 'main', name: 'Principal', chats: 1, resolved: 0 },
            { key: 'cobranza', name: 'Cobranza', chats: 9 },
            { name: 'sin clave' },
        ]);
        expect(rows.map((r) => r.key)).toEqual(['main', 'cobranza', 'soporte']);
        expect(rows[2]).toMatchObject({ revenue: '10', handoffs: 0, avg_score: null });
        expect(byAgentRows(null)).toEqual([]);
        expect(resolvedShare({ chats: 4, resolved: 3 })).toBe(0.75);
        expect(resolvedShare({ chats: 0, resolved: 0 })).toBeNull();
        // Uno que terminó en un caso no cuenta ni a favor ni en contra (0.94.0).
        expect(resolvedShare({ chats: 5, resolved: 3, cases: 1 })).toBe(0.75);
        expect(resolvedShare({ chats: 1, resolved: 0, cases: 1 })).toBeNull();
    });

    it('publicar: las reglas en frases numeradas y un agente por partes', () => {
        const routing = [
            { agent: 'cobranza', conditions: { topic: 'payment' } },
            { agent: 'soporte', conditions: {} },
        ];
        expect(agentChangeText(t, 'routing', routing, undefined, lookup)).toBe('1. Si habla de pagos o cobros → 💳 Cobranza\n2. Todos los chats → 🧰 Soporte');
        expect(agentChangeText(t, 'agent', { name: 'Soporte', status: 'paused', own: { scope: null, max_steps: 4 }, transfer: { enabled: false } }, undefined, lookup)).toBe(
            'Nombre: Soporte\nEstado: En pausa\nQué atiende: Usa lo del principal\nPasos por respuesta: 4\nPasar a otro agente: No pasa chats a otros agentes',
        );
    });
});

describe('agentes sin publicar en las reglas', () => {
    it('un agente nuevo, en pausa o borrado se lee igual en las frases', () => {
        expect(rulesSummary(t, 'soporte', [], lookup)).toEqual([]);
        expect(rulesSummary(t, 'soporte', [{ agent: 'soporte', conditions: emptyConditions() }], lookup)).toEqual(['Todos los chats']);
    });
});
