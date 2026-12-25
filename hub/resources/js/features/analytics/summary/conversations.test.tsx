import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { DetailOpenerProvider } from '@/features/home/Figure';
import { makeFormatters } from '../format';
import { ConversationsSummary } from './ConversationsSummary';
import { emptyAction, funnelSteps, salesSplit, type ConversationResults } from './conversations';

/* «Ventas desde conversaciones» arriba de Resultados (0.29.0, R1). */

afterEach(cleanup);

const fmt = makeFormatters('es-CO', 'COP');

const results = (patch: Partial<ConversationResults> = {}): ConversationResults => ({
    state: 'live',
    total: 2_190_000,
    orders: 9,
    ai: { revenue: 1_500_000, orders: 6 },
    team: { revenue: 690_000, orders: 3 },
    leads: { revenue: 0, orders: 0 },
    share_pct: 18.4,
    window_days: 5,
    previous: { total: 1_460_000, orders: 6 },
    change_pct: 50,
    funnel: { chats: 120, replied: 96, linked: 30, bought: 9 },
    quality: { scored: 38, average: 4.24 },
    ...patch,
});

function renderBlock(data: ConversationResults, abilities: string[] = ['useInbox', 'manageInbox', 'manageWorkspace'], opener?: { open: (m: string) => void; canChats: boolean }, orders: boolean | null = null) {
    const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities, capabilities: { store: true, services: false, can: null, orders } } as unknown as Workspace;
    const block = <ConversationsSummary data={data} fmt={fmt} base="/w/ws_1" compare="previous" />;
    return render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace, workspaces: [workspace] } as never}>
                {opener ? <DetailOpenerProvider value={opener as never}>{block}</DetailOpenerProvider> : block}
            </WorkspaceContext.Provider>
        </MemoryRouter>,
    );
}

describe('lógica del bloque', () => {
    it('el embudo da cada paso con su porcentaje sobre los chats', () => {
        expect(funnelSteps(results())).toEqual([
            { key: 'chats', value: 120, pct: null },
            { key: 'replied', value: 96, pct: 0.8 },
            { key: 'linked', value: 30, pct: 0.25 },
            { key: 'bought', value: 9, pct: 0.075 },
        ]);
        // Sin chats (solo ventas de un lead ganado) no inventa porcentajes.
        expect(funnelSteps(results({ funnel: { chats: 0, replied: 0, linked: 0, bought: 1 } })).map((s) => s.pct)).toEqual([null, null, null, null]);
    });

    it('el reparto solo lleva a quien vendió algo', () => {
        expect(salesSplit(results()).map((p) => [p.key, p.share])).toEqual([
            ['ai', 1_500_000 / 2_190_000],
            ['team', 690_000 / 2_190_000],
        ]);
    });

    it('sin chats, la acción que sirve', () => {
        expect(emptyAction('connect')?.to).toBe('conexiones?tarjeta=whatsapp');
        expect(emptyAction('agent_off')?.to).toBe('bandeja/agente?seccion=atiende&parte=horario');
        expect(emptyAction('quiet')?.to).toBe('bandeja');
        expect(emptyAction('live')).toBeNull();
    });
});

describe('ConversationsSummary', () => {
    it('donde no llegan los pedidos no habla de carritos: ahí solo hay enlaces de pago (0.95.0)', () => {
        const { container } = renderBlock(results(), undefined, undefined, false);
        expect(container.textContent).not.toMatch(/carrito/);
        expect(screen.getByText('con enlace de pago')).toBeInTheDocument();
        cleanup();
        expect(renderBlock(results(), undefined, undefined, true).container).toHaveTextContent('con enlace o carrito');
    });

    it('muestra el total, quién lo cerró, el embudo, la nota y el enlace a Desempeño', () => {
        renderBlock(results());
        expect(screen.getByText('Ventas por tus chats')).toBeInTheDocument();
        expect(screen.getByText(/2\.190\.000/)).toBeInTheDocument();
        expect(screen.getByText(/↑ 50/)).toBeInTheDocument();
        expect(screen.getByText('La IA')).toBeInTheDocument();
        expect(screen.getByText('Tu equipo')).toBeInTheDocument();
        expect(screen.queryByText('Clientes ganados')).toBeNull();
        expect(screen.getByText(/con enlace o carrito/)).toBeInTheDocument();
        expect(screen.getByText(/Nota promedio 4,2 de 5 · 38 chats calificados/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Ver desempeño/ })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=calidad');
    });

    it('sin chats no muestra ceros sueltos: dice qué hacer', () => {
        renderBlock(results({ state: 'connect', total: 0, orders: 0, funnel: { chats: 0, replied: 0, linked: 0, bought: 0 } }));
        expect(screen.getByText('Conecta tu WhatsApp para vender por chat')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Conectar WhatsApp/ })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(screen.queryByText(/\$\s?0/)).toBeNull();
        cleanup();

        renderBlock(results({ state: 'agent_off', total: 0, orders: 0 }), ['useInbox']);
        expect(screen.getByText(/Prende el agente con IA/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Prender el agente/ })).toBeNull(); // sin permiso, sin botón
    });
});

describe('llamadas de WhatsApp (0.35.0)', () => {
    const calls = { received: 12, answered: 10, missed: 2, missed_rate: 2 / 12, answer_seconds: 9, duration_seconds: 240, talk_seconds: 2400, by_person: [], by_day: [] };

    it('con llamadas, la línea con las contestadas y las perdidas y el enlace a Métricas', () => {
        renderBlock(results({ calls }));
        expect(screen.getByText('12 llamadas de WhatsApp · contestadas: 10 · perdidas: 2')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Ver las llamadas/ })).toHaveAttribute('href', '/w/ws_1/bandeja?tab=metricas');
    });

    it('sin llamadas o sin ofrecerlas, nada; sin la bandeja, sin enlace', () => {
        renderBlock(results({ calls: null }));
        expect(screen.queryByText(/llamadas? de WhatsApp/)).toBeNull();
        cleanup();
        renderBlock(results({ calls: { ...calls, received: 0, answered: 0, missed: 0, missed_rate: null } }));
        expect(screen.queryByText(/llamadas? de WhatsApp/)).toBeNull();
        cleanup();
        renderBlock(results({ calls }), ['viewDashboards']);
        expect(screen.getByText(/12 llamadas de WhatsApp/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Ver las llamadas/ })).toBeNull();
    });
});

describe('abrir cada cifra (0.33.0, R6)', () => {
    it('el total, quién lo cerró y cada paso del embudo abren su hoja', () => {
        const open = vi.fn<(metric: string) => void>();
        renderBlock(results(), undefined, { open, canChats: true });
        fireEvent.click(screen.getByRole('button', { name: /Ver las ventas por tus chats del periodo/ }));
        fireEvent.click(screen.getByRole('button', { name: /Ver las ventas que cerró la IA en el periodo/ }));
        fireEvent.click(screen.getByRole('button', { name: /Ver los chats que tuvieron respuesta/ }));
        fireEvent.click(screen.getByRole('button', { name: /Ver los chats que recibieron un enlace o un carrito/ }));
        fireEvent.click(screen.getByRole('button', { name: /Ver cada venta que salió de un chat/ }));
        expect(open.mock.calls.map((c) => c[0])).toEqual(['conversation_sales', 'ai_sales', 'replied', 'linked', 'conversation_sales']);
    });

    it('sin la bandeja, los chats son solo texto; el dinero se sigue abriendo', () => {
        renderBlock(results(), ['viewDashboards'], { open: vi.fn(), canChats: false });
        expect(screen.queryByRole('button', { name: /Ver los chats del periodo/ })).toBeNull();
        expect(screen.getByRole('button', { name: /Ver las ventas por tus chats del periodo/ })).toBeInTheDocument();
    });
});
