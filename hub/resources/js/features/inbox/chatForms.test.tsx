import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatFormDialog } from './ChatFormDialog';
import { type ChatFormOptions, chatFormBody, chatFormLine, firstUsable, usable } from './chatForms';
import { CAROUSEL_MAX, MAX_PHOTOS, pickMax, productsBody, togglePick } from './sellPhotos';

/* Formularios de WhatsApp y carrusel de productos en el chat (0.52.0). */

const workspace = { id: 'ws_1', name: 'Clínica Andina', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['useInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const options: ChatFormOptions = {
    blocked: null,
    kinds: [
        { kind: 'booking', reason: 'empty', sources: [] },
        {
            kind: 'quote',
            reason: null,
            sources: [
                { id: 'qc_1', name: 'Pintura de interiores' },
                { id: 'qc_2', name: 'Pintura de fachadas' },
            ],
        },
        { kind: 'qualify', reason: 'plan', sources: [] },
    ],
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function renderDialog(onOpenChange = vi.fn()) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <ChatFormDialog open onOpenChange={onOpenChange} conversationId="cnv_1" />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return onOpenChange;
}

describe('formularios de WhatsApp: lógica', () => {
    it('un tipo se puede mandar con plan y algo activo; el diálogo abre en el primero que se puede', () => {
        expect(usable(options.kinds[0])).toBe(false);
        expect(usable(options.kinds[1])).toBe(true);
        expect(usable(options.kinds[2])).toBe(false);
        expect(usable(undefined)).toBe(false);
        expect(firstUsable(options)).toBe('quote');
        expect(firstUsable(undefined)).toBe('booking');
        expect(firstUsable({ blocked: null, kinds: [{ kind: 'booking', reason: 'plan', sources: [] }] })).toBe('booking');
    });

    it('arma lo que se manda solo con una fuente elegida', () => {
        expect(chatFormBody('quote', ' qc_1 ', 'abc')).toEqual({ kind: 'quote', source_id: 'qc_1', client_id: 'abc' });
        expect(chatFormBody('booking', '  ', 'abc')).toBeNull();
    });

    it('dice en la historia quién lo mandó y en qué quedó la respuesta', () => {
        const actor = { kind: 'user', name: 'Laura' } as never;
        expect(chatFormLine({ actor, data: { kind: 'booking', status: 'sent', name: 'Valoración' } })).toEqual({
            key: 'inbox.timeline.chatForm.sent.booking',
            values: { name: 'Laura', form: 'Valoración' },
        });
        expect(chatFormLine({ actor, data: { kind: 'quote', status: 'deferred', name: 'Pintura' } })?.key).toBe('inbox.timeline.chatForm.deferred');
        expect(chatFormLine({ actor, data: { kind: 'quote', status: 'answered', outcome: 'quoted', name: 'Pintura' } })?.key).toBe(
            'inbox.timeline.chatForm.answered.quoted',
        );
        // Un resultado que la pantalla no conoce (error, source) dice que revise las respuestas.
        expect(chatFormLine({ actor, data: { kind: 'qualify', status: 'answered', outcome: 'error' } })?.key).toBe('inbox.timeline.chatForm.answered.other');
        expect(chatFormLine({ actor, data: { kind: 'otro', status: 'sent' } })).toBeNull();
        // Cada línea tiene su texto.
        for (const key of ['sent.booking', 'sent.quote', 'sent.qualify', 'deferred', 'answered.booking', 'answered.no_slot', 'answered.quoted', 'answered.qualified', 'answered.invalid', 'answered.no_lead', 'answered.other']) {
            expect(i18n.exists(`inbox.timeline.chatForm.${key}`)).toBe(true);
        }
    });
});

describe('carrusel de productos', () => {
    it('con carrusel (WhatsApp oficial) se eligen hasta 10; si no, hasta 3', () => {
        expect(pickMax({ carousel: true })).toBe(CAROUSEL_MAX);
        expect(pickMax({ carousel: false })).toBe(MAX_PHOTOS);
        expect(pickMax(null)).toBe(MAX_PHOTOS);
        let picked: string[] = [];
        for (const id of ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11']) picked = togglePick(picked, id, CAROUSEL_MAX);
        expect(picked).toHaveLength(10);
        expect(productsBody(picked, true, CAROUSEL_MAX)).toEqual({ type: 'products', product_ids: picked });
        expect(productsBody(picked, true)?.product_ids).toHaveLength(3);
    });
});

describe('el diálogo «Mandar un formulario»', () => {
    it('abre en lo que se puede mandar, explica lo que no y manda el cotizador elegido', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: options });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { status: 'queued', send_id: 'cfs_1', message_id: 'msg_1', until: null, reason: null } });
        const onOpenChange = renderDialog();

        const source = await screen.findByLabelText<HTMLSelectElement>('Cotizador');
        expect(screen.getByRole('radio', { name: 'Cotizar' }).getAttribute('aria-checked')).toBe('true');
        fireEvent.change(source, { target: { value: 'qc_2' } });

        fireEvent.click(screen.getByRole('radio', { name: 'Agendar' }));
        expect(screen.getByText('No tienes servicios activos en la agenda.')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Mandar formulario' }).hasAttribute('disabled')).toBe(true);
        fireEvent.click(screen.getByRole('radio', { name: 'Calificar' }));
        expect(screen.getByText('Tu plan no incluye la calificación de leads.')).toBeTruthy();

        fireEvent.click(screen.getByRole('radio', { name: 'Cotizar' }));
        expect(screen.getByLabelText<HTMLSelectElement>('Cotizador').value).toBe('qc_2');
        fireEvent.click(screen.getByRole('button', { name: 'Mandar formulario' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/conversations/cnv_1/forms');
        expect(post.mock.calls[0]?.[1]).toMatchObject({ kind: 'quote', source_id: 'qc_2' });
        expect((post.mock.calls[0]?.[1] as { client_id: string }).client_id).toMatch(/-quote-qc_2$/);
        await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
    });

    it('con la ventana cerrada lo dice y no deja mandar', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: { ...options, blocked: 'window' } });
        renderDialog();
        expect(await screen.findByText(/no ha escrito en las últimas 24 horas/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Mandar formulario' }).hasAttribute('disabled')).toBe(true);
    });
});
