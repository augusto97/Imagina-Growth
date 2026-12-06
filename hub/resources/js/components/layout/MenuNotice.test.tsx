import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';
import { MenuNotice } from './MenuNotice';

/*
 * El aviso de que el menú cambió (0.20.0): sale solo si el hub dice `menu_notice` (quien usaba la app antes de la
 * 0.15.0 y no lo ha cerrado), explica dónde quedó cada cosa y se cierra para siempre con una llamada al hub.
 */

function me(menuNotice?: boolean): Me {
    return {
        user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafedeleje.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false, menu_notice: menuNotice },
        workspaces: [],
        require_two_factor: false,
    };
}

let calls: { url: string; method: string }[] = [];

beforeEach(() => {
    calls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            calls.push({ url, method: init?.method ?? 'GET' });
            if (url.includes('csrf-cookie')) return Promise.resolve(new Response(null, { status: 204 }));
            return Promise.resolve(new Response(JSON.stringify({ menu_notice: false }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function renderNotice(data: Me) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, data);
    render(
        <QueryClientProvider client={client}>
            <MenuNotice />
        </QueryClientProvider>,
    );
    return client;
}

describe('MenuNotice', () => {
    it('a quien usaba el menú de antes le dice qué cambió y se cierra para siempre', async () => {
        const user = userEvent.setup();
        const client = renderNotice(me(true));

        expect(screen.getByRole('region', { name: 'El menú cambió' })).toBeTruthy();
        expect(screen.queryByText(/Conversaciones va primero/)).toBeNull();

        const more = screen.getByRole('button', { name: 'Ver qué cambió' });
        expect(more.getAttribute('aria-expanded')).toBe('false');
        await user.click(more);
        expect(screen.getByRole('button', { name: 'Ocultar' }).getAttribute('aria-expanded')).toBe('true');
        expect(screen.getAllByRole('listitem')).toHaveLength(4);

        await user.click(screen.getByRole('button', { name: 'Entendido' }));
        expect(screen.queryByRole('region', { name: 'El menú cambió' })).toBeNull();
        expect(client.getQueryData<Me>(keys.me)?.user.menu_notice).toBe(false);
        await waitFor(() => expect(calls.some((c) => c.url.endsWith('/api/me/menu-notice') && c.method === 'POST')).toBe(true));
    });

    it('la X también lo cierra', async () => {
        const user = userEvent.setup();
        renderNotice(me(true));
        await user.click(screen.getByRole('button', { name: 'Cerrar el aviso' }));
        expect(screen.queryByRole('region', { name: 'El menú cambió' })).toBeNull();
        await waitFor(() => expect(calls.some((c) => c.url.endsWith('/api/me/menu-notice'))).toBe(true));
    });

    it('a quien llegó con el menú nuevo o ya lo cerró no le sale', () => {
        renderNotice(me(false));
        expect(screen.queryByRole('region', { name: 'El menú cambió' })).toBeNull();
        cleanup();
        renderNotice(me());
        expect(screen.queryByRole('region', { name: 'El menú cambió' })).toBeNull();
        expect(calls).toHaveLength(0);
    });
});
