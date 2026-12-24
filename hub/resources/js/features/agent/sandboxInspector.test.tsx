import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { cachedShare, sandboxVerdict } from './logic';
import { SandboxInspector } from './SandboxInspector';
import type { SandboxResult } from './types';

/* «Pruébalo en vivo» (0.61.0): el panel de al lado del chat dice qué revisa el agente y qué hizo en la última respuesta. */

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'clinica',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'],
    capabilities: { store: false, services: true },
    requires_two_factor: false,
} as unknown as Workspace;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@clinica.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false };
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function result(patch: Partial<SandboxResult> = {}): SandboxResult {
    return {
        id: 'trn_1',
        status: 'replied',
        reply: 'La valoración cuesta $120.000.',
        handoff_reason: null,
        flagged: false,
        tool_calls: [],
        validation: { ok: true },
        latency_ms: 2400,
        ...patch,
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockResolvedValue({ actions: [], limits: { max: 20, used: 0 }, variables: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('sandboxVerdict y cachedShare', () => {
    it('sin respuesta no hay cifras que verificar; con la validación fallida o marcada, quedan sin respaldo', () => {
        expect(sandboxVerdict(result())).toBe('verified');
        expect(sandboxVerdict(result({ validation: { ok: false } }))).toBe('unverified');
        expect(sandboxVerdict(result({ flagged: true }))).toBe('unverified');
        expect(sandboxVerdict(result({ status: 'failed' }))).toBeNull();
    });

    it('la parte leída de la caché, de 0 a 100', () => {
        expect(cachedShare({ tokens_in: 300, tokens_cached: 900 })).toBe(75);
        expect(cachedShare({ tokens_in: 0, tokens_cached: 0 })).toBe(0);
    });
});

describe('SandboxInspector', () => {
    it('antes de escribir explica qué revisa en cada respuesta', () => {
        render(wrap(<SandboxInspector last={null} handoffReason="" />));
        const panel = screen.getByRole('complementary', { name: 'Qué hizo el agente' });
        expect(within(panel).getByText('Antes de cada respuesta')).toBeTruthy();
        expect(within(panel).getByText('Lee lo que sabe')).toBeTruthy();
        expect(within(panel).getByText('Revisa sus cifras')).toBeTruthy();
        expect(within(panel).getByText('Sabe cuándo pasar el chat')).toBeTruthy();
    });

    it('lo que no sabe: dice qué le preguntaría al equipo, sin preguntarle a nadie (0.87.0)', () => {
        const asks = [{ question: '¿Reciben mascotas?', context: 'Quiere reservar para el viernes.', options: ['Sí', 'No'], reusable: true, when: null }];
        render(wrap(<SandboxInspector last={result({ validation: { ok: true, ask_team: asks } })} handoffReason="" />));
        expect(screen.getByText('Aquí le preguntaría a tu equipo: ¿Reciben mascotas?')).toBeTruthy();
        expect(screen.getByText(/En la prueba no se le pregunta a nadie\./)).toBeTruthy();
    });

    it('lo que pediría permiso para hacer va aparte de lo que preguntaría, y dice que no se hace nada (0.90.0)', () => {
        const team = [{ question: '¿Reciben mascotas?' }, { question: 'Reservar mesa: Ana, 4 personas', kind: 'approval' as const }];
        render(wrap(<SandboxInspector last={result({ validation: { ok: true, ask_team: team } })} handoffReason="" />));
        expect(screen.getByText('Aquí le preguntaría a tu equipo: ¿Reciben mascotas?')).toBeTruthy();
        expect(screen.getByText('Aquí le pediría permiso a tu equipo: Reservar mesa: Ana, 4 personas')).toBeTruthy();
        expect(screen.getByText(/En la prueba no se hace nada\./)).toBeTruthy();
    });

    it('después de responder dice el estado, si las cifras tienen respaldo, qué consultó y cuánto tardó', () => {
        render(
            wrap(
                <SandboxInspector
                    last={result({
                        tool_calls: [{ name: 'search_knowledge', input: {}, output: '[]', error: null }],
                        procedures: [{ id: 'prc_1', key: 'agendar', name: 'Agendar una cita' }],
                        usage: { tokens_in: 300, tokens_out: 80, tokens_cached: 900, cost_usd: 0.0021 },
                    })}
                    handoffReason=""
                />,
            ),
        );
        const panel = screen.getByRole('complementary', { name: 'Qué hizo el agente' });
        expect(within(panel).getByText('Respondió')).toBeTruthy();
        expect(within(panel).getByText('Cifras verificadas')).toBeTruthy();
        expect(within(panel).getByText('Siguió: Agendar una cita')).toBeTruthy();
        expect(within(panel).getByText(/^Consultó: /)).toBeTruthy();
        expect(within(panel).getByText('Respondió en 2,4 s')).toBeTruthy();
        expect(within(panel).getByText('Costo de esta respuesta: US$0,0021 (75 % leído de la caché)')).toBeTruthy();
        expect(within(panel).queryByText('Antes de cada respuesta')).toBeNull();
    });

    it('una acción no sale como consulta: lo que hizo lo dice su propia línea (0.90.0)', async () => {
        const action = (key: string, output: Record<string, unknown>) => ({ name: `action_${key}`, input: {}, output: JSON.stringify(output), error: null });
        vi.spyOn(api, 'get').mockResolvedValue({ actions: [{ id: 'aga_1', key: 'crear_factura', name: 'Crear factura' }], limits: { max: 20, used: 1 }, variables: [] });
        const simulated = action('crear_factura', { ok: true, simulated: true, summary: 'Crear factura\nValor: 120000' });
        const { rerender } = render(wrap(<SandboxInspector last={result({ tool_calls: [{ name: 'search_knowledge', input: {}, output: '[]', error: null }, simulated] })} handoffReason="" />));
        expect(await screen.findByText(/Habría usado «Crear factura»/)).toBeTruthy();
        expect(screen.getByText(/^Consultó: /).textContent).not.toMatch(/factura/i);
        // Si no hubo más, tampoco dice «Consultó: » ni que no consultó nada.
        rerender(wrap(<SandboxInspector last={result({ tool_calls: [simulated] })} handoffReason="" />));
        expect(screen.queryByText(/^Consultó: /)).toBeNull();
        expect(screen.queryByText(/No consultó nada más/)).toBeNull();
    });

    it('sin consultas lo dice, y si pasaría el chat muestra el motivo y el resumen para el equipo', () => {
        const { rerender } = render(wrap(<SandboxInspector last={result()} handoffReason="" />));
        expect(screen.getByText('No consultó nada más: respondió con la ficha, tus reglas y tus instrucciones.')).toBeTruthy();

        rerender(wrap(<SandboxInspector last={result({ status: 'handoff', reply: null, handoff_reason: 'asked_for_person', handoff_summary: 'Quiere una cita el sábado.' })} handoffReason="pidió una persona" />));
        expect(screen.getByText('Aquí pasaría el chat a tu equipo: pidió una persona')).toBeTruthy();
        expect(screen.getByText('Quiere una cita el sábado.', { exact: false })).toBeTruthy();
        expect(screen.queryByText(/No consultó nada más/)).toBeNull();
    });

    it('si falló, no habla de cifras y muestra por qué', () => {
        render(
            wrap(
                <SandboxInspector
                    last={result({ status: 'failed', reply: null, error: { reason: 'billing', code: null, message: 'La cuenta de Anthropic no tiene saldo.', detail: null, fix: 'platform_ai' } })}
                    handoffReason=""
                />,
            ),
        );
        expect(screen.getByText('Error')).toBeTruthy();
        expect(screen.queryByText('Cifras verificadas')).toBeNull();
        expect(screen.getByRole('alert').textContent).toContain('La cuenta de Anthropic no tiene saldo.');
        expect(screen.getByRole('link', { name: 'Abrir los ajustes de la IA' }).getAttribute('href')).toBe('/w/ws_1/plataforma?pestana=ajustes&seccion=ai');
    });
});
