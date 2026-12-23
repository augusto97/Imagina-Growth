import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatMessages } from './ChatMessages';
import type { ChatMessage, ConversationDetail } from './types';

/* «Guardar como pregunta de un producto» (0.56.0): el menú de un mensaje de texto del cliente en una tienda con reseñas
 * abre el diálogo con la pregunta y la respuesta que le siguió. Desde la 0.84.0 todos los mensajes tienen menú. */

/** El menú de un mensaje, por su ID. */
function menuOf(id: string): HTMLElement {
    const row = document.querySelector<HTMLElement>(`[data-message="${id}"]`);
    if (row === null) throw new Error(`No está el mensaje ${id}`);
    return within(row).getByRole('button', { name: 'Más opciones del mensaje' });
}

const store = {
    id: 'ws_1', name: 'Pinturas del Eje', slug: 'eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'agent', abilities: ['viewWorkspace', 'useInbox'], capabilities: { store: true, services: false }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [store], require_two_factor: false };

function message(over: Partial<ChatMessage>): ChatMessage {
    return {
        id: 'msg_1', direction: 'in', kind: 'service', source: 'inbound', type: 'text', text: 'Hola', edited: false, template: null, status: 'received', author: null,
        attachments: [], failed_reason: null, media_url: null, at: new Date().toISOString(), delivered_at: null, read_at: null, ...over,
    };
}

const chat = {
    id: 'cnv_1', contact: { id: 'cnt_1', name: 'Ana Ríos', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'auto',
    ai_hold: null, unread_count: 0, last_message_at: new Date().toISOString(), window_open: true, has_more: false, notes: [],
    messages: [
        message({ id: 'msg_1', text: '¿El vinilo sirve para exteriores?' }),
        message({ id: 'msg_2', direction: 'out', source: 'agent', status: 'read', text: 'Sí, resiste lluvia y sol.', author: { kind: 'user', name: 'Laura' } }),
    ],
} as unknown as ConversationDetail;

function wrap(node: ReactNode, workspace: Workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve({ data: [] }));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('guardar como pregunta de un producto', () => {
    it('abre el diálogo con el mensaje del cliente y la respuesta que le siguió', async () => {
        const user = userEvent.setup();
        render(wrap(<ChatMessages c={chat} />, store));
        // La respuesta del equipo no se guarda como pregunta.
        await user.click(menuOf('msg_2'));
        await screen.findByRole('menuitem', { name: 'Copiar texto' });
        expect(screen.queryByRole('menuitem', { name: 'Guardar como pregunta de un producto' })).toBeNull();
        await user.keyboard('{Escape}');
        await user.click(menuOf('msg_1'));
        await user.click(await screen.findByRole('menuitem', { name: 'Guardar como pregunta de un producto' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Pregunta').value).toBe('¿El vinilo sirve para exteriores?');
        expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Respuesta').value).toBe('Sí, resiste lluvia y sol.');
    });

    it('no aparece sin el módulo de reseñas ni en un negocio que no vende en línea', async () => {
        const user = userEvent.setup();
        for (const workspace of [{ ...store, modules: ['inbox'] } as unknown as Workspace, { ...store, capabilities: { store: false, services: true } }]) {
            render(wrap(<ChatMessages c={chat} />, workspace));
            await user.click(menuOf('msg_1'));
            await screen.findByRole('menuitem', { name: 'Copiar texto' });
            expect(screen.queryByRole('menuitem', { name: 'Guardar como pregunta de un producto' })).toBeNull();
            cleanup();
        }
    });
});
