import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { PrivacyTab } from './PrivacyTab';

/* Por qué ya no se le escribe a una persona (0.80.0). */

const workspace = { id: 'ws_1', name: 'Ferretería El Tornillo', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['viewWorkspace'] } as unknown as Workspace;

function mount(blocked: unknown) {
    vi.spyOn(api, 'get').mockResolvedValue({ consents: [], evidence: [], requests: [], blocked });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <PrivacyTab contactId="ct_1" onExport={() => undefined} onDelete={() => undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

it('dice por qué canal ya no se le escribe, desde cuándo y lo que respondió el proveedor', async () => {
    mount([{ channel: 'email', reason: 'bounce', since: '2026-12-20T15:00:00Z', detail: 'Bounced Address' }]);
    expect(await screen.findByText('No le escribimos por correo', { exact: false })).toBeTruthy();
    expect(screen.getByText(/tu proveedor de correo la bloqueó/)).toBeTruthy();
    expect(screen.getByText('Lo que respondió el proveedor: Bounced Address')).toBeTruthy();
});

it('sin bloqueos, o con un hub anterior, no muestra nada', async () => {
    mount(undefined);
    expect(await screen.findByText(i18n.t('contacts.privacy.consents'))).toBeTruthy();
    expect(screen.queryByText(/No le escribimos por/)).toBeNull();
});
