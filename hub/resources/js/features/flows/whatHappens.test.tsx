import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import type { FlowOptions, Graph, GraphNode } from './types';
import { WhatHappens } from './WhatHappens';

/*
 * «Qué va a hacer» (0.93.0): antes de activar una automatización que cierra chats, los pasa a otra persona o deja una tarea, se ve eso con su momento. Hasta
 * ahora la hoja solo hablaba de los mensajes: de una que cierra 43 chats decía «No le escribe a nadie».
 */

const node = (id: string, type: string, config: Record<string, unknown> = {}): GraphNode => ({ id, type, config });
const edge = (from: string, to: string, branch?: string) => (branch === undefined ? { from, to } : { from, to, branch });
const options: FlowOptions = {
    nodes: [], events: [], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [],
    chat: { teams: [{ id: 'itm_1', name: 'Ventas' }], outcomes: [{ key: 'silent', name: 'No volvió a escribir', color: 'gray' }], outcome_mode: 'off', ai: true, promo_waits: null },
};
const workspace = { id: 'ws_1', name: 'Negocio', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', settings: {}, abilities: [] } as unknown as Workspace;

function show(graph: Graph) {
    render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'u' }, workspaces: [workspace] } } as never}>
                <WhatHappens graph={graph} options={options}>
                    <p>Los mensajes</p>
                </WhatHappens>
            </WorkspaceContext.Provider>
        </MemoryRouter>,
    );
}
const rows = () => within(screen.getByRole('heading', { name: 'Qué va a hacer' }).closest('section') as HTMLElement).getAllByRole('listitem').map((li) => li.textContent);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('qué va a hacer', () => {
    it('dice cada cosa con su momento, en el orden en que pasa, aparte de los mensajes', () => {
        show({
            nodes: [
                node('trigger', 'trigger'), node('late', 'chat_label', { add: ['Demorado'], remove: [] }), node('move', 'assign_agent', { mode: 'team', team_id: 'itm_1' }), node('w', 'wait', { mode: 'duration', duration: { value: 1, unit: 'hours' } }),
                node('sorry', 'chat_reply', { text: 'Perdona la demora' }), node('close', 'chat_close', { outcome: 'silent' }),
            ],
            edges: [edge('trigger', 'late'), edge('late', 'move'), edge('move', 'w'), edge('w', 'sorry'), edge('sorry', 'close')],
        });
        expect(screen.getAllByRole('heading').map((h) => h.textContent)).toEqual(['Qué va a salir', 'Qué va a hacer']);
        expect(screen.getByText('Los mensajes')).toBeInTheDocument();
        expect(rows()).toEqual(['Apenas empieza · Etiquetar el chat+ Demorado', 'Apenas empieza · Asignar a una persona o equipoAl equipo Ventas', '1 hora después · Cerrar el chatLo cierra como «No volvió a escribir»']);
        expect(screen.queryByText('No le escribe a nadie.')).toBeNull();
    });

    it('la que no le escribe a nadie lo dice al final, sin un «Qué va a salir» vacío', () => {
        show({ nodes: [node('trigger', 'trigger'), node('close', 'chat_close', { outcome: null })], edges: [edge('trigger', 'close')] });
        expect(screen.getAllByRole('heading').map((h) => h.textContent)).toEqual(['Qué va a hacer']);
        expect(rows()).toEqual(['Apenas empieza · Cerrar el chatSin decir cómo terminó']);
        expect(screen.getByText('No le escribe a nadie.')).toBeInTheDocument();
    });

    it('lo que depende de una pregunta dice «según el caso», y lo que le falta a un paso se nota', () => {
        show({
            nodes: [node('trigger', 'trigger'), node('c', 'condition'), node('a', 'assign_agent', { mode: 'team', team_id: 'itm_9' }), node('b', 'crm_task', { title: 'Llamarlo', due_in: { value: 1, unit: 'days' } })],
            edges: [edge('trigger', 'c'), edge('c', 'a', 'yes'), edge('c', 'b', 'no')],
        });
        expect(rows()).toEqual(['Apenas empieza · Asignar a una persona o equipo · según el casoEse equipo ya no existe', 'Apenas empieza · Crear tarea · según el casoLlamarlo · vence en 1 día']);
        expect(screen.getByText('Ese equipo ya no existe')).toHaveClass('igr:text-warning');
        expect(screen.getByText('Llamarlo · vence en 1 día')).not.toHaveClass('igr:text-warning');
    });

    it('una pregunta que solo decide si sigue no es «según el caso», ni lo que pasa por los dos caminos; lo que se hace si el mensaje no sale, sí', () => {
        show({
            nodes: [node('trigger', 'trigger'), node('open', 'condition'), node('end', 'exit'), node('vip', 'condition'), node('tag', 'tag', { add: ['VIP'] }), node('note', 'chat_note', { text: 'Revisar' }), node('wa', 'send_whatsapp'), node('call', 'crm_task', { title: 'Llamarlo' })],
            edges: [edge('trigger', 'open'), edge('open', 'vip', 'yes'), edge('open', 'end', 'no'), edge('vip', 'tag', 'yes'), edge('vip', 'note', 'no'), edge('tag', 'note'), edge('note', 'wa'), edge('wa', 'call', 'failed')],
        });
        expect(rows().map((r) => r.includes('según el caso'))).toEqual([true, false, true]);
        expect(rows()[1]).toContain('Dejar una nota');
    });

    it('sin nada más que mensajes queda como siempre; el cupón, las esperas y las preguntas no son cosas que hace', () => {
        show({
            nodes: [node('trigger', 'trigger'), node('w', 'wait', { mode: 'duration', duration: { value: 1, unit: 'hours' } }), node('cpn', 'coupon'), node('c', 'condition'), node('wa', 'send_whatsapp'), node('end', 'exit')],
            edges: [edge('trigger', 'w'), edge('w', 'cpn'), edge('cpn', 'c'), edge('c', 'wa', 'yes'), edge('c', 'end', 'no')],
        });
        expect(screen.getAllByRole('heading').map((h) => h.textContent)).toEqual(['Qué va a salir']);
        expect(screen.queryByRole('listitem')).toBeNull();
    });
});
