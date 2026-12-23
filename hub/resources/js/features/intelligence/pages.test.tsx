import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { AiUsage, AskAnswer, AskResult } from './api';
import { AskPage } from './AskPage';
import { AnswerResult } from './components';
import { IntelligencePage } from './IntelligencePage';

/*
 * «Tus datos con IA» y «Pregúntale a tus datos» (0.84.0): eran casi la misma pantalla. La primera deja la caja, tres ejemplos y las
 * consultas fijadas; la segunda, todas las preguntas y las respuestas.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

const usage: AiUsage = { available: true, reason: null, configured: true, spent_usd: 0, budget_usd: 25, own_usd: 0, own_budget_usd: null, features: [] };
const quick = ['leads_30d', 'appointments_30d', 'chats_month', 'visits_by_channel', 'sales_by_channel'].map((key, i) => ({ key, question: `Pregunta rápida ${i + 1}` }));
const pinned: AskAnswer = { id: 'aq_1', question: '¿Cuánto vendí este mes?', answer: 'Vendiste $1.000.000.', status: 'answered', query: null, result: null, source: 'ai', saved_as: 'dashboard', pinned: true, created_at: '2026-12-20T15:00:00Z' };
const result: AskResult = { visual: 'kpi', columns: [{ key: 'sales', label: 'Ventas', kind: 'metric', unit: 'money' }], rows: [], totals: { sales: 1000000 } };

function mock(patch: { usage?: Partial<AiUsage>; saved?: AskAnswer[]; history?: AskAnswer[] } = {}) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/ai/usage')) return Promise.resolve({ ...usage, ...patch.usage });
        if (url.endsWith('/ai/ask/quick')) return Promise.resolve({ data: quick });
        if (url.endsWith('/ai/saved')) return Promise.resolve({ data: patch.saved ?? [] });
        if (url.endsWith('/run')) return Promise.resolve({ id: 'aq_1', result: { ...result, period: { from: '2026-12-01', to: '2026-12-23', label: 'Del 1 al 23 de diciembre' } } });
        return Promise.resolve({ data: patch.history ?? [] });
    });
}

function show(node: ReactNode, abilities = ['useAi', 'manageWorkspace']) {
    const ws = { id: 'ws_a', name: 'Clínica', type: 'services', abilities, locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', settings: {} } as unknown as Workspace;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    ).container;
}

describe('«Tus datos con IA»', () => {
    it('con IA deja la caja y tres ejemplos; lo demás está en la otra pantalla o en el menú', async () => {
        mock();
        const page = show(<IntelligencePage />);
        expect(await screen.findByRole('textbox', { name: 'Tu pregunta' })).toBeTruthy();
        const examples = screen.getByRole('group', { name: 'Prueba con una de estas' });
        expect(within(examples).getAllByRole('button')).toHaveLength(3);
        expect(screen.queryByText('Respuestas al instante')).toBeNull();
        expect(screen.getByRole('link', { name: 'Ver tus preguntas y respuestas' }).getAttribute('href')).toBe('/w/ws_a/inteligencia/preguntale');
        // Informes, Predicciones y Recomendaciones ya están en el menú de al lado.
        expect(page.querySelector('a[href*="hallazgos"], a[href*="reportes"], a[href*="predicciones"]')).toBeNull();
        // En cero no hay uso que contar.
        expect(page.textContent).not.toMatch(/US\$/);
    });

    it.each([
        ['budget', 'Se acabó el cupo de IA de este mes'],
        ['own_budget', 'Tu clave de IA llegó a su tope del mes'],
        ['own_error', 'Tu clave de IA dejó de funcionar'],
        ['own_key', 'Falta conectar una clave de IA'],
        ['disabled', 'La IA está apagada'],
    ] as const)('sin IA dice el motivo una sola vez y ofrece tres respuestas que no la usan (%s)', async (reason, title) => {
        mock({ usage: { available: false, reason, configured: false } });
        const page = show(<IntelligencePage />);
        expect(await screen.findAllByText(title)).toHaveLength(1);
        expect(await screen.findAllByRole('button', { name: /^Pregunta rápida/ })).toHaveLength(3);
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(page.textContent.match(/sin usar IA/g)).toHaveLength(1);
    });

    it('cuando va algo del mes dice cuánto y lleva a Consumo', async () => {
        mock({ usage: { spent_usd: 4 } });
        show(<IntelligencePage />);
        expect(await screen.findByText(/4,00.*25,00.*de tu plan/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver el consumo del mes' }).getAttribute('href')).toBe('/w/ws_a/consumo');
    });

    it('cada consulta fijada es una tarjeta con sus fechas, y quitarla se puede deshacer', async () => {
        mock({ saved: [pinned] });
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ ...pinned, pinned: false });
        const post = vi.spyOn(api, 'post').mockResolvedValue(pinned);
        show(<IntelligencePage />);
        const card = await screen.findByRole('region', { name: pinned.question });
        expect(await within(card).findByText('Del 1 al 23 de diciembre')).toBeTruthy();
        fireEvent.click(within(card).getByRole('button', { name: 'Quitar' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/w/ws_a/ai/ask/aq_1/saved'));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        useToasts.getState().toasts[0]?.action?.onClick();
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_a/ai/ask/aq_1/save', { as: 'dashboard', name: undefined }));
    });
});

describe('«Pregúntale a tus datos»', () => {
    it('trae todas las preguntas al instante y no repite la migaja con un botón', async () => {
        mock();
        const page = show(<AskPage />);
        expect(await screen.findAllByRole('button', { name: /^Pregunta rápida/ })).toHaveLength(5);
        expect(page.querySelector('a[href="/w/ws_a/inteligencia"]')).toBeNull();
        // «Al instante · sin IA» salía en cada pregunta debajo de un título que ya lo dice.
        expect(page.textContent.match(/sin usar IA/g)).toHaveLength(1);
        expect(page.textContent).not.toMatch(/Al instante · sin IA/);
    });
});

describe('la tabla de una respuesta', () => {
    it('muestra las primeras filas y abre el resto', () => {
        mock();
        const rows = Array.from({ length: 30 }, (_, i) => ({ city: `Ciudad ${i + 1}`, sales: 1000 - i }));
        show(<AnswerResult result={{ visual: 'table', columns: [{ key: 'city', label: 'Ciudad', kind: 'dimension' }, ...result.columns], rows, totals: { sales: 30000 } }} />);
        expect(screen.getAllByRole('row')).toHaveLength(13);
        fireEvent.click(screen.getByRole('button', { name: 'Ver las 30 filas' }));
        expect(screen.getAllByRole('row')).toHaveLength(31);
    });
});
