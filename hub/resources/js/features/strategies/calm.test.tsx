import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { BlockerBanner, MonthSummary } from './CatalogParts';
import { StrategyList } from './StrategyRow';
import type { StrategyRequirement, StrategySummary } from './types';
import { YourStrategies } from './YourStrategies';

/* El catálogo dice cada cosa una vez (0.84.0, docs/diseno/rediseno-v5.md §2.4): ni una tabla de ceros ni la misma insignia en
 * todas las filas. */

afterEach(cleanup);

const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: [] } as unknown as Workspace;

function wrap(node: ReactNode) {
    return (
        <MemoryRouter>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </MemoryRouter>
    );
}

const strategy = (over: Partial<StrategySummary>): StrategySummary =>
    ({
        key: 'nps',
        name: 'Escucha a tus clientes',
        promise: 'Una pregunta corta mide qué tan felices están.',
        goal: 'reputation',
        status: 'active',
        relevant: true,
        problems: [],
        requirements: [],
        plans: [],
        potential: null,
        recommended_rank: null,
        result: { revenue: '0.00', orders: 0, conversions: null, messages: null },
        change_pct: null,
        activated_at: '2026-12-03T15:00:00Z',
        ...over,
    }) as unknown as StrategySummary;

const yours = (strategies: StrategySummary[]) => wrap(<YourStrategies strategies={strategies} currency="COP" open={(k) => `/w/ws_1/estrategias/${k}`} onOrders={() => undefined} />);

describe('«Tus estrategias» sin una tabla de ceros', () => {
    it('sin ventas todavía, cada fila deja solo su nombre y desde cuándo está prendida', () => {
        render(yours([strategy({ key: 'nps', name: 'Uno' }), strategy({ key: 'welcome_popup', name: 'Dos' }), strategy({ key: 'web_chat', name: 'Tres', activated_at: null })]));
        const rows = screen.getAllByRole('listitem');
        expect(rows).toHaveLength(3);
        expect(within(rows[0] as HTMLElement).getByText(/^Prendida desde el 3 (de )?dic/)).toBeInTheDocument();
        // Ni «$0», ni barras vacías, ni la misma frase en todas.
        expect(screen.queryByText(/\$\s?0/)).not.toBeInTheDocument();
        expect(screen.queryByText(/Trabajando: los primeros resultados/)).not.toBeInTheDocument();
        // Encendida desde su herramienta: sin fecha no se inventa una.
        expect(within(rows[2] as HTMLElement).queryByText(/Prendida desde/)).not.toBeInTheDocument();
        expect(screen.getByText(/aquí sale cuánto trajo cada una/)).toBeInTheDocument();
    });

    it('con ventas, la cifra va solo en la que las trajo y las demás dicen lo suyo', () => {
        render(
            yours([
                strategy({ key: 'winback', name: 'Con ventas', result: { revenue: '450000.00', orders: 2, conversions: null, messages: null } }),
                strategy({ key: 'welcome_popup', name: 'Con contactos', result: { revenue: '0.00', orders: 0, conversions: { kind: 'captures', count: 12 }, messages: null } }),
                strategy({ key: 'ai_sales_agent', name: 'Con problema', status: 'attention', problems: [{ code: 'ai_unavailable', message: 'La IA no está disponible.' }] }),
            ]),
        );
        const [sold, captured, broken] = screen.getAllByRole('listitem') as [HTMLElement, HTMLElement, HTMLElement];
        // La misma cifra no se dice dos veces en la fila.
        expect(within(sold).getAllByText(/450\.000/)).toHaveLength(1);
        expect(within(captured).getByText('12 contactos captados este mes')).toBeInTheDocument();
        expect(within(captured).queryByText(/\$\s?0/)).not.toBeInTheDocument();
        expect(within(broken).getByText('La IA no está disponible.')).toBeInTheDocument();
        expect(within(broken).getByText('Revisar')).toBeInTheDocument();
        // Una prendida que trabaja no lleva insignia: es lo normal.
        expect(within(sold).queryByText('Prendida')).not.toBeInTheDocument();
    });
});

describe('la cifra del mes', () => {
    it('en cero lo dice con una frase y no con «$0»', () => {
        const { rerender } = render(wrap(<MonthSummary revenue={0} currency="COP" change={null} work={{ active: 2, attention: 0, waiting: 0 }} ready={5} />));
        expect(screen.getByText('Todavía no han generado ventas este mes')).toBeInTheDocument();
        expect(screen.queryByText(/\$\s?0/)).not.toBeInTheDocument();
        rerender(wrap(<MonthSummary revenue={450000} currency="COP" change={-0.42} work={{ active: 2, attention: 0, waiting: 0 }} ready={5} />));
        expect(screen.getByText(/\$\s?450\.000/)).toBeInTheDocument();
        expect(screen.queryByText('Todavía no han generado ventas este mes')).not.toBeInTheDocument();
    });
});

describe('lo que frena a varias', () => {
    const requirement = (over: Partial<StrategyRequirement>): StrategyRequirement => ({ key: 'ai', met: false, required: true, label: 'La IA disponible', hint: 'Falta conectar una clave de IA.', action: 'Conectar mi clave de IA', to: 'ia', ...over });

    it('se dice como una frase, con el botón que lo resuelve', () => {
        render(wrap(<BlockerBanner blocker={{ requirement: requirement({}), count: 2 }} base="/w/ws_1" />));
        expect(screen.getByText('2 estrategias esperan la IA')).toBeInTheDocument();
        expect(screen.getByText('Falta conectar una clave de IA.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar mi clave de IA' })).toHaveAttribute('href', '/w/ws_1/ia');
        cleanup();
        render(wrap(<BlockerBanner blocker={{ requirement: requirement({ key: 'email', label: 'Tu correo conectado' }), count: 4 }} base="/w/ws_1" />));
        expect(screen.getByText('4 estrategias esperan que conectes tu correo')).toBeInTheDocument();
    });
});

describe('todas las estrategias, en filas', () => {
    it('«Lista para prender» no se repite en cada una: lo dice la acción; la insignia queda para la que es distinta', () => {
        render(
            wrap(
                <StrategyList
                    strategies={[
                        strategy({ key: 'nps', name: 'Lista', status: 'available', result: null }),
                        strategy({ key: 'winback', name: 'Trabajando', status: 'active' }),
                        strategy({ key: 'ai_sales_agent', name: 'Con problema', status: 'attention', problems: [{ code: 'ai_unavailable', message: 'La IA no está disponible.' }] }),
                        strategy({ key: 'google_reviews', name: 'Sin requisito', status: 'needs_setup', result: null, requirements: [{ key: 'google_url', met: false, required: true, label: 'El enlace de tus reseñas en Google', hint: null, action: 'Agregar el enlace', to: 'resenas' }] }),
                    ]}
                    currency="COP"
                    open={(k) => `/w/ws_1/estrategias/${k}`}
                />,
            ),
        );
        const [ready, working, broken, missing] = screen.getAllByRole('listitem') as [HTMLElement, HTMLElement, HTMLElement, HTMLElement];
        expect(within(ready).queryByText('Lista para prender')).not.toBeInTheDocument();
        expect(within(ready).getByText('Prender')).toBeInTheDocument();
        expect(within(ready).getByRole('link')).toHaveAttribute('href', '/w/ws_1/estrategias/nps');
        expect(within(working).getByText('Prendida')).toBeInTheDocument();
        expect(within(broken).getByText('Revisar')).toBeInTheDocument();
        expect(within(broken).getByText('La IA no está disponible.')).toBeInTheDocument();
        expect(within(missing).getByText('Falta: El enlace de tus reseñas en Google')).toBeInTheDocument();
    });
});
