import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { settingChangeText } from './changeText';
import { MailPart } from './Mail';
import { mailIsOn, mailPayload, normalizeMail, withAddress } from './mail';
import type { AgentMailbox, AgentSettings, MailRules } from './types';

/* La IA en el correo (0.96.0): nace sin contestar, va aparte de los chats y se prueba antes de guardar. */

const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['manageInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace], require_two_factor: false } as never;
const ventas: AgentMailbox = { id: 'cha_1', name: 'Ventas', address: 'ventas@tienda.co' };
const facturas: AgentMailbox = { id: 'cha_2', name: 'Facturas', address: 'facturas@tienda.co' };

function open(mail: unknown, mailboxes: AgentMailbox[] = [ventas], more: Partial<AgentSettings> = {}, aiAvailable = true) {
    const last: { mail: MailRules } = { mail: normalizeMail(mail) };
    function Harness() {
        const [s, setS] = useState({ enabled: true, default_mode: 'auto', mail, ...more } as unknown as AgentSettings);
        return (
            <MailPart
                s={s}
                mailboxes={mailboxes}
                aiAvailable={aiAvailable}
                set={(patch) => {
                    setS((v) => ({ ...v, ...patch }));
                    last.mail = normalizeMail(patch.mail);
                }}
            />
        );
    }
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <Harness />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return last;
}

beforeAll(async () => {
    await loadAllTexts();
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la lógica del correo', () => {
    it('sin nada guardado no contesta, y se guarda sin ejemplos a medias ni direcciones repetidas', () => {
        const empty = normalizeMail(undefined);
        expect(empty).toMatchObject({ mode: 'off', addresses: {}, length: 'short', emojis: 'none', examples: [] });
        expect(mailIsOn(empty)).toBe(false);
        expect(mailIsOn(withAddress(empty, 'cha_1', 'assist'))).toBe(true);
        // El hub manda la lista vacía como `[]`.
        expect(normalizeMail({ mode: 'auto', addresses: [] }).addresses).toEqual({});
        const saved = mailPayload({
            ...empty,
            mode: 'assist',
            addresses: { cha_1: 'assist', cha_2: 'off' },
            greeting: '  ',
            closing: ' Un saludo. ',
            examples: [
                { id: 'a', mail: '¿Precio?', reply: ' Hola: vale 10. ' },
                { id: 'b', mail: '¿Precio?', reply: ' ' },
            ],
        });
        expect(saved).toMatchObject({ mode: 'assist', addresses: { cha_2: 'off' }, greeting: null, closing: 'Un saludo.', examples: [{ id: 'a', mail: '¿Precio?', reply: 'Hola: vale 10.' }] });
    });

    it('«Ver cambios» lo dice con las palabras de la pantalla', () => {
        const text = settingChangeText(i18n.t, 'mail', { mode: 'assist', addresses: { cha_2: 'off' }, length: 'normal', closing: null }, ['mode', 'addresses', 'length', 'closing']);
        expect(text.split('\n')).toEqual(['Qué hace la IA con los correos: Que deje el borrador', 'En cada dirección: 1 dirección: No contesta', 'Largo: Normal', 'Despedida: Nada']);
    });
});

describe('la pantalla', () => {
    it('nace en «No contesta», sin más opciones, y con el borrador aparece cómo escribe', () => {
        const last = open(undefined);
        expect(screen.getByRole('radio', { name: /No contesta/ })).toBeChecked();
        expect(screen.queryByText('Cómo escribe los correos')).not.toBeInTheDocument();
        expect(screen.queryByText('En cada dirección')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('radio', { name: /Que deje el borrador/ }));
        expect(last.mail.mode).toBe('assist');
        expect(screen.getByRole('heading', { name: 'Cómo escribe los correos' })).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText(/Despedida/), { target: { value: 'Un abrazo.' } });
        expect(last.mail.closing).toBe('Un abrazo.');
    });

    it('con dos direcciones, cada una puede hacer algo distinto y «como las demás» lo quita', () => {
        const last = open({ mode: 'assist' }, [ventas, facturas]);
        fireEvent.change(screen.getByLabelText('facturas@tienda.co'), { target: { value: 'off' } });
        expect(last.mail.addresses).toEqual({ cha_2: 'off' });
        fireEvent.change(screen.getByLabelText('facturas@tienda.co'), { target: { value: '' } });
        expect(last.mail.addresses).toEqual({});
        // Si todas pasan a hacer lo mismo que ella, deja de ser distinta.
        fireEvent.change(screen.getByLabelText('facturas@tienda.co'), { target: { value: 'auto' } });
        fireEvent.click(screen.getByRole('radio', { name: /Que conteste/ }));
        expect(last.mail).toMatchObject({ mode: 'auto', addresses: {} });
    });

    it('sin una dirección que reciba o con el agente apagado, lo dice', () => {
        open({ mode: 'auto' }, [], { enabled: false });
        expect(screen.getByText(/Todavía no recibes correos aquí/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Recibir correos' })).toHaveAttribute('href', expect.stringContaining('/w/ws_1/conexiones'));
        expect(screen.getByText(/El agente está apagado/)).toBeInTheDocument();
    });

    it('«Pruébalo» manda lo que hay en la pantalla y muestra la carta con la firma', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'x', status: 'replied', reply: 'Hola, Carolina:\n\nAbrimos de 8 a 6.', handoff_reason: null, flagged: false, tool_calls: [], validation: {}, signature: 'Pinturas La 14' });
        open({ mode: 'assist', closing: 'Quedamos atentos.' });
        fireEvent.click(screen.getByRole('button', { name: 'Una pregunta' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ver qué responde' }));
        const letter = await screen.findByTestId('mail-letter');
        expect(within(letter).getByText('Pinturas La 14')).toBeInTheDocument();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/sandbox', expect.objectContaining({ situation: { channel: 'email' }, config: 'draft', mail: expect.objectContaining({ closing: 'Quedamos atentos.' }) as unknown }));
        expect(screen.queryByText('Cambiaste algo después de esta prueba.')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('radio', { name: 'Detallado' }));
        await waitFor(() => expect(screen.getByText('Cambiaste algo después de esta prueba.')).toBeInTheDocument());
    });

    it('si pasaría el correo al equipo, dice por qué', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ id: 'x', status: 'handoff', reply: null, handoff_reason: 'needs_person', flagged: false, tool_calls: [], validation: {} });
        open({ mode: 'auto' });
        fireEvent.click(screen.getByRole('button', { name: 'Pide datos suyos' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ver qué responde' }));
        expect(await screen.findByText('Se lo pasaría a tu equipo: necesita a una persona.')).toBeInTheDocument();
    });
});
