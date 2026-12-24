import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { LibraryGallery } from './LibraryGallery';
import type { LibraryFlow, LibraryFlowPreview, LibraryNeed } from './types';

/*
 * Las de «Cuando algo no pasa» en la biblioteca (0.93.0): dicen lo que les falta para servir, muestran el mensaje que sale en el chat y siempre
 * quedan en borrador, porque al activarlas se decide si entran los que ya están así.
 */

const need = (ready: boolean, text = 'Un medio de pago conectado, para cobrar con enlaces.', action = 'Conectarlo', path = 'conexiones?tarjeta=cobros'): LibraryNeed => ({ text, ready, action, path });

const link: LibraryFlow = {
    key: 'payment_link_unpaid', number: 39, name: 'Enlace de pago sin pagar', description: 'Le recuerda el pago.', phase: 5, available: true, module: null,
    trigger: { type: 'watch', moment: 'payment_link_unpaid', for: { value: 1, unit: 'days' }, business_hours: false, settings: {} }, templates: [], missing_templates: [], created_flow_id: null,
    steps: 5, goal_event: 'payment_link.paid', goal: 'recover_sales', audience: 'both', verticals: null, rank: null, strategy: null, channels: ['whatsapp', 'email'], messages: 1, discount: null, needs: [need(false)],
};
const chat: LibraryFlow = {
    ...link, key: 'chat_unanswered', number: 43, name: 'Chat que nadie ha contestado', description: 'Se lo pasa a otra persona.', goal: 'attention', goal_event: null, channels: ['chat'],
    trigger: { type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' }, business_hours: true, settings: { channels: [], teams: [] } },
    needs: [need(true, 'Un canal conectado para chatear con tus clientes.', 'Conectar WhatsApp', 'conexiones?tarjeta=whatsapp'), need(false, 'Al menos dos personas que atiendan chats, para pasarlo de una a otra.', 'Invitar a alguien', 'equipo'), need(false, 'Tu horario de atención, para contar solo esas horas.', 'Ponerlo', 'ajustes#horario')],
};

const PREVIEW: Record<string, Partial<LibraryFlowPreview>> = {
    payment_link_unpaid: {
        goal: { event: 'payment_link.paid', filters: [] },
        graph: { nodes: [{ id: 'trigger', type: 'trigger', config: {} }, { id: 'wa', type: 'send_whatsapp', config: {} }], edges: [{ from: 'trigger', to: 'wa' }] },
        messages: [{ node_id: 'wa', channel: 'whatsapp', template_key: 'wa_payment_link_unpaid', name: 'Enlace de pago', kind: 'utility', subject: null, preheader: null, text: 'Hola Laura, te recordamos el pago.', buttons: ['Pagar ahora'], in_library: true, coupon: false }],
        needs_approval: true,
    },
    chat_unanswered: {
        goal: null,
        graph: {
            nodes: [{ id: 'trigger', type: 'trigger', config: {} }, { id: 'move', type: 'assign_agent', config: { mode: 'other' } }, { id: 'sorry', type: 'chat_reply', config: { text: 'Hola, perdona la demora.' } }],
            edges: [{ from: 'trigger', to: 'move' }, { from: 'move', to: 'sorry' }],
        },
        messages: [{ node_id: 'sorry', channel: 'chat', template_key: '', name: 'Respuesta en el chat', kind: 'service', subject: null, preheader: null, text: 'Laura, perdona la demora.', buttons: [], in_library: true, coupon: false }],
        needs_approval: false,
    },
};

function open(preview: string | null, { whatsapp = true, abilities = ['viewDashboards', 'manageMarketing'] } = {}) {
    const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', business_type: 'store', abilities } as unknown as Workspace;
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const key = /library\/(\w+)$/.exec(path)?.[1];
        const flow = [link, chat].find((f) => f.key === key);
        if (flow) {
            return Promise.resolve({
                key: flow.key, number: flow.number, name: flow.name, description: flow.description, module: null, trigger: flow.trigger, reentry_policy: { mode: 'always' }, discount: null, coupons_available: true,
                whatsapp_connected: whatsapp, needs: flow.needs, ...PREVIEW[flow.key],
            });
        }
        if (path.endsWith('/library')) return Promise.resolve({ data: [link, chat], meta: { whatsapp_connected: whatsapp, goals: ['recover_sales', 'attention'], vertical: null, business_type: 'store' } });
        return new Promise(() => undefined);
    });
    vi.spyOn(api, 'post').mockResolvedValue({ id: 'fl_1', name: link.name, status: 'draft', activated: false, existing: false, issues: {} });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <LibraryGallery preview={preview} onPreview={vi.fn()} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la galería', () => {
    it('dice en cada fila lo que le falta para servir, y no promete activarla de una vez', async () => {
        open(null);
        const row = await screen.findByRole('button', { name: /^Enlace de pago sin pagar/ });
        expect(row).toHaveAccessibleName('Enlace de pago sin pagar Ver');
        expect(within(row).getByText('Falta: un medio de pago conectado, para cobrar con enlaces.')).toBeInTheDocument();
        const other = screen.getByRole('button', { name: /^Chat que nadie ha contestado/ });
        expect(within(other).getByText('Faltan 2 cosas: ábrela para verlas.')).toBeInTheDocument();
        expect(within(other).getByRole('img', { name: 'Respuesta en el chat' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Atender a tiempo/ })).toBeInTheDocument();
    });
});

describe('antes de crearla', () => {
    it('dice cuándo termina y lo que necesita, con su enlace; solo se puede dejar en borrador', async () => {
        const user = userEvent.setup();
        open('payment_link_unpaid');
        const sheet = within(await screen.findByRole('dialog'));
        const needs = within((await sheet.findByRole('heading', { name: 'Lo que necesita' })).closest('section') as HTMLElement);
        expect(needs.getByText('Un medio de pago conectado, para cobrar con enlaces.')).toBeInTheDocument();
        expect(needs.getByRole('link', { name: 'Conectarlo' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=cobros');
        expect(sheet.getByText('Al recorrer todos los pasos, o antes: apenas lo pague o el enlace deje de servir.')).toBeInTheDocument();

        expect(sheet.queryByRole('button', { name: 'Activar' })).toBeNull();
        expect(sheet.queryByRole('button', { name: 'Personalizar' })).toBeNull();
        expect(sheet.getByText('Queda en borrador, y mientras tanto Meta revisa sus mensajes. Al activarla te decimos cuántos ya están así y decides si también entran.')).toBeInTheDocument();
        await user.click(sheet.getByRole('button', { name: 'Crear el borrador' }));
        expect(api.post).toHaveBeenCalledWith('/api/w/ws_1/flows/library/payment_link_unpaid', { activate: false });
    });

    it('lo que ya tiene se ve listo, y el mensaje del chat, como llega', async () => {
        const user = userEvent.setup();
        open('chat_unanswered', { whatsapp: false });
        const sheet = within(await screen.findByRole('dialog'));
        const needs = within((await sheet.findByRole('heading', { name: 'Lo que necesita' })).closest('section') as HTMLElement);
        const [channel, people] = needs.getAllByRole('listitem') as [HTMLElement, HTMLElement];
        expect(within(channel).getByText('Listo:')).toHaveClass('igr:sr-only');
        expect(within(channel).queryByRole('link')).toBeNull();
        expect(within(people).getByRole('link', { name: 'Invitar a alguien' })).toHaveAttribute('href', '/w/ws_1/equipo');
        // Contesta en el chat: no sale por correo aunque no haya WhatsApp.
        expect(sheet.queryByText(/salen solo por correo/)).toBeNull();
        await user.click(sheet.getByRole('button', { name: /Respuesta en el chat/ }));
        expect(sheet.getAllByText('Laura, perdona la demora.').length).toBeGreaterThan(1);
        expect(sheet.getByText('Sale en el mismo chat donde escribió: WhatsApp, Instagram, Messenger o la web.')).toBeInTheDocument();
        // Y lo que le hace al chat, que no es un mensaje.
        const does = within(sheet.getByRole('heading', { name: 'Qué va a hacer' }).closest('section') as HTMLElement);
        expect(does.getByRole('listitem')).toHaveTextContent('Apenas empieza · Asignar a una persona o equipoA otra persona disponible');
        expect(sheet.getByText('Queda en borrador. Al activarla te decimos cuántos ya están así y decides si también entran.')).toBeInTheDocument();
    });

    it('quien no administra las automatizaciones la ve, sin botones para crearla', async () => {
        open('payment_link_unpaid', { abilities: ['viewDashboards'] });
        const sheet = within(await screen.findByRole('dialog'));
        expect(await sheet.findByRole('heading', { name: 'Lo que necesita' })).toBeInTheDocument();
        expect(sheet.queryByRole('button', { name: 'Crear el borrador' })).toBeNull();
        expect(sheet.queryByText(/Queda en borrador/)).toBeNull();
    });
});
