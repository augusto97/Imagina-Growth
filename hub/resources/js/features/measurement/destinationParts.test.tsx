import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { AdsSheet } from '@/features/connections/Sheets';
import { adsStatus } from '@/features/connections/hub';
import type { Destination, DestinationPart } from './api';
import { DestinationsTab } from './DestinationsTab';
import { destinationErrors, missingHalf, showsParts } from './logic';

/* Cada envío de una cuenta de anuncios con su propio estado, y la mitad que falta elegir (0.77.0). */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', role: 'owner', abilities: ['manageWorkspace', 'viewDashboards'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const part = (key: string, over: Partial<DestinationPart> = {}): DestinationPart => ({ key, error: null, delivered_at: null, until: null, ...over });
const google = (over: Partial<Destination> = {}): Destination => ({
    id: 'dst_1', platform: 'google', name: 'Google', mode: 'server_only', pixel_id: 'G-1', events_enabled: ['order.paid'], test_event_code: null, status: 'active',
    last_error: null, last_delivered_at: null, parts: [], credentials: { ads_customer_id: '123' }, endpoints: { ga4: true, google_data_manager: true }, spend_import: true,
    connection: null, linkedin: null, created_at: null, ...over,
});
const failing = google({
    last_error: 'La cuenta de Google Ads no aceptó los términos.',
    last_delivered_at: new Date().toISOString(),
    parts: [part('ga4', { delivered_at: new Date().toISOString() }), part('google_data_manager', { error: 'La cuenta de Google Ads no aceptó los términos.' }), part('spend', { until: '2026-12-20' })],
});
const onlyAccount = google({ platform: 'meta', name: 'Meta', pixel_id: null, credentials: { ad_account_id: '998877' }, endpoints: { meta_capi: false }, parts: [part('spend', { until: '2026-12-20' })] });

const mount = (node: React.ReactNode) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );

beforeAll(async () => {
    await loadAllTexts();
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Anuncios: qué parte falla', () => {
    it('la tarjeta dice que Google Ads falla aunque Analytics reciba todo', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => (path.endsWith('/destinations') ? Promise.resolve({ destinations: [failing], events: [] }) : Promise.reject(new Error('x'))));
        mount(<DestinationsTab />);
        const row = (await screen.findByText('Google Ads:')).closest('li') as HTMLElement;
        expect(within(row).getByText('La cuenta de Google Ads no aceptó los términos.')).toBeTruthy();
        expect((screen.getByText('Google Analytics:').closest('li') as HTMLElement).textContent).toContain('lo último llegó');
        expect((screen.getByText('Gasto en anuncios:').closest('li') as HTMLElement).textContent).toContain('20 de diciembre');
        // El motivo sale una sola vez, al lado de lo que falla.
        expect(screen.getAllByText('La cuenta de Google Ads no aceptó los términos.')).toHaveLength(1);
    });

    it('la hoja de Conexiones muestra lo mismo', () => {
        mount(<AdsSheet provider="google" info={undefined} destination={failing} canSeeDestinations={false} onPick={() => undefined} />);
        expect((screen.getByText('Google Ads:').closest('li') as HTMLElement).textContent).toContain('no aceptó los términos');
        expect(adsStatus(undefined, failing).label).toBe('deliveryError');
    });

    it('un error de antes de la actualización, sin la parte, se sigue viendo; en pausa no hay detalle', () => {
        expect(destinationErrors({ last_error: 'Token vencido', parts: [part('ga4')] })).toEqual([{ part: null, message: 'Token vencido' }]);
        expect(destinationErrors(failing)).toEqual([{ part: 'google_data_manager', message: 'La cuenta de Google Ads no aceptó los términos.' }]);
        expect(showsParts(failing)).toBe(true);
        expect(showsParts({ ...failing, status: 'paused' })).toBe(false);
        expect(showsParts(google({ parts: [part('ga4')] }))).toBe(false);
    });
});

describe('Anuncios: una cuenta sin la otra', () => {
    it('dice qué mitad falta', () => {
        expect(missingHalf(onlyAccount)).toBe('sales');
        expect(missingHalf(google({ platform: 'meta', credentials: { ad_account_id: null }, endpoints: { meta_capi: true }, spend_import: false }))).toBe('spend');
        expect(missingHalf(google())).toBeNull();
        expect(missingHalf(google({ platform: 'linkedin', credentials: {}, endpoints: { linkedin_capi: true }, spend_import: false }))).toBeNull();
        for (const p of ['meta', 'google', 'tiktok']) for (const half of ['sales', 'spend']) expect(i18n.exists(`connections.destination.missing.${half}_${p}`)).toBe(true);
        for (const k of ['meta_capi', 'ga4', 'google_data_manager', 'tiktok_events', 'linkedin_capi', 'spend']) expect(i18n.exists(`connections.destination.part.name.${k}`)).toBe(true);
    });

    it('la cuenta publicitaria sin píxel no sale como falla ni promete que envía ventas', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => (path.endsWith('/destinations') ? Promise.resolve({ destinations: [onlyAccount], events: [] }) : Promise.reject(new Error('x'))));
        mount(<DestinationsTab />);
        expect(await screen.findByText('Trae el gasto y sirve para audiencias.')).toBeTruthy();
        expect(screen.getByText('Para enviar también tus ventas de la web, elige el píxel en Conexiones.')).toBeTruthy();
        expect(screen.queryByText('Qué se envía')).toBeNull();
        expect(adsStatus(undefined, onlyAccount)).toMatchObject({ tone: 'on', label: 'spendOnly' });
    });
});
