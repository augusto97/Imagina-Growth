import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { campaignKeys } from '@/features/campaigns/api';
import { NewCampaignPage } from '@/features/campaigns/NewCampaignPage';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { formatRate, type SavingTip } from './savings';
import { SavingsSection } from './SavingsSection';

/* «Cómo pagar menos» (0.94.0): qué pasó, cuánto se ahorraría, de dónde sale y un botón que lo hace. */

const base = { messages: 120, cost: { usd: 1.5, local: 6000 }, saving: { usd: 1.2, local: 5000 }, rates: [{ country: 'CO', messages: 120, from: 0.0125, to: 0.002, since: '2027-01-01' }] };
const openChat: SavingTip = {
    ...base,
    key: 'open_chat',
    flows: [
        { id: 'fl_1', name: 'Bienvenida', messages: 100, draft: false },
        { id: 'fl_2', name: 'Con cambios', messages: 20, draft: true },
    ],
};
const neverRead: SavingTip = { ...base, key: 'never_read', people: 20, group: null };
const split: SavingTip = { ...base, key: 'split_replies', people: 2, agent: 30, told_at: null };

function show(tips: SavingTip[], { can = ['manageMarketing', 'manageInbox'], path = '/w/ws_1/consumo', patch = {} } = {}) {
    vi.spyOn(api, 'get').mockImplementation((url: string) =>
        Promise.resolve(
            url.endsWith('/savings')
                ? { days: 30, currency: 'COP', meta_check: null, tips, ...patch }
                : url.endsWith('/campaigns/options')
                  ? { segments: [{ id: 'sg_9', name: 'No leen tus WhatsApp', member_count: 20, is_system: false, folder: null }], active_channels: ['whatsapp'] }
                  : { data: [] },
        ),
    );
    const workspace = { id: 'ws_1', name: 'Tienda', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['viewDashboards', ...can] } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                    <TooltipProvider>
                        <Routes>
                            <Route path="/w/ws_1/consumo" element={<SavingsSection locale="es-CO" />} />
                            <Route path="/w/ws_1/campanas/nueva" element={<NewCampaignPage />} />
                            <Route path="*" element={<Where />} />
                        </Routes>
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return client;
}

function Where() {
    return <p data-testid="where">{useLocation().pathname}</p>;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Cómo pagar menos»', () => {
    it('sin nada que valga la pena no se ve', async () => {
        show([]);
        await waitFor(() => expect(api.get).toHaveBeenCalled());
        expect(screen.queryByText('Cómo pagar menos')).toBeNull();
    });

    it('dice qué pasó, cuánto se ahorraría y de dónde sale cada cifra', async () => {
        show([openChat], { patch: { meta_check: { month: '2026-11', pct: 80 } } });
        const row = within((await screen.findByText('Con el chat abierto, no mandes plantillas')).closest('li') as HTMLElement);
        expect(row.getByText(/^120 promociones de tus automatizaciones les salieron como plantilla/)).toBeTruthy();
        expect(row.getByText('Cerca de $5.000')).toBeTruthy();
        expect(row.getByText('menos al mes')).toBeTruthy();
        expect(row.getByText('Esos 120 mensajes costaron $6.000 en los últimos 30 días.')).toBeTruthy();
        expect(row.getByText(/^Colombia: 120 mensajes\. Una promoción cuesta US\$0,0125 y un mensaje del chat, US\$0,002\. Es la tarifa de Meta desde el 1 de ene de 2027\.$/)).toBeTruthy();
        expect(row.getByText(/^En noviembre de 2026 Meta te cobró el 80 % de lo que dan sus tarifas/)).toBeTruthy();
        // Sin tasa de cambio, en dólares.
        cleanup();
        show([{ ...openChat, cost: { usd: 1.5, local: null }, saving: { usd: 1.2, local: null } }]);
        expect(await screen.findByText('Cerca de US$1,20')).toBeTruthy();
    });

    it('prende la opción en las automatizaciones que se ven, después de confirmar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ changed: [{ id: 'fl_1', name: 'Bienvenida' }], skipped: [] });
        show([openChat]);
        fireEvent.click(await screen.findByRole('button', { name: 'Prenderlo en 1 automatización' }));
        const dialog = within(await screen.findByRole('alertdialog'));
        expect(dialog.getByText('Bienvenida')).toBeTruthy();
        // La que tiene cambios sin publicar se prende allá, con lo demás.
        expect(dialog.getByRole('link', { name: 'Con cambios' }).getAttribute('href')).toBe('/w/ws_1/flujos/fl_2');
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(dialog.getByRole('button', { name: 'Prenderlo' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/consumption/savings/open_chat', { flows: ['fl_1'] }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Prendido en 1 automatización.');
    });

    it('si alguien ya la había prendido, lo dice', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ changed: [], skipped: [] });
        show([openChat]);
        fireEvent.click(await screen.findByRole('button', { name: 'Prenderlo en 1 automatización' }));
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Prenderlo' }));
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Ya estaba prendido.'));
    });

    it('si todas tienen cambios sin publicar, lleva a cada una', async () => {
        show([{ ...openChat, flows: openChat.flows.slice(1, 2) }]);
        expect((await screen.findByRole('link', { name: 'Con cambios' })).getAttribute('href')).toBe('/w/ws_1/flujos/fl_2');
        expect(screen.queryByRole('button', { name: /^Prenderlo/ })).toBeNull();
    });

    it('guarda el grupo y abre una campaña nueva que ya lo deja por fuera', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) => Promise.resolve(url.endsWith('/never_read') ? { group: { id: 'sg_9', name: 'No leen tus WhatsApp' } } : { id: 'cmp_1' }));
        const client = show([neverRead]);
        // La lista de grupos de antes no tiene el que se guarda ahora.
        client.setQueryData(campaignKeys.options('ws_1'), { segments: [], active_channels: ['whatsapp'] });
        expect(await screen.findByText(/^En 90 días, 20 personas no leyeron, no tocaron ni respondieron/)).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Ver quiénes son' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Dejarlas por fuera de la próxima' }));

        expect((await screen.findByText('No leen tus WhatsApp')).closest('p')?.textContent).toBe('Sale sin No leen tus WhatsApp. Puedes cambiarlo en «¿A quién?».');
        fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Enero' } });
        fireEvent.submit(screen.getByRole('textbox').closest('form') as HTMLFormElement);
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/campaigns', { name: 'Enero', channel: 'whatsapp', segments_exclude: ['sg_9'] }));
        expect((await screen.findByTestId('where')).textContent).toBe('/w/ws_1/campanas/cmp_1/editar');
    });

    it('un grupo que ya no existe no se nombra ni se manda', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'cmp_1' });
        show([], { path: '/w/ws_1/campanas/nueva?canal=whatsapp&nombre=Enero&sin=sg_borrado' });
        fireEvent.submit((await screen.findByRole('textbox')).closest('form') as HTMLFormElement);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns', { name: 'Enero', channel: 'whatsapp' }));
        expect(screen.queryByText(/Sale sin/)).toBeNull();
    });

    it('le cuenta al equipo una vez; si solo es la IA, lleva a sus instrucciones', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ told: 2 });
        show([split]);
        expect(await screen.findByText(/^120 respuestas salieron justo después de otra.* 30 las mandó tu agente con IA\.$/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Contárselo a tu equipo' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/consumption/savings/split_replies', {}));
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Listo: les llegó a 2 personas.'));
        cleanup();

        show([{ ...split, told_at: '2026-12-03T15:00:00Z' }]);
        expect(await screen.findByText('Se lo contaste a tu equipo el 3 de dic de 2026.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Contárselo a tu equipo' })).toBeNull();
        cleanup();

        show([{ ...split, people: 0, agent: 120 }]);
        expect((await screen.findByRole('link', { name: 'Ver las instrucciones de tu agente' })).getAttribute('href')).toBe('/w/ws_1/bandeja/agente');
    });

    it('quien no puede hacerlo ve la cifra y a quién pedírselo', async () => {
        show([openChat, neverRead, split], { can: [] });
        expect(await screen.findAllByText('Pídeselo a quien maneja tus campañas.')).toHaveLength(2);
        expect(screen.getByText('Pídeselo a quien administra las conversaciones.')).toBeTruthy();
        expect(screen.queryAllByRole('button')).toHaveLength(0);
    });

    it('las tarifas llevan los decimales que tienen', () => {
        expect([formatRate(0.0125, 'es-CO'), formatRate(0.002, 'es-CO'), formatRate(0.074, 'es-CO'), formatRate(0.02, 'es-CO')]).toEqual(['US$0,0125', 'US$0,002', 'US$0,074', 'US$0,02']);
    });
});
