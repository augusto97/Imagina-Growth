import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { describeNode } from './builder/describe';
import { NodePanel } from './builder/NodePanel';
import { Palette } from './builder/Palette';
import { branchesOf, NODE_META, PALETTE } from './catalog';
import { paceProblem } from './quiet';
import type { FlowChatOptions, FlowOptions, Graph, GraphNode, Trigger, WatchOption } from './types';

/*
 * Lo que una automatización le hace al chat (0.93.0, docs/diseno/reglas-y-ritmo.md §2): cerrarlo, dejarlo en espera, etiquetarlo, dejar una nota,
 * prender o pausar la IA y pasarlo a un equipo. Y lo que se dice al armarla: una promoción a quien está chateando espera.
 */

const workspace = { id: 'ws_1', name: 'Negocio', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['manageMarketing'], onboarding: { business: 'services' } } as unknown as Workspace;
const chat: WatchOption = { key: 'chat_unanswered', subject: 'chat', direction: 'after', units: ['minutes', 'hours', 'days'], min: 300, max: 2_592_000, default: { value: 30, unit: 'minutes' }, business_hours: true, data: [], like: null, available: true };
const inbox: FlowChatOptions = { teams: [{ id: 'itm_1', name: 'Ventas' }], outcomes: [{ key: 'done', name: 'Resuelto', color: 'green' }], outcome_mode: 'ask', ai: true, promo_waits: 12 };
const options = (patch: Partial<FlowChatOptions> = {}): FlowOptions => ({ nodes: [], events: [], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [], watches: [chat], team: [{ id: 'usr_1', name: 'Ana' }], chat: { ...inbox, ...patch } });
const step = (type: string, config: Record<string, unknown> = NODE_META[type]?.defaults() ?? {}): GraphNode => ({ id: 'n1', type, config });
const text = (type: string, config?: Record<string, unknown>, from = options()) => describeNode(i18n.t, step(type, config), { options: from });

function Panel({ type, config, from = options(), readOnly = false, trigger, graph }: { type: string; config?: Record<string, unknown>; from?: FlowOptions; readOnly?: boolean; trigger?: Trigger; graph?: Graph }) {
    const [value, setValue] = useState(config ?? NODE_META[type]?.defaults() ?? {});
    return (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'u' }, workspaces: [workspace] } } as never}>
                    <NodePanel node={{ id: 'n1', type, config: value }} options={from} issues={[]} readOnly={readOnly} webhookSecret={null} trigger={trigger} graph={graph} onChange={setValue} onDelete={() => undefined} />
                    <output>{JSON.stringify(value)}</output>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}
const saved = () => JSON.parse(document.querySelector('output')?.textContent ?? '') as Record<string, unknown>;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation(((path: string) => (path.endsWith('/inbox/labels') ? Promise.resolve({ data: ['Demorado', 'VIP'] }) : Promise.reject(new Error(path)))));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('los pasos del chat', () => {
    it('van juntos en «El chat», cada uno con su nombre, su ayuda y una sola salida', () => {
        render(
            <TooltipProvider>
                <Palette open onToggle={() => undefined} onAdd={() => undefined} />
            </TooltipProvider>,
        );
        const group = screen.getByRole('heading', { name: 'El chat' }).parentElement as HTMLElement;
        expect(within(group).getAllByRole('button').map((b) => b.textContent)).toEqual(['Asignar a una persona o equipo', 'Etiquetar el chat', 'Dejar una nota', 'Dejar el chat en espera', 'Cerrar el chat', 'Prender o pausar la IA']);
        for (const type of PALETTE.find((g) => g.category === 'chat')?.types ?? []) {
            expect(i18n.exists(`flows.nodeHelp.${type}`), type).toBe(true);
            if (type !== 'assign_agent') expect(branchesOf(step(type)), type).toEqual([null]);
        }
    });

    it('cada uno dice qué hace, y lo que le falta', () => {
        expect(text('chat_close')).toMatchObject({ title: 'Cerrar el chat', summary: 'Sin decir cómo terminó', incomplete: false });
        expect(text('chat_close', { outcome: 'done' })).toMatchObject({ summary: 'Lo cierra como «Resuelto»', incomplete: false });
        expect(text('chat_close', { outcome: 'otro' })).toMatchObject({ summary: 'Elige cómo terminó', incomplete: true });
        // El negocio pide decir cómo terminó: sin eso no se publica.
        expect(text('chat_close', {}, options({ outcome_mode: 'required' })).incomplete).toBe(true);
        expect(text('chat_pending').summary).toBe('En espera hasta mañana');
        expect(text('chat_pending', { mode: 'for', duration: { value: 3, unit: 'hours' } }).summary).toBe('En espera durante 3 horas');
        expect(text('chat_label')).toMatchObject({ summary: 'Escribe la etiqueta', incomplete: true });
        expect(text('chat_label', { add: ['Demorado'], remove: ['VIP'] })).toMatchObject({ summary: '+ Demorado · − VIP', incomplete: false });
        expect(text('chat_note')).toMatchObject({ summary: 'Escribe la nota', incomplete: true });
        expect(text('chat_note', { text: 'Lleva rato esperando' })).toMatchObject({ summary: 'Lleva rato esperando', incomplete: false });
        expect(text('chat_ai').summary).toBe('La IA atiende ese chat');
        expect(text('chat_ai', { mode: 'off' }).summary).toBe('Pausa la IA en ese chat');
        expect(text('assign_agent', { mode: 'team', team_id: 'itm_1' })).toMatchObject({ summary: 'Al equipo Ventas', incomplete: false });
        expect(text('assign_agent', { mode: 'team' })).toMatchObject({ summary: 'Elige el equipo', incomplete: true });
        expect(text('assign_agent', { mode: 'team', team_id: 'itm_9' })).toMatchObject({ summary: 'Ese equipo ya no existe', incomplete: true });
        expect(text('assign_agent', { mode: 'other' }).summary).toBe('A otra persona disponible');
    });

    it('cerrar: con los resultados del negocio; uno que ya no está se dice', () => {
        const { unmount } = render(<Panel type="chat_close" />);
        const select = screen.getByLabelText('Cómo terminó');
        expect(within(select).getAllByRole('option').map((o) => o.textContent)).toEqual(['Sin decirlo', 'Resuelto']);
        expect(screen.getByRole('link', { name: 'Cambiarlos' })).toHaveAttribute('href', '/w/ws_1/bandeja?tab=ajustes#al-cerrar');
        fireEvent.change(select, { target: { value: 'done' } });
        expect(saved()).toEqual({ outcome: 'done' });
        fireEvent.change(select, { target: { value: '' } });
        expect(saved()).toEqual({ outcome: null });
        unmount();
        render(<Panel type="chat_close" config={{ outcome: 'viejo' }} from={options({ outcome_mode: 'required' })} />);
        const gone = screen.getByLabelText<HTMLSelectElement>('Cómo terminó');
        expect(within(gone).getAllByRole('option').map((o) => o.textContent)).toEqual(['Elige cómo terminó', 'Ya no existe', 'Resuelto']);
        expect(gone.value).toBe('viejo');
    });

    it('en espera: hasta mañana o un rato, sin días', () => {
        render(<Panel type="chat_pending" />);
        const mode = screen.getByLabelText<HTMLSelectElement>('Hasta cuándo');
        expect(mode.value).toBe('tomorrow');
        expect(screen.queryByLabelText('Cuánto tiempo')).toBeNull();
        fireEvent.change(mode, { target: { value: 'for' } });
        expect(saved()).toEqual({ mode: 'for', duration: { value: 2, unit: 'hours' } });
        expect(within(screen.getByLabelText('Unidad')).getAllByRole('option').map((o) => o.textContent)).toEqual(['Minutos', 'Horas']);
        fireEvent.change(mode, { target: { value: 'tomorrow' } });
        expect(saved()).toEqual({ mode: 'tomorrow' });
    });

    it('etiquetar: con las que ya usa el equipo, como en la bandeja', async () => {
        render(<Panel type="chat_label" />);
        const add = screen.getByRole('group', { name: 'Ponerle' });
        fireEvent.keyDown(within(add).getByRole('button'), { key: 'Enter' });
        fireEvent.click(await screen.findByRole('checkbox', { name: 'Demorado' }));
        expect(saved()).toEqual({ add: ['Demorado'], remove: [] });
        expect(document.body.textContent).toContain('Quitarle');
    });

    it('prender la IA cuando el agente está apagado no haría nada: lo dice y lleva a encenderlo', () => {
        render(<Panel type="chat_ai" from={options({ ai: false })} />);
        expect(screen.getByText(/Tu agente con IA está apagado/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ir al agente' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente');
        fireEvent.change(screen.getByLabelText('Qué hacer'), { target: { value: 'off' } });
        expect(screen.queryByText(/Tu agente con IA está apagado/)).toBeNull();
    });

    it('asignar: a un equipo o a otra persona, y dice que un chat no da vueltas todo el día', () => {
        const { unmount } = render(<Panel type="assign_agent" />);
        fireEvent.change(screen.getByLabelText('A quién'), { target: { value: 'team' } });
        fireEvent.change(screen.getByLabelText('Equipo'), { target: { value: 'itm_1' } });
        expect(saved()).toEqual({ mode: 'team', user_id: null, team_id: 'itm_1' });
        expect(screen.getByText(/máximo 3 veces al día/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('A quién'), { target: { value: 'user' } });
        fireEvent.change(screen.getByLabelText('Persona'), { target: { value: 'usr_1' } });
        expect(saved()).toEqual({ mode: 'user', user_id: 'usr_1', team_id: null });
        unmount();
        render(<Panel type="assign_agent" config={{ mode: 'team', team_id: null }} from={options({ teams: [] })} />);
        expect(screen.getByRole('link', { name: 'Crear uno' }).getAttribute('href')).toBe('/w/ws_1/bandeja?tab=ajustes');
    });

    it('quien solo puede mirar lo lee sin poder cambiarlo', () => {
        render(<Panel type="chat_label" config={{ add: ['Demorado'], remove: [] }} readOnly />);
        expect(screen.getByText('Demorado')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });
});

describe('cuándo sale de verdad un mensaje', () => {
    const watch = (value: number, unit = 'hours'): Trigger => ({ type: 'watch', moment: 'chat_unanswered', for: { value, unit }, business_hours: false, settings: {} }) as Trigger;
    const graph = (nodes: GraphNode[], branch: string | null = null): Graph => {
        const all = [{ id: 'trigger', type: 'trigger', config: {} }, ...nodes];
        return { nodes: all, edges: nodes.map((n, i) => ({ from: (all[i] as GraphNode).id, to: n.id, branch: (all[i] as GraphNode).type === 'wait_event' ? branch : null })) } as unknown as Graph;
    };
    const wait = (hours: number): GraphNode => ({ id: 'w', type: 'wait', config: { mode: 'duration', duration: { value: hours, unit: 'hours' } } });
    const send = (type: string, config: Record<string, unknown> = {}): GraphNode => ({ id: 's', type, config });
    const problem = (trigger: Trigger, node: GraphNode, before: GraphNode[] = [], from = options(), branch: string | null = null) => paceProblem(node, graph([...before, node], branch), trigger, from);

    it('una promoción a quien está chateando espera, por cualquier canal; de utilidad, no', () => {
        for (const type of ['send_whatsapp', 'send_email', 'send_sms']) expect(problem(watch(1), send(type, { kind: 'marketing' })), type).toBe('promo');
        expect(problem(watch(1), send('ai_reactivate'))).toBe('promo');
        expect(problem(watch(1), send('send_whatsapp', { kind: 'utility' }))).toBeNull();
        // Con las esperas del recorrido ya pasaron las doce horas, o el negocio apagó esa regla.
        expect(problem(watch(1), send('send_whatsapp', { kind: 'marketing' }), [wait(11)])).toBeNull();
        expect(problem(watch(1), send('send_whatsapp', { kind: 'marketing' }), [], options({ promo_waits: null }))).toBeNull();
    });

    it('también justo después de esperar a que escriba, o si empieza cuando escribe', () => {
        const reply: GraphNode = { id: 'e', type: 'wait_event', config: { event: 'message.replied', timeout: { value: 2, unit: 'days' } } };
        expect(problem({ type: 'manual' }, send('send_email', { kind: 'marketing' }), [reply], options(), 'event')).toBe('promo');
        expect(problem({ type: 'manual' }, send('send_email', { kind: 'marketing' }), [reply], options(), 'timeout')).toBeNull();
        expect(problem({ type: 'event', event: 'whatsapp.inbound', filters: [] }, send('send_email', { kind: 'marketing' }))).toBe('promo');
        expect(problem({ type: 'event', event: 'order.paid', filters: [] }, send('send_email', { kind: 'marketing' }))).toBeNull();
    });

    it('un texto libre no alcanza a salir pasadas 24 horas', () => {
        expect(problem(watch(1, 'days'), send('chat_reply', { text: 'Hola' }))).toBe('window');
        expect(problem(watch(20), send('chat_reply', { text: 'Hola' }), [wait(4)])).toBe('window');
        expect(problem(watch(20), send('chat_reply', { text: 'Hola' }))).toBeNull();
    });

    it('se dice en el paso, con lo que se puede cambiar', () => {
        const node = send('send_email', { kind: 'marketing', template_id: null });
        render(<Panel type="send_email" config={node.config} trigger={watch(1)} graph={graph([{ ...node, id: 'n1' }])} />);
        expect(screen.getByText('Va a esperar')).toBeTruthy();
        expect(screen.getByText(/sale 12 horas después de lo último que escribió el cliente. Si es la respuesta a algo que pidió, cámbialo a «Utilidad»./)).toBeTruthy();
        cleanup();
        render(<Panel type="ai_reactivate" trigger={watch(1)} graph={graph([{ ...send('ai_reactivate'), id: 'n1' }])} />);
        expect(screen.getByText('Va a esperar').parentElement?.textContent).not.toContain('Utilidad');
    });
});
