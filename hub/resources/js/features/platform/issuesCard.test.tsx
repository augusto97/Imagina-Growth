import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import type { PlatformIssue } from './doctor-api';
import { IssuesCard } from './IssuesCard';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO' }, me: { user: {} } }) }));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const issue = (over: Partial<PlatformIssue>): PlatformIssue => ({ key: Math.random().toString(), kind: 'channel', title: 'WhatsApp no está enviando', detail: 'La cuenta no tiene saldo o método de pago.', workspace: { id: 'ws_2', name: 'Pinturas La 14', account: 'acc_2' }, since: '2026-12-20T10:00:00Z', link: null, ...over });
const show = (issues: PlatformIssue[]) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <IssuesCard issues={issues} />
            </MemoryRouter>
        </QueryClientProvider>,
    );

describe('«Por resolver» en Plataforma → Instalación', () => {
    it('sin nada que resolver no aparece', () => {
        expect(show([]).container).toBeEmptyDOMElement();
    });

    it('dice qué falla y en qué negocio, y abre la ficha del cliente para ayudarlo', async () => {
        const get = vi.spyOn(api, 'get').mockReturnValue(new Promise(() => undefined));
        show([issue({}), issue({ kind: 'server', title: 'Las colas se detuvieron', workspace: null, link: null })]);
        expect(screen.getByText('WhatsApp no está enviando')).toHaveTextContent('· Pinturas La 14');
        await userEvent.click(screen.getByRole('button', { name: 'Ver el cliente' }));
        expect(get.mock.calls[0]?.[0]).toContain('acc_2');
    });

    it('con muchas muestra las primeras y deja ver todas', async () => {
        show(Array.from({ length: 9 }, () => issue({})));
        expect(screen.getAllByText('WhatsApp no está enviando')).toHaveLength(6);
        await userEvent.click(screen.getByRole('button', { name: 'Ver los 9' }));
        expect(screen.getAllByText('WhatsApp no está enviando')).toHaveLength(9);
    });
});
