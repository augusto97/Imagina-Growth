import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { QuoteBar, useComposerQuote } from './Bubble';
import { ChatMessages } from './ChatMessages';
import { REPLY_COMMIT_PX, replyOffset } from './gestures';
import { arrivedAfter, chatDay } from './lib';
import type { ChatMessage, ConversationDetail } from './types';

/* La historia del chat (0.84.0): leer lo de arriba no se interrumpe cuando llega algo, un lector de pantalla sabe quién
 * habla, y lo que se puede hacer con un mensaje está en un solo menú (también con el dedo). */

const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'useInbox'], capabilities: { store: false, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const START = new Date('2026-12-21T15:00:00Z').getTime();
let minute = 0;
function message(over: Partial<ChatMessage>): ChatMessage {
    minute += 1;
    return {
        id: `msg_${minute}`, direction: 'in', kind: 'service', source: 'inbound', type: 'text', text: 'Hola', edited: false, template: null, status: 'received', author: null,
        attachments: [], failed_reason: null, media_url: null, at: new Date(START + minute * 60_000).toISOString(), delivered_at: null, read_at: null, ...over,
    };
}

const chat = (messages: ChatMessage[]): ConversationDetail =>
    ({
        id: 'cnv_1', contact: { id: 'ct_1', name: 'Ana Ríos', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'auto',
        ai_hold: null, unread_count: 0, last_message_at: null, window_open: true, has_more: false, notes: [], events: [], messages,
    }) as unknown as ConversationDetail;

const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
function wrap(node: ReactNode) {
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function Editor() {
    const quote = useComposerQuote('cnv_1');
    return quote.quote ? <QuoteBar quote={quote.quote} replies onCancel={quote.clear} /> : <p>sin cita</p>;
}

/** Dónde va la barra de desplazamiento (jsdom no mide nada): `left` es lo que falta para el final. */
function scrollTo(left: number): void {
    const log = screen.getByRole('log');
    Object.defineProperties(log, {
        scrollHeight: { configurable: true, value: 2000 },
        clientHeight: { configurable: true, value: 500 },
        scrollTop: { configurable: true, writable: true, value: 1500 - left },
    });
    fireEvent.scroll(log);
}

const rowOf = (id: string): HTMLElement => {
    const row = document.querySelector<HTMLElement>(`[data-message="${id}"]`);
    if (row === null) throw new Error(`No está el mensaje ${id}`);
    return row;
};

const toEnd = vi.fn();

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    minute = 0;
    toEnd.mockReset();
    Element.prototype.scrollIntoView = toEnd;
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve({ data: [] }));
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('leer lo de arriba', () => {
    it('no salta al final cuando llega algo: dice cuántos mensajes nuevos hay y lleva a ellos', async () => {
        const user = userEvent.setup();
        const first = [message({ text: 'Uno' }), message({ text: 'Dos' })];
        const { rerender } = render(wrap(<ChatMessages c={chat(first)} />));
        expect(toEnd).toHaveBeenCalledTimes(1);

        scrollTo(900);
        const more = [...first, message({ text: 'Tres' })];
        rerender(wrap(<ChatMessages c={chat(more)} />));
        expect(toEnd).toHaveBeenCalledTimes(1);
        expect(screen.getByRole('button', { name: '1 mensaje nuevo' })).toBeTruthy();

        rerender(wrap(<ChatMessages c={chat([...more, message({ text: 'Cuatro' })])} />));
        await user.click(screen.getByRole('button', { name: '2 mensajes nuevos' }));
        expect(toEnd).toHaveBeenCalledTimes(2);
        expect(screen.queryByRole('button', { name: /mensajes? nuevos?/ })).toBeNull();
    });

    it('sin nada nuevo ofrece volver al final, y al llegar abajo el botón se quita', () => {
        render(wrap(<ChatMessages c={chat([message({})])} />));
        expect(screen.queryByRole('button', { name: 'Ir al final del chat' })).toBeNull();
        scrollTo(900);
        expect(screen.getByRole('button', { name: 'Ir al final del chat' })).toBeTruthy();
        scrollTo(0);
        expect(screen.queryByRole('button', { name: 'Ir al final del chat' })).toBeNull();
    });

    it('baja cuando la persona estaba al final o cuando el mensaje es suyo', () => {
        const first = [message({ text: 'Uno' })];
        const { rerender } = render(wrap(<ChatMessages c={chat(first)} />));
        scrollTo(10);
        const more = [...first, message({ text: 'Dos' })];
        rerender(wrap(<ChatMessages c={chat(more)} />));
        expect(toEnd).toHaveBeenCalledTimes(2);

        scrollTo(900);
        rerender(wrap(<ChatMessages c={chat([...more, message({ id: 'tmp_1', direction: 'out', status: 'sending', text: 'Ya te cuento' })])} />));
        expect(toEnd).toHaveBeenCalledTimes(3);
        expect(screen.queryByRole('button', { name: /mensajes? nuevos?/ })).toBeNull();
    });

    it('cuenta solo lo que escribió el cliente después de lo último visto', () => {
        const seen = message({});
        const after = [message({}), message({ direction: 'out' }), message({}), message({ at: null })];
        expect(arrivedAfter([seen, ...after], seen.at ?? '')).toBe(2);
        expect(arrivedAfter([seen, ...after], '')).toBe(0);
    });
});

describe('quién habla', () => {
    it('cada mensaje empieza con quién lo dijo, a la vista o para el lector de pantalla', () => {
        render(
            wrap(
                <ChatMessages
                    c={chat([
                        message({ id: 'msg_a', text: '¿Atienden hoy?' }),
                        message({ id: 'msg_b', direction: 'out', status: 'read', text: 'Sí', author: { kind: 'user', name: 'Laura' } }),
                        message({ id: 'msg_c', direction: 'out', status: 'read', text: 'Hasta las 6', author: { kind: 'user', name: 'Laura' } }),
                        message({ id: 'msg_d', direction: 'out', status: 'read', text: 'Te espero', author: { kind: 'ai', name: 'Agente con IA' } }),
                    ])}
                />,
            ),
        );
        const said = (id: string) => document.getElementById(`msg-${id}`)?.textContent ?? '';
        expect(said('msg_a').startsWith('Ana Ríos: ¿Atienden hoy?')).toBe(true);
        expect(said('msg_b').startsWith('Laura')).toBe(true);
        // El segundo de una tanda no repite el nombre a la vista, pero un lector de pantalla sí lo oye.
        expect(said('msg_c').startsWith('Laura: Hasta las 6')).toBe(true);
        expect(document.getElementById('msg-msg_c')?.querySelector('.igr\\:sr-only')?.textContent).toBe('Laura: ');
        expect(said('msg_d').startsWith('Agente con IA')).toBe(true);
    });

    it('los botones de un mensaje dicen de cuál son', () => {
        render(wrap(<ChatMessages c={chat([message({ id: 'msg_a', text: '¿Atienden hoy?' })])} onSuggest={() => undefined} />));
        for (const name of ['Responder a este mensaje', 'Sugerir respuesta a este mensaje', 'Más opciones del mensaje']) {
            expect(screen.getByRole('button', { name }).getAttribute('aria-describedby')).toBe('msg-msg_a');
        }
    });
});

describe('las opciones de un mensaje', () => {
    it('responde, copia y pide una sugerencia', async () => {
        const user = userEvent.setup();
        const copied = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: copied } });
        const suggest = vi.fn();
        render(
            wrap(
                <>
                    <ChatMessages c={chat([message({ id: 'msg_a', text: '¿Atienden hoy?' })])} onSuggest={suggest} />
                    <Editor />
                </>,
            ),
        );
        const menu = () => screen.getByRole('button', { name: 'Más opciones del mensaje' });

        await user.click(menu());
        await user.click(await screen.findByRole('menuitem', { name: 'Copiar texto' }));
        expect(copied).toHaveBeenCalledWith('¿Atienden hoy?');

        await user.click(menu());
        await user.click(await screen.findByRole('menuitem', { name: 'Sugerir respuesta' }));
        expect(suggest).toHaveBeenCalledWith('msg_a');

        await user.click(menu());
        await user.click(await screen.findByRole('menuitem', { name: 'Responder' }));
        expect(await screen.findByRole('button', { name: 'Quitar la cita' })).toBeTruthy();
    });

    it('una respuesta de la IA trae en qué se basó y «Corregir», en su burbuja y en el menú; las demás no', async () => {
        const user = userEvent.setup();
        const ai = { direction: 'out', status: 'read', author: { kind: 'ai', name: 'Agente con IA' } } as const;
        render(
            wrap(
                <ChatMessages
                    c={chat([
                        message({ id: 'msg_a', ...ai, text: 'Hola, Ana', ai_turn: 'agt_1' }),
                        message({ id: 'msg_b', ...ai, text: 'Sí, a Cali.', ai_turn: 'agt_2', ai_fix: 'applied' }),
                        message({ id: 'msg_c', ...ai, text: 'Un año.', ai_turn: 'agt_3', ai_fix: 'sent' }),
                        message({ id: 'msg_d', direction: 'out', status: 'read', text: 'Ya te ayudo', author: { kind: 'user', name: 'Luis' } }),
                    ])}
                />,
            ),
        );
        const names = (id: string) => within(rowOf(id)).getAllByRole('button').map((b) => b.textContent).filter((text) => text !== '');
        expect(names('msg_a')).toEqual(['En qué se basó', 'Corregir']);
        // Ya corregida lo dice, y al tocarlo se ve cómo quedó.
        expect(names('msg_b')).toEqual(['En qué se basó', 'Corregida']);
        expect(names('msg_c')).toEqual(['En qué se basó', 'En revisión']);
        expect(names('msg_d')).toEqual([]);
        await user.click(within(rowOf('msg_a')).getByRole('button', { name: 'Más opciones del mensaje' }));
        expect(await screen.findByRole('menuitem', { name: 'Ver en qué se basó' })).toBeTruthy();
        expect(screen.getByRole('menuitem', { name: 'Corregir esta respuesta' })).toBeTruthy();
    });
});

describe('con el dedo', () => {
    const touch = { pointerType: 'touch', pointerId: 1 };

    it('mantener presionado abre las opciones; moverse las cancela', () => {
        vi.useFakeTimers();
        render(wrap(<ChatMessages c={chat([message({ id: 'msg_a' })])} />));
        const bubble = rowOf('msg_a');

        fireEvent.pointerDown(bubble, { ...touch, clientX: 50, clientY: 50 });
        fireEvent.pointerMove(bubble, { ...touch, clientX: 50, clientY: 90 });
        act(() => void vi.advanceTimersByTime(900));
        expect(screen.queryByRole('menu')).toBeNull();

        fireEvent.pointerDown(bubble, { ...touch, clientX: 50, clientY: 50 });
        act(() => void vi.advanceTimersByTime(900));
        expect(within(screen.getByRole('menu')).getByRole('menuitem', { name: 'Responder' })).toBeTruthy();
    });

    it('deslizar a la derecha lo cita; quedarse corto, no', () => {
        render(
            wrap(
                <>
                    <ChatMessages c={chat([message({ id: 'msg_a', text: 'Quiero la azul' })])} />
                    <Editor />
                </>,
            ),
        );
        const bubble = rowOf('msg_a');
        const swipe = (dx: number) => {
            fireEvent.pointerDown(bubble, { ...touch, clientX: 50, clientY: 50 });
            fireEvent.pointerMove(bubble, { ...touch, clientX: 50 + dx / 2, clientY: 52 });
            fireEvent.pointerMove(bubble, { ...touch, clientX: 50 + dx, clientY: 53 });
            fireEvent.pointerUp(bubble, { ...touch, clientX: 50 + dx, clientY: 53 });
        };
        swipe(REPLY_COMMIT_PX - 10);
        expect(screen.getByText('sin cita')).toBeTruthy();
        swipe(REPLY_COMMIT_PX + 20);
        expect(screen.getByRole('button', { name: 'Quitar la cita' })).toBeTruthy();
        // Al soltar, la burbuja vuelve a su sitio.
        expect(bubble.style.getPropertyValue('--igr-pull')).toBe('0px');
    });

    it('el mensaje sigue al dedo solo a la derecha y con resistencia pasado el umbral', () => {
        expect(replyOffset(-30)).toBe(0);
        expect(replyOffset(30)).toBe(30);
        expect(replyOffset(REPLY_COMMIT_PX + 40)).toBe(REPLY_COMMIT_PX + 10);
        expect(replyOffset(2000)).toBeCloseTo(REPLY_COMMIT_PX * 1.4);
    });
});

describe('el día de cada tramo', () => {
    it('dice hoy, ayer, el día de la semana o la fecha, en la hora del negocio', () => {
        const now = new Date('2026-12-23T18:00:00Z');
        const day = (iso: string) => chatDay(iso, 'es-CO', 'America/Bogota', now, i18n.t);
        expect(day('2026-12-23T14:00:00Z')).toBe('Hoy');
        // Las 2 a. m. en UTC todavía es la noche anterior en Bogotá.
        expect(day('2026-12-23T02:00:00Z')).toBe('Ayer');
        expect(day('2026-12-21T15:00:00Z')).toBe('lunes');
        expect(day('2026-11-02T15:00:00Z')).toBe('2 de noviembre');
        expect(day('2025-11-02T15:00:00Z')).toBe('2 de noviembre de 2025');
        expect(chatDay(null, 'es-CO', 'America/Bogota', now, i18n.t)).toBe('');
    });
});
