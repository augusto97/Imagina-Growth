import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { triggerText } from '@/features/flows/catalog';
import { type FlowSettings, SettingsPanel } from '@/features/flows/builder/SettingsPanel';
import { NodePanel } from '@/features/flows/builder/NodePanel';
import { describeNode } from '@/features/flows/builder/describe';
import { triggerData } from '@/features/flows/templateFit';
import type { FlowOptions, GraphNode, Trigger } from '@/features/flows/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { SaysOverview, Trial } from './api';
import { phraseText } from './phrase';
import { SaysField } from './SaysField';

vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() } }));

/*
 * «Si el cliente dice…» en el panel (0.93.0, docs/diseno/reglas-y-ritmo.md §3): la misma pieza en «Cuándo empieza», en una condición y en el reparto.
 * Dice lo que gasta con los mensajes del negocio, se prueba con sus chats antes de prenderla y avisa si la IA no está leyendo.
 */

const workspace = { id: 'ws_1', name: 'Negocio', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['manageMarketing', 'manageInbox'], onboarding: { business: 'both' } } as unknown as Workspace;
const agent = { ...workspace, abilities: ['useInbox'] } as Workspace;
const overview: SaysOverview = {
    max: 10,
    ideas: [
        { phrase: 'pide que le devuelvan el dinero', uses: [{ kind: 'trigger', name: 'Devoluciones', path: 'flujos/flw_1' }, { kind: 'routing', name: null, path: 'ajustes?seccion=bandeja' }], hits: 4, last_hit_at: null, blocked: null },
        { phrase: 'pregunta por ventas al por mayor', uses: [{ kind: 'condition', name: 'Bienvenida', path: 'flujos/flw_2' }], hits: 0, last_hit_at: null, blocked: null },
    ],
    ai: null,
    cost: { messages: 2300, monthly: 3104.2, per_thousand: 1350, currency: 'COP', own_key: false },
    trial: { left: 9, days: 14, seconds: 30, cost: 118 },
};
const trial: Trial = {
    id: 't1', phrase: 'pide que le devuelvan el dinero', status: 'done', days: 14, found: 620, total: 240, read: 240, yes_count: 21, error: null, left: 8,
    yes: [{ id: 'msg_1', conversation: 'cnv_1', name: 'Ana', at: '2026-12-20T15:00:00Z', kind: 'audio', before: 'Llegó roto, ', mark: 'devuélvanme la plata', after: ' ya' }],
    no: [{ id: 'msg_2', conversation: 'cnv_2', name: 'Luis', at: '2026-12-19T15:00:00Z', kind: null, before: 'No quiero que me devuelvan nada', mark: '', after: '' }],
};
const options: FlowOptions = { nodes: [], events: ['order.paid'], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [], watches: [] };

let says: SaysOverview;
let result: Trial;
beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    says = overview;
    result = trial;
    vi.mocked(api.get).mockImplementation((url: string) => Promise.resolve((url.includes('/trials/') ? result : says) as never));
    vi.mocked(api.post).mockImplementation(() => Promise.resolve({ ...result, status: 'running', yes: [], no: [], read: 0, total: 0, yes_count: 0 } as never));
});
afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

const wrap = (children: ReactNode, ws = workspace) => (
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { user: { id: 'u' }, workspaces: [ws] } } as never}>{children}</WorkspaceContext.Provider>
        </MemoryRouter>
    </QueryClientProvider>
);

function Harness({ start = '', path = 'flujos/flw_9', readOnly = false }: { start?: string; path?: string; readOnly?: boolean }) {
    const [value, setValue] = useState(start);
    return (
        <>
            <SaysField id="says" value={value} path={path} readOnly={readOnly} onChange={setValue} />
            <output>{value}</output>
        </>
    );
}
const written = () => screen.getByText((_, el) => el?.tagName === 'OUTPUT').textContent;

describe('cómo se lee una idea dentro de una frase', () => {
    it('la que ya cuenta qué hace el cliente va de corrido', () => {
        for (const phrase of ['pide que le devuelvan el dinero', 'dice que el producto llegó roto', 'no puede pagar', 'ya pagó y no le llegó', 'se queja de la demora', 'está molesto', 'cuenta que se muda']) {
            expect(phraseText('x.says', phrase)).toEqual(['x.saysTold', { phrase }]);
        }
        expect(phraseText('x.says', '  Pregunta por ventas al por mayor. ')).toEqual(['x.saysTold', { phrase: 'pregunta por ventas al por mayor' }]);
    });

    it('la que no, entre comillas: tampoco las palabras que además son cosas', () => {
        for (const phrase of ['devolución', 'compra cancelada', 'cuenta bloqueada', 'reserva para dos', 'queja por demora', 'le llegó roto', 'pedido perdido']) {
            expect(phraseText('x.says', phrase)).toEqual(['x.says', { phrase }]);
        }
    });
});

describe('la idea', () => {
    it('dice cuánto gasta con los mensajes del negocio, y ofrece las que ya usa', async () => {
        render(wrap(<Harness />));
        expect(await screen.findByText(/Tus clientes escriben unos 2.300 mensajes al mes: cerca de \$3.104 de tu IA\. Cada mensaje se lee una vez, tengas una idea o varias\. Usas 2 de 10 ideas\./)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'pregunta por ventas al por mayor' }));
        expect(written()).toBe('pregunta por ventas al por mayor');
        expect(screen.getByText('También se usa en: Bienvenida. Si la cambias aquí, allá sigue igual.')).toBeTruthy();
        expect(screen.queryByText('Ya usas:')).toBeNull();
    });

    it('la misma idea con otras mayúsculas es una sola, y donde se está editando no se repite', async () => {
        render(wrap(<Harness start="Pide que le devuelvan el DINERO." path="flujos/flw_1" />));
        expect(await screen.findByText('También se usa en: el reparto de chats. Si la cambias aquí, allá sigue igual.')).toBeTruthy();
    });

    it('sin mensajes dice lo que gastan mil, y sin saber el precio de su modelo no inventa una cifra', async () => {
        says = { ...overview, ideas: [], cost: { ...overview.cost, messages: 0, monthly: null } };
        const { unmount } = render(wrap(<Harness />));
        expect(await screen.findByText(/Leer 1\.000 mensajes gasta cerca de \$1\.350 de tu IA\. .* Puedes tener hasta 10 ideas\./)).toBeTruthy();
        unmount();
        says = { ...overview, cost: { ...overview.cost, monthly: null, per_thousand: null } };
        render(wrap(<Harness />));
        expect(await screen.findByText(/Lo que gasta depende del modelo de tu cuenta de IA\./)).toBeTruthy();
    });

    it('un gasto de centavos se dice como «menos de», sin dos aproximaciones seguidas', async () => {
        says = { ...overview, cost: { ...overview.cost, messages: 39, monthly: 0.2 }, trial: { ...overview.trial, cost: 0.01 } };
        render(wrap(<Harness start="pide que le devuelvan el dinero" />));
        expect(await screen.findByText(/Tus clientes escriben unos 39 mensajes al mes: menos de \$1 de tu IA\./)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Pruébala con tus chats' }));
        expect(await screen.findByText('Tarda unos 30 segundos y gasta menos de $1 de tu IA. Te quedan 9 pruebas hoy.')).toBeTruthy();
    });

    it('con la IA apagada dice qué pasa y dónde se arregla, y no deja probar', async () => {
        says = { ...overview, ai: { reason: 'own_key', stops: true, message: 'Falta la clave de tu cuenta de IA.', action: { label: 'Conectar la IA', path: 'ia' } } };
        render(wrap(<Harness start="pide una cotización" />));
        expect(await screen.findByText('La IA no está leyendo los mensajes')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Conectar la IA' }).getAttribute('href')).toBe('/w/ws_1/ia');
        expect((screen.getByRole('button', { name: 'Pruébala con tus chats' }) as HTMLButtonElement).disabled).toBe(true);
    });

    it('quien no administra la ve sin poder tocarla, y no pide nada al hub', () => {
        render(wrap(<Harness start="pide una cotización" readOnly />, agent));
        expect((screen.getByLabelText('Qué dice el cliente') as HTMLInputElement).disabled).toBe(true);
        expect(screen.queryByRole('button', { name: 'Pruébala con tus chats' })).toBeNull();
        expect(api.get).not.toHaveBeenCalled();
    });
});

describe('«Pruébala con tus chats»', () => {
    const open = async (start = 'pide que le devuelvan el dinero') => {
        render(wrap(<Harness start={start} />));
        const button = await screen.findByRole('button', { name: 'Pruébala con tus chats' });
        await screen.findByText(/Tus clientes escriben/);
        fireEvent.click(button);
        return screen.findByRole('dialog', { name: 'Pruébala con tus chats' });
    };

    it('antes dice cuánto tarda y cuánto gasta; después, en cuáles habría dicho que sí con la frase marcada, y en cuáles no', async () => {
        const dialog = await open();
        expect(within(dialog).getByText('Tarda unos 30 segundos y gasta cerca de $118 de tu IA. Te quedan 9 pruebas hoy.')).toBeTruthy();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Probar' }));
        expect(await within(dialog).findByText('Buscando los mensajes de las últimas dos semanas…')).toBeTruthy();
        expect(await within(dialog).findByRole('heading', { name: 'Habría dicho que sí en 21 de 240' }, { timeout: 3000 })).toBeTruthy();
        expect(within(dialog).getByText('devuélvanme la plata').tagName).toBe('MARK');
        expect(within(dialog).getByText(/Nota de voz · /)).toBeTruthy();
        expect(within(dialog).getByText('Y 20 más.')).toBeTruthy();
        expect(within(dialog).getByText(/De 620 se leyeron 240/)).toBeTruthy();
        expect(within(dialog).getByRole('heading', { name: 'En estos diría que no' })).toBeTruthy();
        expect(within(dialog).getByRole('link', { name: /Ana/ }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_1');
        expect(within(dialog).getByText('Te quedan 8 pruebas hoy.')).toBeTruthy();
    });

    it('la corrige ahí mismo, la prueba otra vez y la deja puesta', async () => {
        const dialog = await open();
        const field = within(dialog).getByLabelText('Qué dice el cliente');
        expect(within(dialog).queryByRole('button', { name: 'Usar esta idea' })).toBeNull();
        fireEvent.change(field, { target: { value: 'pide que le cambien el producto' } });
        fireEvent.keyDown(field, { key: 'Enter' });
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(expect.stringContaining('/says/trials'), { phrase: 'pide que le cambien el producto' }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Usar esta idea' }));
        await waitFor(() => expect(written()).toBe('pide que le cambien el producto'));
    });

    it('si la idea no sirve lo dice en el campo, y si se acaba a mitad muestra lo que alcanzó a leer', async () => {
        const dialog = await open();
        vi.mocked(api.post).mockRejectedValueOnce(new ApiError(422, 'validation', 'no', { phrase: 'Escribe una idea completa.' }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Probar' }));
        expect(await within(dialog).findByText('Escribe una idea completa.')).toBeTruthy();

        result = { ...trial, status: 'failed', read: 48, yes_count: 1, error: 'Se alcanzó el tope de gasto en IA de este mes.' };
        fireEvent.click(within(dialog).getByRole('button', { name: /Probar/ }));
        expect(await within(dialog).findByText('Se detuvo en 48 de 240', {}, { timeout: 3000 })).toBeTruthy();
        expect(within(dialog).getByText('Se alcanzó el tope de gasto en IA de este mes.')).toBeTruthy();
        expect(within(dialog).getByRole('heading', { name: 'Habría dicho que sí en 1 de 48' })).toBeTruthy();
    });

    it('sin mensajes con qué probarla, y cuando no la encontró en ninguno, dice qué hacer', async () => {
        result = { ...trial, found: 0, total: 0, read: 0, yes_count: 0, yes: [], no: [] };
        const dialog = await open();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Probar' }));
        expect(await within(dialog).findByText(/En los últimos 14 días no hay mensajes de clientes para probarla/, {}, { timeout: 3000 })).toBeTruthy();
        result = { ...trial, found: 40, total: 40, read: 40, yes_count: 0, yes: [], id: 't2' };
        fireEvent.click(within(dialog).getByRole('button', { name: 'Probar otra vez' }));
        expect(await within(dialog).findByRole('heading', { name: 'No la encontró en ninguno de los 40 que leyó' }, { timeout: 3000 })).toBeTruthy();
        expect(within(dialog).getByText(/convenga escribir la idea de otra forma/)).toBeTruthy();
    });
});

describe('en una automatización', () => {
    function Settings({ trigger, errors = {} }: { trigger: Trigger; errors?: Record<string, string> }) {
        const [value, setValue] = useState<FlowSettings>({ name: 'x', description: '', trigger, goal: null, reentry_policy: { mode: 'once' }, exclusions: [], holdout_pct: 0 });
        return (
            <>
                <SettingsPanel flowId="flw_9" value={value} options={options} readOnly={false} errors={errors} webhookUrl={null} onChange={setValue} />
                <output>{JSON.stringify([value.trigger, value.reentry_policy])}</output>
            </>
        );
    }

    it('empieza con lo que dice el cliente: una vez al día por persona', async () => {
        render(wrap(<Settings trigger={{ type: 'event', event: null, filters: [] }} errors={{ 'trigger.phrase': 'Escribe una idea completa.' }} />));
        fireEvent.change(screen.getByLabelText('Cuándo empieza'), { target: { value: 'says' } });
        fireEvent.change(await screen.findByLabelText('Qué dice el cliente'), { target: { value: 'pide una cotización' } });
        expect(JSON.parse(written() ?? '')).toEqual([{ type: 'says', phrase: 'pide una cotización' }, { mode: 'every_days', days: 1 }]);
        expect(screen.getByText('Escribe una idea completa.')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Cuándo empieza'), { target: { value: 'manual' } });
        expect(JSON.parse(written() ?? '')).toEqual([{ type: 'manual' }, { mode: 'once' }]);
    });

    it('se dice con palabras en la lista y en el lienzo, y sin la idea le falta algo', () => {
        const t = i18n.t.bind(i18n);
        expect(triggerText(t, { type: 'says', phrase: 'Pide una cotización.' })).toBe('Un cliente pide una cotización');
        expect(triggerText(t, { type: 'says', phrase: 'devolución del dinero' })).toBe('Un cliente dice «devolución del dinero»');
        expect(triggerText(t, { type: 'says', phrase: ' ' })).toBe('Elige cuándo empieza');
        expect(triggerData({ type: 'says', phrase: 'x y z' }, options)).toEqual([]);
        const node = (config: Record<string, unknown>): GraphNode => ({ id: 'n', type: 'condition', config });
        expect(describeNode(t, node({ mode: 'says', phrase: 'pide una cotización', exit_if_no: true }), { options })).toMatchObject({ summary: '¿El cliente pide una cotización?', incomplete: false });
        expect(describeNode(t, node({ mode: 'says', phrase: '' }), { options })).toMatchObject({ incomplete: true });
    });

    it('la condición pregunta por lo que dijo', async () => {
        const Condition = () => {
            const [node, setNode] = useState<GraphNode>({ id: 'c1', type: 'condition', config: { mode: 'segment', definition: { op: 'and', conditions: [] } } });
            return (
                <>
                    <NodePanel node={node} options={options} issues={[]} readOnly={false} webhookSecret={null} onChange={(config) => setNode({ ...node, config })} onDelete={() => undefined} />
                    <output>{JSON.stringify(node.config)}</output>
                </>
            );
        };
        render(wrap(<Condition />));
        fireEvent.change(document.getElementById('cond-mode') as HTMLSelectElement, { target: { value: 'says' } });
        fireEvent.change(await screen.findByLabelText('Qué dice el cliente'), { target: { value: 'pide una cotización' } });
        expect(JSON.parse(written() ?? '')).toEqual({ mode: 'says', phrase: 'pide una cotización', exit_if_no: false });
        expect(screen.getByText(/Si no lo dijo o la IA no está, sigue por «No»\./)).toBeTruthy();
    });
});
