import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import texts from '@/locales/es-CO/connections.json';
import type { Connection, GoogleAssets, LinkedInAssets, MetaAssets } from './api';
import { AssetsDialog } from './Pickers';

/* Elegir las cuentas (0.77.0): lo que un proveedor no entrega no bloquea lo demás, y con una de las dos de Meta alcanza. */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const pick = texts.connections.pick;

const google: GoogleAssets = {
    ads_customers: [{ id: '1234567890', name: 'Pinturas', manager: false, currency: 'COP', login_customer_id: null }],
    properties: [{ id: 'properties/321', name: 'Tienda', account: 'Pinturas' }],
    problems: [],
    scopes: { ads: true, data_manager: true, analytics: true },
};
const meta: MetaAssets = {
    ad_accounts: [{ id: '998877', name: 'Pinturas Ads', currency: 'COP' }],
    datasets: [{ id: '11112222', name: 'Píxel de la tienda', ad_account_id: '998877' }],
    pages: [],
};

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const ACTIONS = [
    { id: '55', name: 'Compras web', type: 'WEBPAGE', status: 'ENABLED' },
    { id: '66', name: 'Leads calificados', type: 'UPLOAD_CLICKS', status: 'ENABLED' },
];

/** `saved`: lo que ya usa Medición, o 'fail' si no se pudo leer. */
const open = (provider: 'google' | 'meta' | 'linkedin', assets: GoogleAssets | MetaAssets | LinkedInAssets, saved?: Record<string, string | null> | 'fail') => {
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        path.endsWith('/measurement/destinations')
            ? saved === 'fail'
                ? Promise.reject(new Error('x'))
                : Promise.resolve({ destinations: saved ? [{ id: 'dst_1', platform: provider, credentials: saved, connection: { id: 'oac_1' } }] : [], events: [] })
            : Promise.resolve(path.includes('property=') ? { streams: [{ id: 'properties/321/dataStreams/9', name: 'Sitio', measurement_id: 'G-1' }] } : path.includes('customer=') ? { conversion_actions: saved ? ACTIONS : [] } : assets),
    );
    const post = vi.spyOn(api, 'post').mockResolvedValue({ destination: {} });
    const connection = { id: 'oac_1', provider, kind: 'workspace', status: 'active', account_name: 'Ana', scopes: [], uses: provider === 'linkedin' ? ['conversions'] : [] } as unknown as Connection;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <AssetsDialog connection={connection} onClose={() => undefined} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return post;
};

const save = () => screen.getByRole<HTMLButtonElement>('button', { name: pick.save });

describe('Google: una lista que falla no bloquea la otra', () => {
    it('sin las cuentas de Ads dice el motivo y deja elegir y guardar Analytics', async () => {
        const post = open('google', { ...google, ads_customers: [], problems: [{ part: 'ads', message: 'Esta cuenta de Google no tiene ninguna cuenta de Google Ads.' }] });
        expect(await screen.findByText(pick.google.adsProblem)).toBeTruthy();
        expect(screen.getByText(/no tiene ninguna cuenta de Google Ads/)).toBeTruthy();
        expect(screen.queryByLabelText(pick.google.customer)).toBeNull();

        fireEvent.change(screen.getByLabelText(pick.google.property), { target: { value: 'properties/321' } });
        const stream = await screen.findByRole('option', { name: 'Sitio (G-1)' });
        fireEvent.change(stream.closest('select') as HTMLSelectElement, { target: { value: 'properties/321/dataStreams/9' } });
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', expect.objectContaining({ ads_customer_id: null, ga4_stream: 'properties/321/dataStreams/9' })));
    });

    it('y al revés: sin Analytics se guarda Google Ads', async () => {
        const post = open('google', { ...google, properties: [], problems: [{ part: 'analytics', message: 'Google Analytics no entregó la lista (403).' }] });
        expect(await screen.findByText(pick.google.analyticsProblem)).toBeTruthy();
        fireEvent.change(screen.getByLabelText(pick.google.customer), { target: { value: '1234567890' } });
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', expect.objectContaining({ ads_customer_id: '1234567890', ga4_stream: null })));
    });
});

describe('Google: una casilla sin marcar (0.81.0)', () => {
    it('dice cuál permiso faltó y vuelve a pedirlo desde aquí, con un solo botón', async () => {
        const post = open('google', { ...google, ads_customers: [], scopes: { ads: false, data_manager: false, analytics: false } });
        expect(await screen.findByText(pick.google.missingAds)).toBeTruthy();
        expect(screen.getByText(pick.google.missingAnalytics)).toBeTruthy();
        expect(screen.getAllByText(pick.google.missingTitle)).toHaveLength(1);
        post.mockResolvedValue({ url: '#google' });
        fireEvent.click(screen.getByRole('button', { name: pick.google.reconnect }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/google/start', { return: 'conexiones' }));
    });
});

describe('Meta: el píxel, la cuenta publicitaria o los dos', () => {
    it('guarda solo la cuenta y dice qué queda sin enviar', async () => {
        const post = open('meta', meta);
        const account = await screen.findByLabelText(pick.meta.adAccount);
        expect(save().disabled).toBe(true);
        expect(screen.getByText(pick.meta.oneIsEnough)).toBeTruthy();
        fireEvent.change(account, { target: { value: '998877' } });
        expect(screen.getByText(pick.meta.onlyAccount)).toBeTruthy();
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', { dataset_id: null, ad_account_id: '998877' }));
    });

    it('guarda solo el píxel si la persona quita la cuenta', async () => {
        const post = open('meta', meta);
        fireEvent.change(await screen.findByLabelText(pick.meta.dataset), { target: { value: '11112222' } });
        fireEvent.change(screen.getByLabelText(pick.meta.adAccount), { target: { value: '' } });
        expect(screen.getByText(pick.meta.onlyPixel)).toBeTruthy();
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', { dataset_id: '11112222', ad_account_id: null }));
    });
});

describe('Abrir con lo elegido y poder quitarlo (0.80.0)', () => {
    const PATH = '/api/w/ws_1/connections/oac_1/measurement';
    const two = { ...google, ads_customers: [...google.ads_customers, { id: '5550001111', name: 'Pinturas México', manager: false, currency: 'MXN', login_customer_id: '777' }] };
    const saved = { ads_customer_id: '1234567890', conversion_action_purchase: '55', conversion_action_lead_qualified: '66', measurement_id: 'G-1' };
    const select = (name: string) => screen.getByLabelText<HTMLSelectElement>(name);

    it('Google abre con la cuenta, las acciones y el sitio que ya se usan, y guardar no vuelve a pedir la clave', async () => {
        const post = open('google', two, saved);
        await screen.findByLabelText(pick.google.customer);
        expect(select(pick.google.customer).value).toBe('1234567890');
        await waitFor(() => expect(select(pick.google.action.purchase).value).toBe('55'));
        expect(select(pick.google.action.lead_qualified).value).toBe('66');
        expect(select(pick.google.property).selectedOptions[0]?.textContent).toBe('G-1 (en uso)');
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[0]).toBe(PATH);
        expect(post.mock.calls[0]?.[1]).toMatchObject({ ads_customer_id: '1234567890', conversion_action_purchase: '55', conversion_action_lead_qualified: '66' });
        expect(post.mock.calls[0]?.[1]).not.toHaveProperty('ga4_stream');
    });

    it('otra cuenta de Google Ads va con su administradora y sin las acciones de la anterior', async () => {
        const post = open('google', two, saved);
        fireEvent.change(await screen.findByLabelText(pick.google.customer), { target: { value: '5550001111' } });
        expect(screen.getByText(pick.changes)).toBeTruthy();
        await waitFor(() => expect(select(pick.google.action.purchase).value).toBe(''));
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith(PATH, expect.objectContaining({ ads_customer_id: '5550001111', ads_login_customer_id: '777', conversion_action_purchase: null, conversion_action_lead_qualified: null })));
    });

    it('«No usar» quita la cuenta de anuncios y deja Analytics', async () => {
        const post = open('google', two, saved);
        fireEvent.change(await screen.findByLabelText(pick.google.customer), { target: { value: '' } });
        expect(select(pick.google.customer).selectedOptions[0]?.textContent).toBe(pick.notUse);
        expect(screen.getByText(pick.removes)).toBeTruthy();
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith(PATH, expect.objectContaining({ ads_customer_id: null, conversion_action_purchase: null })));
    });

    it('si Google no mostró las cuentas o no se supo qué había guardado, nada se quita sin querer', async () => {
        const post = open('google', { ...google, ads_customers: [], problems: [{ part: 'ads', message: 'x' }] }, saved);
        await screen.findByText(pick.google.adsProblem);
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith(PATH, {}));
        cleanup();
        const again = open('google', two, 'fail');
        fireEvent.change(await screen.findByLabelText(pick.google.customer), { target: { value: '1234567890' } });
        fireEvent.click(save());
        await waitFor(() => expect(again).toHaveBeenLastCalledWith(PATH, { ads_customer_id: '1234567890' }));
    });

    it('LinkedIn: «No usar» también quita la cuenta de las conversiones', async () => {
        const urn = 'urn:li:sponsoredAccount:507';
        const post = open('linkedin', { ad_accounts: [{ urn, id: '507', name: 'Clínica', currency: 'COP', test: false }], pages: [], ad_account: urn, page: null } as unknown as LinkedInAssets, { ad_account_id: '507' });
        const account = await screen.findByLabelText<HTMLSelectElement>(pick.linkedin.account);
        expect(account.value).toBe(urn);
        fireEvent.change(account, { target: { value: '' } });
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/linkedin', expect.objectContaining({ ad_account: null })));
        await waitFor(() => expect(post).toHaveBeenCalledWith(PATH, { ad_account_id: null }));
    });
});
