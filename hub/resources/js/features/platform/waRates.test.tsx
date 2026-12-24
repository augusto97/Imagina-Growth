import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { WaRatesData } from './settings-api';
import { WaRatesPanel } from './WaRatesPanel';

/* Tarifas de WhatsApp de la plataforma (0.84.0): una actualización de fondo no borra lo que la persona está escribiendo. */

const t = i18n.getFixedT('es-CO');
const workspace = { id: 'ws_1', name: 'Café del Eje', locale: 'es-CO', currency: 'COP', abilities: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', is_platform_admin: true }, workspaces: [workspace] } as unknown as Me;

const rates = (marketing: number): WaRatesData => ({
    effective_from: '2026-10-01',
    stale: false,
    stale_after_days: 120,
    bundled_from: '2026-07-01',
    source_url: 'https://example.com/tarifas',
    markets: ['CO'],
    categories: ['marketing'],
    rates: { CO: { marketing, utility: null, authentication: null, service: null } },
    upcoming: [],
    dates: ['2026-10-01'],
});

function show() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <WaRatesPanel />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return client;
}

const field = () => screen.findByRole<HTMLInputElement>('textbox', { name: 'Colombia · Marketing' });

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Tarifas de WhatsApp', () => {
    it('al actualizarse sola la consulta, lo que se está escribiendo sigue ahí', async () => {
        const user = userEvent.setup();
        const get = vi.spyOn(api, 'get').mockResolvedValue(rates(0.0125));
        const client = show();
        await user.clear(await field());
        await user.type(await field(), '0,02');
        await act(() => client.refetchQueries());
        expect(get).toHaveBeenCalledTimes(2);
        expect((await field()).value).toBe('0,02');
    });

    it('al cargar las tarifas incluidas, los campos muestran las nuevas aunque la fecha sea la misma', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(rates(0.0125));
        vi.spyOn(api, 'post').mockResolvedValue(rates(0.03));
        show();
        await user.clear(await field());
        await user.type(await field(), '0,5');
        await user.click(screen.getByRole('button', { name: t('platformSettings.waRates.seed') }));
        await vi.waitFor(async () => expect((await field()).value).toBe('0,03'));
    });

    it('muestra la de hoy y, aparte, la que ya está cargada para más adelante con lo que cambia', async () => {
        const user = userEvent.setup();
        const both: WaRatesData = {
            ...rates(0.0125),
            upcoming: [{ effective_from: '2099-01-01', rates: { CO: { marketing: 0.02, utility: null, authentication: null, service: null } } }],
        };
        vi.spyOn(api, 'get').mockResolvedValue(both);
        const put = vi.spyOn(api, 'put').mockResolvedValue(both);
        show();
        // Hoy: la que rige, y se avisa que hay otra lista.
        expect((await field()).value).toBe('0,0125');
        expect(screen.getByText('Desde el 1 de enero de 2099 rigen otras, que ya están cargadas.')).toBeInTheDocument();
        expect(screen.queryByText(/^Hoy: /)).toBeNull();

        await user.click(screen.getByRole('radio', { name: 'Desde el 1 de enero de 2099' }));
        expect((await field()).value).toBe('0,02');
        expect(screen.getByText('Hoy: 0,0125')).toBeInTheDocument();
        // Guardar esa no toca la de hoy: sale con su fecha.
        await user.clear(await field());
        await user.type(await field(), '0,021');
        await user.click(screen.getByRole('button', { name: t('platformSettings.waRates.save') }));
        await vi.waitFor(() => expect(put).toHaveBeenCalledWith('/api/platform/wa-rates', expect.objectContaining({ effective_from: '2099-01-01' })));
        expect(await screen.findByRole('radio', { name: 'Desde el 1 de enero de 2099' })).toBeChecked();
    });
});
