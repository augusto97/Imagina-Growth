import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import texts from '@/locales/es-CO/connections.json';
import type { Connection, MetaAssets } from './api';
import { metaHints } from './metaPicker';
import { AssetsDialog } from './Pickers';
import { KNOWN_DETAILS, PROVIDER_DETAILS, returnReason, safeDetail } from './returnReason';

const t = i18n.t.bind(i18n);
const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const connection = { id: 'oac_1', provider: 'meta', kind: 'workspace', status: 'active', account_name: 'Ana', scopes: [], uses: [] } as unknown as Connection;

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const assets = (over: Partial<MetaAssets> = {}): MetaAssets =>
    ({ ad_accounts: [], datasets: [], pages: [], problems: [], missing: { messenger: [], instagram: [] }, ...over });

describe('El motivo de la vuelta (0.52.1)', () => {
    it('tiene un texto para cada código conocido', () => {
        for (const code of KNOWN_DETAILS) expect(texts.connections.detail[code]).toBeTruthy();
    });

    it('suma lo que hay que revisar según el código de Google', () => {
        expect(returnReason(t, 'exchange', null)).toBe(texts.connections.reason.exchange);
        expect(returnReason(t, 'provider', 'redirect_uri_mismatch')).toBe(`${texts.connections.reason.provider} ${texts.connections.detail.redirect_uri_mismatch}`);
        expect(returnReason(t, 'exchange', 'no_refresh_token')).toContain('Google');
        // Un código que no conocemos se muestra tal cual, para que soporte lo busque.
        expect(returnReason(t, 'provider', 'temporarily_unavailable')).toContain('temporarily_unavailable');
        // Un motivo desconocido usa el genérico.
        expect(returnReason(t, 'otra_cosa', null)).toBe(texts.connections.reason.provider);
    });

    it('usa el texto de Microsoft cuando lo hay y los que ya dicen todo van solos (0.69.7)', () => {
        const by = texts.connections.detailBy as Record<string, Record<string, string>>;
        for (const [provider, codes] of Object.entries(PROVIDER_DETAILS)) for (const code of codes) expect(by[provider]?.[code]).toBeTruthy();
        expect(returnReason(t, 'not_configured', 'invalid_client', 'microsoft')).toBe(by.microsoft?.invalid_client);
        expect(returnReason(t, 'exchange', 'no_refresh_token', 'microsoft')).toContain('myapps.microsoft.com');
        // Google sigue con el suyo.
        expect(returnReason(t, 'exchange', 'no_refresh_token', 'google')).toContain('Google');
        expect(returnReason(t, 'provider', 'admin_consent_required', 'microsoft')).toBe(texts.connections.detail.admin_consent_required);
        expect(returnReason(t, 'asset', 'no_mailbox', 'microsoft')).toBe(texts.connections.detail.no_mailbox);
        // TikTok (0.69.7): código vencido, llaves de la app y perfil de desarrollador.
        expect(returnReason(t, 'exchange', 'invalid_grant', 'tiktok')).toBe(by.tiktok?.invalid_grant);
        expect(returnReason(t, 'exchange', 'invalid_client', 'tiktok')).toContain('Plataforma → Ajustes → TikTok');
        expect(returnReason(t, 'exchange', 'developer_not_approved', 'tiktok')).toContain('TikTok for Developers');
    });

    it('no deja que la URL meta texto', () => {
        expect(safeDetail('<b>x</b>')).toBeNull();
        expect(safeDetail('Invalid Client')).toBeNull();
        expect(safeDetail('a'.repeat(60))).toBeNull();
        expect(safeDetail(null)).toBeNull();
        expect(safeDetail('invalid_client')).toBe('invalid_client');
        expect(returnReason(t, 'provider', '<script>')).toBe(texts.connections.reason.provider);
    });
});

describe('Avisos de Meta (0.52.1)', () => {
    it('separa lo de los anuncios, las páginas y los permisos', () => {
        expect(metaHints(assets())).toEqual({ ads: null, adsCode: null, pages: null, missing: { messenger: [], instagram: [] }, reconnect: false, noInstagram: false });
        expect(metaHints(assets({ problems: [{ part: 'ads', message: '(#200) Requires ads_read' }] }))).toMatchObject({ ads: '(#200) Requires ads_read', adsCode: 'ads_access' });
        expect(metaHints(assets({ problems: [{ part: 'ads', code: 'ads_scope', message: 'x' }] })).adsCode).toBe('ads_scope');
        // Páginas sin Instagram vinculado (y sin que falten permisos de Instagram).
        const sola = { id: '5555555', name: 'Pinturas', instagram: null };
        expect(metaHints(assets({ pages: [sola] })).noInstagram).toBe(true);
        expect(metaHints(assets({ pages: [sola], missing: { messenger: [], instagram: ['instagram_basic'] } })).noInstagram).toBe(false);
        expect(metaHints(assets({ pages: [{ ...sola, instagram: { id: '1', username: 'p' } }] })).noInstagram).toBe(false);
        const sinPaginas = metaHints(assets({ problems: [{ part: 'pages', message: 'Missing permissions' }], missing: { messenger: ['pages_messaging'], instagram: [] } }));
        expect(sinPaginas).toMatchObject({ pages: 'Missing permissions', reconnect: true });
        // Sin páginas, que falten los de Instagram no pide volver a conectar por sí solo.
        expect(metaHints(assets({ missing: { messenger: [], instagram: ['instagram_basic'] } })).reconnect).toBe(false);
        const page = { id: '5555555', name: 'Pinturas', instagram: null };
        expect(metaHints(assets({ pages: [page], missing: { messenger: [], instagram: ['instagram_basic'] } })).reconnect).toBe(true);
        // Un hub anterior no manda `problems` ni `missing`.
        expect(metaHints({ ad_accounts: [], datasets: [], pages: [] }).missing).toEqual({ messenger: [], instagram: [] });
    });

    const renderDialog = (admin = false) => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const who = admin ? ({ ...(me as object), user: { ...(me as { user: object }).user, is_platform_admin: true } } as never) : me;
        return render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me: who }}>
                    <AssetsDialog connection={connection} onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
    };

    it('muestra las páginas aunque Meta niegue los anuncios', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            assets({ problems: [{ part: 'ads', message: '(#200) Requires ads_read' }], pages: [{ id: '5555555', name: 'Pinturas La 14', instagram: { id: '1784', username: 'pinturasla14' } }] }),
        );
        renderDialog();
        expect(await screen.findByText('Pinturas La 14')).toBeTruthy();
        expect(screen.getByText(texts.connections.pick.meta.adsProblem)).toBeTruthy();
        expect(screen.getByText(t('connections.pick.meta.adsAccess', { message: '(#200) Requires ads_read' }))).toBeTruthy();
        expect(screen.getByRole('button', { name: texts.connections.pick.meta.useMessenger })).toBeTruthy();
        expect(screen.queryByRole('button', { name: texts.connections.pick.meta.reconnect })).toBeNull();
    });

    it('sin páginas dice lo que respondió Meta, qué permisos faltan y deja volver a conectar', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            assets({
                problems: [{ part: 'pages', message: '(#100) Missing permissions' }],
                missing: { messenger: ['pages_manage_metadata', 'pages_messaging'], instagram: ['instagram_basic'] },
            }),
        );
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: '#volver' });
        renderDialog();
        expect(await screen.findByText(texts.connections.pick.meta.pagesProblem)).toBeTruthy();
        expect(screen.getByText('(#100) Missing permissions')).toBeTruthy();
        expect(screen.getByText(t('connections.pick.meta.missingMessenger', { scopes: 'pages_manage_metadata, pages_messaging' }))).toBeTruthy();
        const reconnect = screen.getAllByRole('button', { name: texts.connections.pick.meta.reconnect });
        expect(reconnect).toHaveLength(1);
        reconnect[0]?.click();
        await vi.waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/meta/start', { return: 'conexiones' }));
    });

    it('sin el permiso de anuncios (0.59.2) lo dice en una frase, deja volver a conectar y no muestra listas vacías', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            assets({
                problems: [{ part: 'ads', code: 'ads_scope', message: 'La conexión no trae el permiso de anuncios.' }],
                pages: [{ id: '5555555', name: 'Imagina La WEB', instagram: null }],
            }),
        );
        renderDialog();
        expect(await screen.findByText(texts.connections.pick.meta.adsOff)).toBeTruthy();
        expect(screen.getByText(texts.connections.pick.meta.adsScope)).toBeTruthy();
        expect(screen.queryByText(texts.connections.pick.meta.adsScopeAdmin)).toBeNull();
        expect(screen.queryByLabelText(texts.connections.pick.meta.dataset)).toBeNull();
        expect(screen.queryByText(texts.connections.pick.meta.noDatasets)).toBeNull();
        expect(screen.getByRole('button', { name: texts.connections.pick.meta.reconnect })).toBeTruthy();
        // Messenger e Instagram van primero y avisan si la página no tiene Instagram vinculado.
        const headings = screen.getAllByRole('heading', { level: 3 }).map((h) => h.textContent);
        expect(headings).toEqual([texts.connections.pick.meta.pages, texts.connections.pick.meta.ads]);
        expect(screen.getByText(texts.connections.pick.meta.noInstagram)).toBeTruthy();
    });

    it('a quien administra la plataforma le dice qué cambiar en la app de Meta', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(assets({ problems: [{ part: 'ads', code: 'ads_scope', message: 'x' }] }));
        renderDialog(true);
        expect(await screen.findByText(texts.connections.pick.meta.adsScopeAdmin)).toBeTruthy();
    });
});
