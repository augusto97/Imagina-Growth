import { beforeAll, describe, expect, it } from 'vitest';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { agentSalesName } from '@/features/home/agentNames';
import { agentSales } from '@/features/home/api';
import { agentNames, inboxAgentLabel, inboxAgentName, inboxAgentOptions } from './aiAgents';
import { listQuery } from './api';
import { DEFAULT_FILTERS } from './ConversationListPane';
import { eventLine, timeline } from './lib';
import type { ChatEvent, InboxAiAgent } from './types';

/* Varios agentes en la bandeja y en el Inicio (0.23.0): el filtro, los nombres en la historia y lo vendido por agente. */

beforeAll(async () => {
    await loadAllTexts();
    await i18n.changeLanguage('es-CO');
});

const agents: InboxAiAgent[] = [
    { key: 'soporte', name: 'Soporte', avatar: '🧰' },
    { key: 'cobranza', name: 'Cobranza', avatar: null },
];

const event = (over: Partial<ChatEvent>): ChatEvent => ({ id: 1, kind: 'agent_routed', at: '2026-12-01T15:00:00Z', actor: { kind: 'ai', name: null }, data: {}, ...over });

describe('los agentes de la bandeja', () => {
    it('el principal va primero y una sola vez, lo mande o no el hub', () => {
        expect(inboxAgentOptions(agents, 'Principal').map((a) => a.key)).toEqual(['main', 'soporte', 'cobranza']);
        expect(inboxAgentOptions([{ key: 'main', name: 'Sofía', avatar: '🤖' }, ...agents, agents[0] as InboxAiAgent], 'Principal')).toEqual([
            { key: 'main', name: 'Sofía', avatar: '🤖' },
            ...agents,
        ]);
        // Sin agentes además del principal, solo el principal: la bandeja no muestra el filtro.
        expect(inboxAgentOptions(undefined, 'Principal')).toEqual([{ key: 'main', name: 'Principal', avatar: null }]);
    });

    it('los nombres llevan el emoji (el robot si no tiene); uno borrado se dice sin su clave', () => {
        expect(inboxAgentLabel(agents[1] as InboxAiAgent)).toBe('🤖 Cobranza');
        expect(inboxAgentName('soporte', agents, 'un agente que ya no está')).toBe('🧰 Soporte');
        expect(inboxAgentName('ventas', agents, 'un agente que ya no está')).toBe('un agente que ya no está');
        expect(agentNames({ from: 'soporte', to: 'ventas', why: 'x' }, agents, '—')).toEqual({ from: '🧰 Soporte', to: '—', why: 'x' });
    });

    it('el filtro «Agente» va a la API y cuenta como filtro', () => {
        expect(listQuery({ ...DEFAULT_FILTERS, ai_agent: 'soporte' })).toBe('?status=open&ai_agent=soporte');
        expect(listQuery({ ...DEFAULT_FILTERS, ai_agent: 'main' })).toContain('ai_agent=main');
        expect(listQuery(DEFAULT_FILTERS)).not.toContain('ai_agent');
    });
});

describe('la historia del chat con varios agentes', () => {
    it('a quién le tocó por las reglas, el traspaso con su motivo y el cambio a mano', () => {
        expect(eventLine(event({ data: { to: 'soporte', rule: 0, topic: 'order' } }))).toEqual({ key: 'inbox.timeline.agentRoutedRule', values: { to: 'soporte', rule: '1' } });
        expect(eventLine(event({ data: { to: 'main', rule: null } }))).toEqual({ key: 'inbox.timeline.agentRouted', values: { to: 'main' } });
        expect(eventLine(event({ kind: 'agent_transferred', data: { from: 'soporte', to: 'cobranza', reason: 'Pregunta por un pago.' } }))).toEqual({
            key: 'inbox.timeline.agentTransferredWhy',
            values: { from: 'soporte', to: 'cobranza', why: 'Pregunta por un pago.' },
        });
        expect(eventLine(event({ kind: 'agent_transferred', data: { from: 'soporte', to: 'cobranza' } }))?.key).toBe('inbox.timeline.agentTransferred');
        expect(eventLine(event({ kind: 'agent_changed', actor: { kind: 'user', name: 'Laura' }, data: { from: null, to: 'soporte' } }))).toEqual({
            key: 'inbox.timeline.agentChanged',
            values: { from: 'main', to: 'soporte', name: 'Laura' },
        });
        // Sin a quién, no hay línea.
        expect(eventLine(event({ data: {} }))).toBeNull();
    });

    it('se lee con los nombres de los agentes', () => {
        const line = eventLine(event({ kind: 'agent_transferred', data: { from: 'soporte', to: 'cobranza', reason: 'Pregunta por un pago.' } }));
        const values = agentNames(line?.values ?? {}, inboxAgentOptions(agents, 'Principal'), 'un agente que ya no está');
        expect(i18n.t(line?.key ?? '', values)).toBe('🧰 Soporte le pasó el chat a 🤖 Cobranza: Pregunta por un pago.');
        const changed = eventLine(event({ kind: 'agent_changed', actor: { kind: 'user', name: 'Laura' }, data: { from: 'soporte', to: 'main' } }));
        expect(i18n.t(changed?.key ?? '', agentNames(changed?.values ?? {}, inboxAgentOptions(agents, 'Principal'), '—'))).toBe('Laura cambió el agente: de 🧰 Soporte a 🤖 Principal');
    });

    it('las líneas de los agentes entran en la historia entre los mensajes', () => {
        const items = timeline([], [event({ data: { to: 'soporte', rule: 0 } }), event({ id: 2, data: {} })]);
        expect(items).toHaveLength(1);
    });
});

describe('Inicio: ventas por agente', () => {
    it('solo con más de un agente, de más a menos, con su parte', () => {
        expect(agentSales({})).toEqual([]);
        expect(agentSales({ agents: [{ key: 'main', name: 'Principal', avatar: null, revenue: '100', orders: 1 }] })).toEqual([]);
        const rows = agentSales({
            agents: [
                { key: 'main', name: 'Principal', avatar: null, revenue: '100000', orders: 2 },
                { key: 'soporte', name: 'Soporte', avatar: '🧰', revenue: '300000', orders: 3 },
                { name: 'sin clave', revenue: '5' },
            ],
        });
        expect(rows.map((r) => [r.key, r.pct])).toEqual([
            ['soporte', 75],
            ['main', 25],
        ]);
    });

    it('sin ventas de ningún agente no muestra la lista en $ 0', () => {
        const none = [
            { key: 'main', name: 'Principal', avatar: null, revenue: '0.00', orders: 0 },
            { key: 'soporte', name: 'Soporte', avatar: '🧰', revenue: '0.00', orders: 0 },
        ];
        expect(agentSales({ agents: none })).toEqual([]);
    });

    it('el principal sin nombre propio no se llama «Principal (principal)»', () => {
        const t = i18n.getFixedT('es-CO');
        expect(agentSalesName(t, { key: 'main', name: 'Principal' })).toBe('Principal');
        expect(agentSalesName(t, { key: 'main', name: 'Sofía' })).toBe('Sofía (principal)');
        expect(agentSalesName(t, { key: 'soporte', name: 'Soporte' })).toBe('Soporte');
    });
});
