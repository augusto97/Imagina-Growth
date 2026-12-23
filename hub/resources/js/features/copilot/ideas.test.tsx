import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import es from '@/locales/es-CO/copilot.json';
import { CopilotPage } from './CopilotPage';
import { IDEA_KEYS, ideaDate, ideaPrompt, ideaPrompts, mergeExamples, type CopilotIdea } from './ideas';

/*
 * Ideas de «Crear con IA» con tus números (0.34.0, revisión de módulos M13): el pedido se escribe con el tamaño de los
 * grupos y la próxima fecha comercial, y se completa con los ejemplos de siempre. Textos reales de es-CO.
 */

const t = i18n.t.bind(i18n);

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el pedido de cada idea', () => {
    it('escribe el tamaño del grupo con separador de miles', () => {
        expect(ideaPrompt(t, { kind: 'campaign', key: 'at_risk', facts: { count: 1250 } }, 'es-CO')).toBe(
            'Recupera a tus 1.250 clientes en riesgo de irse con una oferta para que vuelvan a comprar.',
        );
        expect(ideaPrompt(t, { kind: 'flow', key: 'abandoned_cart', facts: { count: 12 } }, 'es-CO')).toBe(
            'Recupera los carritos abandonados: 12 personas dejaron uno en los últimos 7 días.',
        );
    });

    it('la fecha comercial dice cuántos días faltan y el día para enviarla', () => {
        const idea = (days: number): CopilotIdea => ({ kind: 'campaign', key: 'moment', facts: { moment: 'Navidad', days, send_on: '2026-12-05' } });
        expect(ideaPrompt(t, idea(24), 'es-CO')).toBe('Una campaña para Navidad: faltan 24 días y lo ideal es enviarla el 5 de diciembre.');
        expect(ideaPrompt(t, idea(1), 'es-CO')).toBe('Una campaña para Navidad: falta 1 día y lo ideal es enviarla el 5 de diciembre.');
        expect(ideaPrompt(t, idea(0), 'es-CO')).toBe('Una campaña para Navidad, que es hoy: lo ideal es enviarla ya.');
        expect(ideaDate('2027-01-01', 'es-CO')).toBe('1 de enero');
        expect(ideaDate('no-es-fecha', 'es-CO')).toBe('no-es-fecha');
    });

    it('una clave sin texto o sin datos no se muestra (nunca una clave técnica)', () => {
        expect(ideaPrompt(t, { kind: 'campaign', key: 'nueva_del_hub', facts: { count: 30 } }, 'es-CO')).toBeNull();
        expect(ideaPrompt(t, { kind: 'campaign', key: 'champions', facts: {} }, 'es-CO')).toBeNull();
        expect(ideaPrompt(t, { kind: 'campaign', key: 'moment', facts: { moment: 'Navidad' } }, 'es-CO')).toBeNull();
        // Todas las claves conocidas tienen texto en español.
        const ideas = es.copilot.ideas as Record<string, string>;
        for (const key of IDEA_KEYS) {
            expect(key === 'moment' ? ideas.moment_other : ideas[key]).toBeTruthy();
        }
    });

    it('primero las ideas del negocio y luego los ejemplos fijos, sin repetir y hasta tres', () => {
        expect(mergeExamples(['a', 'b'], ['b', 'c', 'd'])).toEqual([
            { text: 'a', fromData: true },
            { text: 'b', fromData: true },
            { text: 'c', fromData: false },
        ]);
        expect(mergeExamples([], ['x', 'y'])).toEqual([
            { text: 'x', fromData: false },
            { text: 'y', fromData: false },
        ]);
        const ideas: CopilotIdea[] = [
            { kind: 'campaign', key: 'champions', facts: { count: 40 } },
            { kind: 'flow', key: 'second_purchase', facts: { count: 300 } },
        ];
        expect(ideaPrompts(t, ideas, 'flow', 'es-CO')).toEqual([
            'Automatiza la segunda compra: 300 clientes compraron una sola vez y no han vuelto en más de 60 días.',
        ]);
        expect(ideaPrompts(t, undefined, 'campaign', 'es-CO')).toEqual([]);
    });
});

const workspace = (abilities: string[]): Workspace =>
    ({
        id: 'ws_1',
        name: 'Ferretería El Tornillo',
        slug: 'tornillo',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities: ['viewWorkspace', ...abilities],
        requires_two_factor: false,
        capabilities: { store: true, services: false },
    }) as unknown as Workspace;

function mount(abilities: string[]) {
    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new Error('sin red en la prueba'));
    const ideas: CopilotIdea[] = [
        { kind: 'campaign', key: 'moment', facts: { moment: 'Navidad', days: 14, send_on: '2026-12-15' } },
        { kind: 'campaign', key: 'at_risk', facts: { count: 150 } },
        { kind: 'flow', key: 'abandoned_cart', facts: { count: 12 } },
    ];
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/copilot/status')) return Promise.resolve({ available: true, tone: null });
        if (url.endsWith('/copilot/ideas')) return Promise.resolve({ data: ideas });
        return Promise.resolve({ data: [] });
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const ws = workspace(abilities);
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider
                        value={{
                            workspace: ws,
                            me: {
                                user: {
                                    id: 'usr_1',
                                    name: 'Dueño',
                                    email: 'd@t.co',
                                    locale: 'es-CO',
                                    two_factor_enabled: true,
                                    two_factor_pending: false,
                                    is_platform_admin: false,
                                },
                                workspaces: [ws],
                                require_two_factor: false,
                            },
                        }}
                    >
                        <CopilotPage />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return { get };
}

describe('«Ideas para empezar» en Crear con IA', () => {
    it('muestra primero las ideas con los números del negocio y completa con los ejemplos de siempre', async () => {
        mount(['useAi', 'manageMarketing']);
        const campaigns = (await screen.findByText(/Una campaña para Navidad: faltan 14 días/)).closest('ul');
        expect(campaigns).not.toBeNull();
        const items = within(campaigns as HTMLElement).getAllByRole('button');
        expect(items).toHaveLength(3);
        expect(items[0]?.textContent).toContain('lo ideal es enviarla el 15 de diciembre');
        expect(items[1]?.textContent).toContain('Recupera a tus 150 clientes en riesgo');
        expect(items[2]?.textContent).toContain(es.copilot.examples.campaign[0]);
        // De dónde salen se dice una vez, no en cada idea (0.84.0).
        expect(screen.getAllByText(/salen de tus datos/)).toHaveLength(1);

        const flows = (await screen.findByText(/12 personas dejaron uno/)).closest('ul');
        expect(within(flows as HTMLElement).getAllByRole('button')).toHaveLength(3);
    });

    it('quien no usa la IA no pide las ideas y ve los ejemplos de siempre', async () => {
        const { get } = mount([]);
        expect(await screen.findByText(es.copilot.examples.campaign[0] ?? '')).toBeTruthy();
        expect(get.mock.calls.some(([url]) => url.endsWith('/copilot/ideas'))).toBe(false);
        expect(screen.queryByText(/salen de tus datos/)).toBeNull();
    });
});
