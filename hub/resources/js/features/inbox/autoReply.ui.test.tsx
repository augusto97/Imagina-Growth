import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AutoReplyCard } from './AutoReply';
import type { InboxSettings } from './types';

/* El recuadro «Respuesta automática cuando la IA no responde» de Ajustes de la bandeja (0.32.0, C10). */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['useInbox', 'manageInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const settings: InboxSettings = {
    auto_assign: true,
    rules: [],
    routing: { method: 'round_robin', max_open: null, sticky: false, reopen_offline: false },
    routing_limits: { rules: 30, label: 32, max_open: 200, sticky_days: 90 },
    accounts: [],
    push_public_key: null,
    auto_reply: {
        welcome: { enabled: true, text: null },
        away: { enabled: false, text: null },
        reply_minutes: 30,
        defaults: { welcome: '¡Hola! Gracias por escribirnos. Te respondemos en {{tiempo}}.', away: '¡Hola! En este momento estamos fuera de horario: te respondemos {{regreso}}.' },
        preview: { welcome: '¡Hola! Gracias por escribirnos. Te respondemos en unos 30 minutos.', away: '¡Hola! En este momento estamos fuera de horario: te respondemos mañana a las 8:00 a. m.' },
        back_words: 'mañana a las 8:00 a. m.',
        text_max: 600,
    },
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockResolvedValue(settings);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function renderCard() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <AutoReplyCard />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('respuesta automática en Ajustes de la bandeja', () => {
    it('muestra cómo le llega al cliente, prende la ausencia y guarda sin el texto de fábrica', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ auto_reply: settings.auto_reply });
        renderCard();
        expect(await screen.findByText('¡Hola! Gracias por escribirnos. Te respondemos en unos 30 minutos.')).toBeTruthy();
        // Sin cambios no hay nada que guardar (0.84.0).
        expect(screen.queryByRole('button', { name: 'Guardar la respuesta automática' })).toBeNull();

        fireEvent.click(screen.getByRole('switch', { name: /Ausencia fuera de horario/ }));
        expect(screen.getByText('¡Hola! En este momento estamos fuera de horario: te respondemos mañana a las 8:00 a. m.')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Tiempo de respuesta esperado'), { target: { value: '120' } });
        expect(screen.getByText('¡Hola! Gracias por escribirnos. Te respondemos en unas 2 horas.')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Guardar la respuesta automática' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/auto-reply');
        expect(put.mock.calls[0]?.[1]).toEqual({ welcome: { enabled: true, text: null }, away: { enabled: true, text: null }, reply_minutes: 120 });
    });

    it('avisa si la ausencia no dice cuándo vuelve el equipo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ ...settings, auto_reply: { ...settings.auto_reply, away: { enabled: true, text: 'Ya cerramos.' } } });
        renderCard();
        expect(await screen.findByText(/Agrega \{\{regreso\}\}/)).toBeTruthy();
    });
});
