import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { homeKeys, prefetchHome, useHome } from './api';

/* La precarga del menú no cuenta como visita (0.84.0, auditoría 84 R27): «Mientras no estabas» contaba desde el puntero. */

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function server() {
    const urls: string[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) => {
            urls.push(input instanceof Request ? input.url : String(input));
            return Promise.resolve(new Response(JSON.stringify({ greeting: { name: 'Ana' } }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
    return urls;
}

function Screen() {
    const home = useHome('ws_1');
    return <p>{home.data?.greeting.name ?? 'cargando'}</p>;
}

describe('la precarga del Inicio', () => {
    it('se pide sin marcar la visita y, al abrir la pantalla, se ve al momento y se pide de verdad', async () => {
        const urls = server();
        const client = new QueryClient();
        await prefetchHome(client, 'ws_1');
        expect(urls).toHaveLength(1);
        expect(urls[0]).toContain('/home?prefetch=1');

        render(
            <QueryClientProvider client={client}>
                <Screen />
            </QueryClientProvider>,
        );
        expect(screen.getByText('Ana')).toBeInTheDocument();
        await waitFor(() => expect(urls).toHaveLength(2));
        expect(urls[1]).not.toContain('prefetch');
    });

    it('con el Inicio recién pedido no repite nada', async () => {
        const urls = server();
        const client = new QueryClient();
        client.setQueryData(homeKeys.home('ws_1'), { greeting: { name: 'Ana' } });
        await prefetchHome(client, 'ws_1');
        expect(urls).toHaveLength(0);
        expect(client.getQueryState(homeKeys.home('ws_1'))?.isInvalidated).toBe(false);
    });
});
