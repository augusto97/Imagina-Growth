import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { GUIDE_LINKS } from '@/features/guides/model';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import texts from '@/locales/es-CO/connections.json';
import guides from '@/locales/es-CO/guides.json';
import { ConnectFailure } from './ConnectFailure';
import { ConnectionsPage } from './ConnectionsPage';
import { failureFor, guideMode } from './hub';
import { failureHelp, PROVIDER_REASONS } from './returnReason';

/* Una conexión que no se pudo hacer (0.81.0): qué falta, quién lo arregla y dónde, sin que el aviso se vaya. */

const { failure } = texts.connections;
const actions = texts.connections.actions;
const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', business_type: 'store', abilities: ['manageWorkspace', 'viewWorkspace'], settings: {} } as unknown as Workspace;
const who = (admin: boolean) => ({ user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO', is_platform_admin: admin }, workspaces: [workspace], require_two_factor: false }) as never;

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const wrap = (ui: React.ReactElement, { admin = false, path = '/w/ws_1/conexiones' } = {}) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: who(admin) }}>
                    <MemoryRouter initialEntries={[path]}>{ui}</MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );

describe('quién lo arregla y dónde', () => {
    it('separa lo de la persona, lo de su empresa, lo de la plataforma y lo del espacio de trabajo', () => {
        expect(failureHelp('google', 'scopes', 'ads_scopes')).toMatchObject({ who: 'you', problems: ['ads_scopes', 'scopes'] });
        expect(failureHelp('google', 'exchange', 'no_refresh_token')).toMatchObject({ who: 'you', links: ['googleLinkedApps'] });
        expect(failureHelp('microsoft', 'exchange', 'no_refresh_token').links).toEqual(['microsoftApps', 'microsoftConsent']);
        expect(failureHelp('google', 'provider', 'admin_policy_enforced')).toMatchObject({ who: 'company', links: ['googleAdmin'] });
        expect(failureHelp('google', 'exchange', 'redirect_uri_mismatch')).toMatchObject({ who: 'platform', links: ['googleClients'] });
        expect(failureHelp('google', 'provider', 'org_internal').links).toEqual(['googleAudience']);
        expect(failureHelp('tiktok', 'not_configured', null)).toMatchObject({ who: 'platform', links: ['tiktokPortal'] });
        expect(failureHelp('meta', 'forbidden', null)).toMatchObject({ who: 'workspace', links: [] });
        expect(failureHelp('meta', 'scopes', null).links).toEqual(['metaIntegrations']);
        // Un código que no es de los nuestros no entra.
        expect(failureHelp('google', 'provider', '<b>x</b>').problems).toEqual(['provider']);
        // Google Sheets usa la misma app de Google que los anuncios (0.90.0): se arregla en los mismos lugares.
        expect(failureHelp('sheets', 'scopes', 'sheets_scopes')).toMatchObject({ who: 'you', problems: ['sheets_scopes', 'scopes'] });
        expect(failureHelp('sheets', 'not_configured', null)).toMatchObject({ who: 'platform', links: ['googleClients'] });
        expect(failureHelp('sheets', 'provider', 'org_internal').links).toEqual(['googleAudience']);
    });

    it('cada motivo propio de una empresa tiene su texto', () => {
        const by = texts.connections.reasonBy as Record<string, Record<string, string>>;
        for (const [provider, reasons] of Object.entries(PROVIDER_REASONS)) for (const reason of reasons) expect(by[provider]?.[reason], `${provider}.${reason}`).toBeTruthy();
    });

    it('lo que no se conectó sale en su tarjeta; lo de Meta también en Messenger e Instagram', () => {
        const params = new URLSearchParams('fallo=meta&motivo=scopes');
        for (const card of ['meta', 'messenger', 'instagram'] as const) expect(failureFor(card, params)).toEqual({ provider: 'meta', motivo: 'scopes', detalle: null });
        expect(failureFor('google', params)).toBeNull();
        expect(failureFor(null, params)).toBeNull();
        expect(failureFor('google', new URLSearchParams())).toBeNull();
    });

    it('la guía sale con lo que suele fallar, con los pasos o plegada', () => {
        expect(guideMode({ tone: 'on', label: 'connected' }, true)).toBe('failing');
        expect(guideMode({ tone: 'attention', label: 'problem' }, false)).toBe('failing');
        expect(guideMode({ tone: 'attention', label: 'reconnect' }, false)).toBe('failing');
        expect(guideMode({ tone: 'attention', label: 'pickAccounts' }, false)).toBe('open');
        expect(guideMode({ tone: 'off', label: 'notConnected' }, false)).toBe('open');
        expect(guideMode({ tone: 'on', label: 'connected' }, false)).toBe('closed');
        expect(guideMode(undefined, false)).toBe('closed');
    });
});

describe('ConnectFailure', () => {
    const show = (f: { provider: string; motivo: string | null; detalle: string | null }, admin = false, onRetry = vi.fn()) => {
        wrap(<ConnectFailure failure={f} name="Google" onRetry={onRetry} onDismiss={vi.fn()} />, { admin });
        return onRetry;
    };

    it('si lo arregla la persona: el permiso que faltó por su nombre y «Volver a conectar»', () => {
        const retry = show({ provider: 'google', motivo: 'scopes', detalle: 'ads_scopes' });
        expect(screen.getByText(texts.connections.detail.ads_scopes, { exact: false })).toBeInTheDocument();
        expect(screen.getByText(failure.who.you)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: actions.reconnect }));
        expect(retry).toHaveBeenCalled();
    });

    it('si es de la plataforma: el cliente copia el mensaje y no ve la consola; quien la administra va a sus ajustes', () => {
        show({ provider: 'google', motivo: 'exchange', detalle: 'redirect_uri_mismatch' });
        expect(screen.getByText(failure.who.platform)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: failure.copy })).toBeInTheDocument();
        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.queryByRole('button', { name: actions.reconnect })).toBeNull();
        cleanup();
        show({ provider: 'google', motivo: 'exchange', detalle: 'redirect_uri_mismatch' }, true);
        expect(screen.getByRole('link', { name: 'Abrir los ajustes de Google' })).toHaveAttribute('href', '/w/ws_1/plataforma?pestana=ajustes&seccion=google');
        expect(screen.getAllByRole('link').map((a) => a.getAttribute('href'))).toContain(GUIDE_LINKS.googleClients);
        expect(screen.queryByRole('button', { name: failure.copy })).toBeNull();
    });

    it('Google Sheets (0.90.0): el permiso que faltó por su nombre, y los ajustes de Google para quien administra la plataforma', () => {
        const retry = show({ provider: 'sheets', motivo: 'scopes', detalle: 'sheets_scopes' });
        expect(screen.getByText(texts.connections.detail.sheets_scopes, { exact: false })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: actions.reconnect }));
        expect(retry).toHaveBeenCalled();
        cleanup();
        show({ provider: 'sheets', motivo: 'not_configured', detalle: null }, true);
        expect(screen.getByText(texts.connections.reasonBy.google.not_configured, { exact: false })).toBeInTheDocument();
        expect(screen.getAllByRole('link').map((a) => a.getAttribute('href'))).toContain('/w/ws_1/plataforma?pestana=ajustes&seccion=google');
    });

    it('si es de su empresa: el mensaje para quien administra su Google Workspace', () => {
        show({ provider: 'google', motivo: 'provider', detalle: 'admin_policy_enforced' });
        expect(screen.getByText(failure.who.company)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: failure.copy })).toBeInTheDocument();
        expect(screen.getByRole('link')).toHaveAttribute('href', GUIDE_LINKS.googleAdmin);
    });
});

function Where() {
    const { search } = useLocation();
    return <p data-testid="url">{search}</p>;
}

describe('Conexiones, al volver de la empresa', () => {
    const open = (search: string) => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            path.endsWith('/connections')
                ? Promise.resolve({ providers: [{ key: 'google', configured: true, connections: [] }], calendar_connections: 0 })
                : path.endsWith('/channels')
                  ? Promise.resolve({ data: [], meta: {} })
                  : path.endsWith('/measurement/destinations')
                    ? Promise.resolve({ destinations: [], events: [] })
                    : Promise.reject(new Error(path)),
        );
        return wrap(
            <>
                <ConnectionsPage />
                <Where />
            </>,
            { path: `/w/ws_1/conexiones${search}` },
        );
    };

    it('el error se queda en la hoja con la guía abierta; «Ver cómo se arregla» marca el problema y se puede cerrar', async () => {
        open('?conexion=google&estado=error&motivo=scopes&detalle=ads_scopes');
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByText('No se pudo conectar Google')).toBeInTheDocument();
        await waitFor(() => expect(screen.getByTestId('url')).toHaveTextContent('fallo=google'));
        expect(screen.getByTestId('url')).not.toHaveTextContent('estado=');
        expect(sheet.querySelector('details')).toHaveAttribute('open');
        fireEvent.click(within(sheet).getByRole('button', { name: guides.guides.ui.howToFix }));
        expect(sheet.querySelector('[data-focused]')).toHaveTextContent('Dice que no diste un permiso');

        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: '#google' });
        fireEvent.click(within(sheet).getByRole('button', { name: actions.reconnect }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/google/start', { return: 'conexiones' }));

        // La hoja también tiene su «Cerrar»: el del aviso va con su título.
        const notice = within(sheet).getByRole('alert');
        fireEvent.click(within(notice).getByRole('button', { name: 'Cerrar' }));
        await waitFor(() => expect(within(sheet).queryByText('No se pudo conectar Google')).toBeNull());
        expect(screen.getByTestId('url')).not.toHaveTextContent('motivo');
    });

    it('«Ver cómo se arregla» desde otra pantalla (`?ayuda=`) abre la guía en el problema; sin problema, la lista', async () => {
        open('?tarjeta=google&ayuda=audiences');
        const sheet = await screen.findByRole('dialog');
        await waitFor(() => expect(sheet.querySelector('[data-focused]')).toHaveTextContent('Las audiencias no se llenan'));
        expect(sheet.querySelector('details')).toHaveAttribute('open');
        cleanup();
        open('?tarjeta=google&ayuda=');
        const other = await screen.findByRole('dialog');
        expect(other.querySelector('details')).toHaveAttribute('open');
        expect(other.querySelector('[data-focused]')).toBeNull();
    });

    it('un enlace vencido, sin saber de cuál empresa era, dice qué hacer', async () => {
        open('?conexion=invalida');
        expect(await screen.findByText(failure.invalidTitle)).toBeInTheDocument();
        expect(screen.getByText(failure.invalid)).toBeInTheDocument();
    });
});
