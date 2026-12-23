import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ReportSummary } from '@/features/agency/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { AiReport } from './api';
import { InformesPage } from './InformesPage';
import type { MonthlyFacts, MonthlyReportsIndex } from './reportsApi';

/*
 * Informes (0.84.0): cada cifra una vez, el estado solo cuando pide algo, el mes que se abre se ve desde arriba y cada persona decide
 * ahí mismo si le llegan por correo (la pantalla mandaba a «sus avisos» de Equipo, y ese interruptor no existía).
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

const summary = (patch: Partial<ReportSummary> = {}): ReportSummary => ({
    id: 'mrp_nov', period: '2026-11', month: 'noviembre de 2026', currency: 'COP', generated: 7024700, change_pct: 12.5, summary_source: 'fallback', has_pdf: true,
    data_until: null, in_progress: false, sent_at: '2026-12-01T13:00:00Z', recipients: { count: 1, masked: ['d***@g*****.co'] }, created_at: '2026-12-01T13:00:00Z', ...patch,
});
const facts: MonthlyFacts = {
    negocio: 'Pinturas', modo: 'tienda', mes: 'noviembre de 2026', periodo: { desde: '2026-11-01', hasta: '2026-11-30', mes: '2026-11', datos_hasta: null }, moneda: 'COP',
    dinero_generado: {
        total: 7024700, pedidos: 17, ventas_tienda: 218227300, participacion_pct: 3.2, mes_anterior: 6244000, cambio_vs_anterior_pct: 12.5,
        por_modulo: [
            { clave: 'flows', modulo: 'Automatizaciones', ventas: 4448900, pedidos: 8, participacion_pct: 63.3 },
            { clave: 'ai_agent', modulo: 'Agente de ventas con IA', ventas: 2575800, pedidos: 9, participacion_pct: 36.7 },
        ],
    },
    kpis: [
        { clave: 'ventas', nombre: 'Ventas', valor: 218227300, unidad: 'money', anterior: 166179200, cambio_pct: 31.3 },
        { clave: 'pedidos', nombre: 'Pedidos', valor: 356, unidad: 'count', anterior: 279, cambio_pct: 27.6 },
    ],
    hallazgos: [{ titulo: 'Se agotan las tijeras', severidad: 'opportunity', impacto: 7441200 }],
    conversaciones: { mes: { vendido: 2575800, vendido_por_la_ia: 1765000, vendido_por_el_equipo: 810800, negocios_cerrados_por_chat: 0 } },
    retorno: { precio_plan: 990000, veces: 7.1 },
};
const detail = { ...summary(), summary: 'En noviembre la plataforma ayudó a generar $7.024.700.\n\n• Automatizaciones fue lo que más aportó.', facts };
const weekly: AiReport = {
    id: 'air_1', kind: 'weekly', period_start: '2026-12-14', period_end: '2026-12-20', source: 'fallback', delivered_at: null, created_at: '2026-12-21T12:00:00Z',
    body: 'Así le fue a tu negocio esta semana:\n\n- **Ventas**: $59.989.100\n\n**Lo que encontramos**\n\n- Se agotan las tijeras',
    actions: [{ titulo: 'Repón las tijeras', detalle: 'Se agotan las tijeras', tipo: 'ruta', destino: 'hallazgos/ins_1', ruta: 'hallazgos/ins_1' }],
    facts: {
        moneda: 'COP',
        indicadores: [
            { metrica: 'revenue', nombre: 'Ventas', unidad: 'money', semana: 59989100, semana_anterior: 40000000, cambio_vs_anterior_pct: 50 },
            // Un informe viejo todavía trae el porcentaje de un porcentaje: la app lo dice en puntos.
            { metrica: 'conversion_rate', nombre: 'Conversión', unidad: 'percent', semana: 0.02, semana_anterior: 0.05, cambio_vs_anterior_pct: -60 },
        ],
        conversaciones: { semana: { vendido: 100000 }, semana_anterior: { vendido: 0 } },
    },
};

type Mock = Partial<MonthlyReportsIndex> & { detail?: object; weeks?: AiReport[]; lastWeek?: string };

function mock({ detail: one, weeks, lastWeek, ...index }: Mock = {}) {
    const recipients = { count: 1, masked: ['d***@g*****.co'] };
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/ai/reports')) return Promise.resolve({ data: weeks ?? [weekly], last_week: lastWeek ?? '2026-12-14' });
        if (url.includes('/ai/reports/')) return Promise.resolve((weeks ?? [weekly]).find((w) => url.endsWith(w.id)));
        if (url.endsWith('/reports/preview')) return Promise.resolve({ period: '2026-11', facts });
        if (/\/reports\/mrp_/.test(url)) return Promise.resolve({ report: { ...detail, ...one, id: url.split('/').pop() } });
        return Promise.resolve({ reports: [summary()], can_manage: true, last_month: '2026-11', recipients: { monthly: recipients, weekly: recipients }, emails: { monthly: true, weekly: true }, ...index });
    });
}

function Where() {
    const at = useLocation();
    return <span data-testid="url">{at.pathname + at.search}</span>;
}

function show(url = '/w/ws_a/reportes', abilities = ['viewDashboards', 'manageWorkspace', 'useAi']) {
    const ws = { id: 'ws_a', name: 'Pinturas', type: 'woocommerce', abilities, locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', settings: {}, modules: [], connections: {} } as unknown as Workspace;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter initialEntries={[url]}>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                    <TooltipProvider>
                        <InformesPage />
                        <Where />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    ).container;
}

const doc = (name = 'Informe de noviembre de 2026') => screen.findByRole('region', { name });

describe('Informes: el del mes', () => {
    it('dice cada cifra una vez y contra qué se compara, una sola vez para todas', async () => {
        mock();
        show();
        const report = await doc();
        await within(report).findByText('Tus cifras del mes');
        expect(report.textContent.match(/7\.024\.700/g)).toHaveLength(1);
        expect(report.textContent.match(/2\.575\.800/g)).toHaveLength(2); // lo de los chats y, en la barra, lo del agente
        expect(report.textContent.match(/mes anterior/g)).toHaveLength(2); // la del dinero generado y la de las cifras
        expect(within(report).queryByText(/fue lo que más aportó/)).toBeNull();
        expect(report.textContent).toMatch(/7,1 veces/);
        // Las recomendaciones se abren.
        expect(within(report).getByRole('link', { name: /Se agotan las tijeras/ }).getAttribute('href')).toBe('/w/ws_a/hallazgos');
    });

    it('con IA lleva su resumen, con las viñetas como lista', async () => {
        mock({ detail: { summary_source: 'ai' } });
        show();
        const report = await doc();
        expect((await within(report).findByText(/fue lo que más aportó/)).closest('li')).not.toBeNull();
        expect(report.textContent).not.toContain('•');
        expect(within(report).getByText(/Escrito con IA/)).toBeTruthy();
    });

    it('con una sola fuente lo dice en una frase, sin una barra que siempre está llena', async () => {
        mock({ detail: { facts: { ...facts, dinero_generado: { ...facts.dinero_generado, por_modulo: facts.dinero_generado.por_modulo.slice(0, 1) } } } });
        show();
        const report = await doc();
        expect(await within(report).findByText('Todo salió de Automatizaciones.')).toBeTruthy();
        expect(within(report).queryByText('De dónde salió')).toBeNull();
    });

    it('antes del primero, la vista previa lo dice una vez y se puede generar el de verdad', async () => {
        mock({ reports: [] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ report: summary(), sent: null });
        show();
        const report = await doc();
        expect(within(report).getAllByText('Vista previa')).toHaveLength(1);
        expect(screen.queryByRole('status')).toBeNull();
        fireEvent.click(within(report).getByRole('button', { name: 'Generar el de noviembre de 2026' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_a/reports/generate', { month: '2026-11', send: false }));
    });

    it('los anteriores se abren desde la lista, y con uno solo no hay lista', async () => {
        mock();
        show();
        await doc();
        expect(screen.queryByRole('heading', { name: 'Informes anteriores' })).toBeNull();
        cleanup();

        mock({ reports: [summary(), summary({ id: 'mrp_oct', period: '2026-10', month: 'octubre de 2026', generated: 0, change_pct: null, sent_at: null })] });
        show();
        await doc();
        const list = screen.getByRole('list', { name: 'Informes anteriores' });
        const row = within(list).getByRole('link', { name: /^octubre de 2026/ });
        expect(row.getAttribute('href')).toBe('/w/ws_a/reportes?informe=mrp_oct');
        // El que se ve y lo normal (enviado) no llevan insignia; lo que pide algo, sí.
        expect(within(list).getByText('Sin enviar')).toBeTruthy();
        expect(within(list).queryByText(/Enviado/)).toBeNull();
        fireEvent.click(row);
        await waitFor(() => expect(screen.getByTestId('url').textContent).toBe('/w/ws_a/reportes?informe=mrp_oct'));
    });

    it('cada quien prende o apaga los que le llegan; a quien no le llegan no se le ofrece', async () => {
        mock();
        const put = vi.spyOn(api, 'put').mockResolvedValue({ emails: { monthly: false, weekly: true }, recipients: { monthly: { count: 0, masked: [] }, weekly: { count: 1, masked: ['d***@g*****.co'] } } });
        show();
        const toggle = await screen.findByRole('switch', { name: 'Recibirlo por correo' });
        expect(toggle.getAttribute('aria-checked')).toBe('true');
        expect(screen.getByText(/día 1 de cada mes.*d\*\*\*@g\*\*\*\*\*\.co/)).toBeTruthy();
        fireEvent.click(toggle);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_a/reports/email', { report: 'monthly', on: false }));
        expect(await screen.findByText(/no le llega a nadie/i)).toBeTruthy();
        cleanup();

        mock({ emails: null });
        show();
        await doc();
        expect(screen.queryByRole('switch')).toBeNull();
    });
});

describe('Informes: el de la semana', () => {
    const week = 'Semana del 14 al 20 de diciembre de 2026';

    it('sin IA no repite en un texto las cifras ni las recomendaciones', async () => {
        mock();
        show('/w/ws_a/reportes?tipo=semanal');
        const report = await doc(week);
        expect(await within(report).findByText('Conversión')).toBeTruthy();
        expect(within(report).queryByText(/Así le fue a tu negocio/)).toBeNull();
        expect(within(report).queryByText('Lo que encontramos')).toBeNull();
        expect(report.textContent.match(/Se agotan las tijeras/g)).toHaveLength(1);
        expect(report.textContent).toMatch(/3 puntos/);
        expect(report.textContent).not.toMatch(/60/);
        // La acción es el enlace, y todavía no salió: el botón no dice «Reenviar».
        expect(within(report).getByRole('link', { name: /Repón las tijeras/ }).getAttribute('href')).toBe('/w/ws_a/hallazgos/ins_1');
        expect(within(report).getByText('Sin enviar')).toBeTruthy();
        expect(within(report).getByRole('button', { name: 'Enviar por correo' })).toBeTruthy();
    });

    it('con IA va su análisis y cuántas cifras se verificaron', async () => {
        const ai: AiReport = { ...weekly, source: 'ai', body: 'Tuviste una buena semana.', delivered_at: '2026-12-21T12:00:00Z', validation: { attempts: [{ ok: true, checked: 7, unknown: [] }] } };
        mock({ weeks: [ai] });
        show('/w/ws_a/reportes?tipo=semanal');
        const report = await doc(week);
        expect(await within(report).findByText('Tuviste una buena semana.')).toBeTruthy();
        expect(within(report).getByText(/7 cifras verificadas/)).toBeTruthy();
        expect(within(report).getByRole('button', { name: 'Reenviar por correo' })).toBeTruthy();
        expect(within(report).queryByText('Sin enviar')).toBeNull();
    });

    it('si falta la última semana ofrece escribirla; si ya está, rehacerla es lo secundario', async () => {
        mock({ lastWeek: '2026-12-21' });
        show('/w/ws_a/reportes?tipo=semanal');
        await doc(week);
        expect(screen.getByRole('button', { name: 'Escribir el de la última semana' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Escribirlo de nuevo' })).toBeNull();
        cleanup();

        mock();
        show('/w/ws_a/reportes?tipo=semanal');
        await doc(week);
        expect(screen.queryByRole('button', { name: 'Escribir el de la última semana' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Escribirlo de nuevo' })).toBeTruthy();
    });
});
