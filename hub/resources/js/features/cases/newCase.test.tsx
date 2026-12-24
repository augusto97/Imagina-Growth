import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { aBrief, aDetail } from './cases.fixtures';
import { NewCaseDialog, type NewCaseProps } from './NewCaseDialog';
import type { CaseIntake, CaseNew } from './types';

/*
 * «Abrir un caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): con lo que se habló ya escrito, viendo el mensaje que le llega al cliente, y sin
 * que una red lenta abra dos. Sin IA, o si no pudo, lo mismo con el último mensaje del cliente.
 */

const opt = (key: 'claim' | 'return' | 'request', due_on: string) => ({ key, days: 15, due_on, message: `Abrimos tu caso 1043. Te respondemos a más tardar el ${due_on}. Aquí ves en qué va: {enlace}` });

function fresh(over: Partial<CaseNew> = {}): CaseNew {
    return {
        contact: { id: 'ct_1', name: 'Ana Rojas', phone: '+573001234567' },
        conversation_id: 'conv_1',
        number: 1043,
        kinds: [opt('request', '2027-01-15'), opt('claim', '2027-01-15'), opt('return', '2027-01-20')],
        said_at: null,
        route: { via: 'chat', channel: 'whatsapp', account: null, away: false, missing: [], to: null },
        text: 'Me llegó roto y nadie contesta',
        ai: true,
        files: [
            { id: 'att_1', kind: 'image', mime: 'image/jpeg', name: 'foto.jpg', size: 1000, at: '2026-12-23T15:00:00+00:00', chosen: true },
            { id: 'att_2', kind: 'audio', mime: 'audio/ogg', name: 'nota.ogg', size: 1000, at: '2026-12-23T15:01:00+00:00', chosen: false },
        ],
        limits: { files: 5, fileMb: 10, totalMb: 24, types: ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'] },
        orders: [{ type: 'order', id: 'ord_1', number: '2210', status: 'completed', total: '185000.00', currency: 'COP', at: '2026-12-15T15:00:00+00:00' }],
        appointments: [],
        open: [],
        solved: [],
        owner: null,
        team: null,
        ...over,
    };
}

let data: CaseNew;
let intake: () => Promise<{ data: CaseIntake | null }>;
let made: { path: string; body: Record<string, unknown> | FormData }[] = [];
let make: () => Promise<unknown>;
let seen: string[] = [];

function Host(props: Partial<NewCaseProps>) {
    const [open, setOpen] = useState(true);
    return <NewCaseDialog from={{ conversation: 'conv_1' }} onSee={(id) => seen.push(id)} {...props} open={open} onOpenChange={setOpen} />;
}

function show(props: Partial<NewCaseProps> = {}) {
    const workspace = { id: 'ws_1', name: 'Bolsos Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['useInbox', 'viewAllContacts'], connections: {} } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <Host {...props} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    data = fresh();
    made = [];
    seen = [];
    useToasts.setState({ toasts: [] });
    intake = () => Promise.resolve({ data: { kind: 'claim', subject: 'Bolso con la correa rota', what: 'El bolso negro llegó con la correa rota. Pide que se lo cambien.', order: 'ord_1' } });
    make = () => Promise.resolve({ data: aDetail({ id: 'case_9', number: 1043 }) });
    vi.spyOn(api, 'get').mockImplementation((path) => {
        if (path.includes('/inbox/')) return Promise.resolve({ data: [{ id: 'usr_2', name: 'Pedro Gil' }] });
        if (path.includes('/cases/new/dates')) return Promise.resolve({ data: { kinds: data.kinds.map((k) => ({ ...k, due_on: '2027-01-12' })), route: data.route } });
        return Promise.resolve({ data });
    });
    vi.spyOn(api, 'post').mockImplementation((path, body) => {
        if (path.endsWith('/new/ai')) return intake();
        made.push({ path, body: (body ?? {}) as Record<string, unknown> });
        return make();
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const box = () => screen.findByRole('dialog', { name: 'Abrir un caso' });
const what = () => screen.getByRole('textbox', { name: 'Qué pasó' });

describe('Abrir un caso desde el chat', () => {
    it('llega casi listo: de qué es, qué pasó, el pedido, las fotos y el mensaje que recibe el cliente; con un toque queda abierto', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await box();
        await waitFor(() => expect(what()).toHaveValue('El bolso negro llegó con la correa rota. Pide que se lo cambien.'));
        expect(screen.getByRole('radio', { name: 'Reclamo' })).toBeChecked();
        expect(screen.getByText('Propuesta de la IA con lo que hablaron: revísala')).toBeTruthy();
        expect(screen.getByLabelText('De qué pedido habla')).toHaveValue('order:ord_1');
        expect(screen.getByRole('checkbox', { name: /^Foto del/ })).toBeChecked();
        expect(screen.getByRole('checkbox', { name: /^Nota de voz/ })).not.toBeChecked();
        // Lo que le va a llegar, tal como sale, y por dónde.
        expect(screen.getByText(/Abrimos tu caso 1043/)).toBeTruthy();
        expect(screen.getByText('Le llega al chat de WhatsApp.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Abrir y avisarle a Ana' }));
        await waitFor(() => expect(made).toHaveLength(1));
        expect(made[0]?.body).toMatchObject({ conversation: 'conv_1', kind: 'claim', what: 'El bolso negro llegó con la correa rota. Pide que se lo cambien.', subject: 'Bolso con la correa rota', order: 'ord_1', tell: true, attachments: ['att_1'] });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        const toast = useToasts.getState().toasts.at(-1);
        expect(toast).toMatchObject({ title: 'Abriste el caso 1043', description: 'Le avisamos a Ana.', action: { label: 'Verlo' } });
        toast?.action?.onClick();
        expect(seen).toEqual(['case_9']);
    });

    it('sin IA, o si no pudo, trae lo último que dijo y solo falta elegir de qué es', async () => {
        data = fresh({ ai: false });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await waitFor(() => expect(what()).toHaveValue('Me llegó roto y nadie contesta'));
        expect(vi.mocked(api.post)).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: 'Abrir y avisarle a Ana' }));
        expect(screen.getByText('Elige de qué es')).toBeTruthy();
        expect(made).toHaveLength(0);
        cleanup();
        data = fresh();
        intake = () => Promise.reject(new ApiError(500, 'server', 'Falló'));
        show();
        await box();
        await waitFor(() => expect(what()).toHaveValue('Me llegó roto y nadie contesta'));
        expect(screen.queryByText(/Propuesta de la IA/)).toBeNull();
    });

    it('lo que se escribió mientras la IA leía no se pisa', async () => {
        let done: (x: { data: CaseIntake | null }) => void = () => undefined;
        intake = () => new Promise((ok) => (done = ok));
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await box();
        expect(await screen.findByRole('status')).toHaveTextContent('La IA está leyendo el chat');
        await user.type(what(), 'Llamó para reclamar');
        done({ data: { kind: 'claim', subject: 'x', what: 'Lo de la IA', order: null } });
        await waitFor(() => expect(screen.getByRole('radio', { name: 'Reclamo' })).toBeChecked());
        expect(what()).toHaveValue('Llamó para reclamar');
    });

    it('con la red lenta, tocar dos veces abre uno solo', async () => {
        make = () => Promise.reject(new ApiError(0, 'network', 'Sin conexión. Inténtalo otra vez.'));
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await box();
        await waitFor(() => expect(what()).not.toHaveValue(''));
        await user.click(screen.getByRole('button', { name: 'Abrir y avisarle a Ana' }));
        expect(await screen.findByText('Sin conexión. Inténtalo otra vez.')).toBeTruthy();
        make = () => Promise.resolve({ data: aDetail({ id: 'case_9', number: 1043 }) });
        await user.click(screen.getByRole('button', { name: 'Abrir y avisarle a Ana' }));
        await waitFor(() => expect(made).toHaveLength(2));
        const ids = made.map((m) => (m.body as Record<string, unknown>).client_id);
        expect(ids[0]).toBeTruthy();
        expect(ids[1]).toBe(ids[0]);
    });

    it('si ya tiene uno abierto lo dice y lleva a ese, que casi siempre es lo que toca', async () => {
        data = fresh({ open: [aBrief({ id: 'case_1', number: 1042 })] });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        const dialog = await box();
        expect(await within(dialog).findByText('Ya tiene un caso abierto')).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: 'Verlo' }));
        expect(seen).toEqual(['case_1']);
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Abrir un caso' })).toBeNull());
    });

    it('se puede abrir sin avisarle, y si no hay cómo escribirle el botón no lo promete', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await box();
        await waitFor(() => expect(what()).not.toHaveValue(''));
        await user.click(screen.getByRole('switch', { name: 'Avisarle a Ana' }));
        expect(screen.getByText(/No le mandamos nada\. Puedes darle el enlace/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Abrir el caso' }));
        await waitFor(() => expect(made[0]?.body).toMatchObject({ tell: false }));
        cleanup();
        data = fresh({ route: { via: 'page', channel: null, account: null, away: false, missing: ['address'], to: null } });
        show();
        await box();
        await waitFor(() => expect(what()).not.toHaveValue(''));
        const cannot = screen.getByText(/No dejó un teléfono ni un correo/);
        // Lo que se escribe aquí es para el equipo: no puede decir que queda en la página del cliente.
        expect(cannot.textContent).toContain('No le mandamos nada. Puedes darle el enlace de su caso cuando quieras.');
        expect(cannot.textContent).not.toContain('queda en la página de su caso');
        expect(screen.getByRole('button', { name: 'Abrir el caso' })).toBeTruthy();
    });

    it('dice qué ve el cliente: «Qué pasó» es para el equipo y los archivos sí los ve', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        data = fresh({ ai: false });
        show();
        await box();
        expect(await screen.findByRole('textbox', { name: 'Qué pasó' })).toHaveAccessibleDescription('Es para tu equipo: no sale en la página que ve tu cliente.');
        expect(screen.queryByText('Tu cliente ve estos archivos en la página de su caso.')).toBeNull();
        await user.upload(document.querySelector('input[type="file"]') as HTMLInputElement, new File(['%PDF-1.4'], 'factura.pdf', { type: 'application/pdf' }));
        expect(await screen.findByText('Tu cliente ve estos archivos en la página de su caso.')).toBeTruthy();
    });

    it('mientras carga, el foco queda en la ventana y no en la X', async () => {
        show();
        const dialog = await box();
        expect(dialog).toHaveFocus();
        await waitFor(() => expect(what()).not.toHaveValue(''));
        expect(within(dialog).getByRole('button', { name: 'Cerrar' })).not.toHaveFocus();
    });

    it('el mensaje se ve desde el principio; si la fecha depende del tipo, espera a que se elija', async () => {
        const same = [opt('request', '2027-01-15'), opt('claim', '2027-01-15')];
        data = fresh({ ai: false, kinds: same });
        show();
        await waitFor(() => expect(screen.getByText(/Abrimos tu caso 1043/)).toBeTruthy());
        expect(screen.getAllByRole('radio').some((r) => r.getAttribute('aria-checked') === 'true')).toBe(false);
        cleanup();
        data = fresh({ ai: false });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        expect(await screen.findByText('Elige de qué es para ver el mensaje con su fecha.')).toBeTruthy();
        expect(screen.queryByText(/Abrimos tu caso 1043/)).toBeNull();
        await user.click(screen.getByRole('radio', { name: 'Devolución' }));
        expect(screen.getByText(/a más tardar el 2027-01-20/)).toBeTruthy();
    });

    it('sin IA, el pedido que nombró en lo que dijo ya viene elegido', async () => {
        data = fresh({ ai: false, text: 'Me llegó el 2210 con la correa rota' });
        show();
        await waitFor(() => expect(screen.getByLabelText('De qué pedido habla')).toHaveValue('order:ord_1'));
        cleanup();
        data = fresh({ ai: false, text: 'Me cobraron $2210 de más y otra cosa por 22100' });
        show();
        await waitFor(() => expect(screen.getByLabelText('De qué pedido habla')).toHaveValue(''));
    });

    it('si lo dijo otro día, las fechas cuentan desde ahí', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await box();
        await waitFor(() => expect(what()).not.toHaveValue(''));
        await user.click(screen.getByText('Más opciones'));
        const when = screen.getByLabelText(/Cuándo te lo dijo/);
        await user.clear(when);
        await user.type(when, '2026-12-20T10:00');
        await waitFor(() => expect(vi.mocked(api.get).mock.calls.some(([p]) => p.includes('/cases/new/dates?conversation=conv_1&received=2026-12-20T10%3A00'))).toBe(true));
        await waitFor(() => expect(screen.getByText(/Te respondemos a más tardar el/)).toBeTruthy());
        await user.click(screen.getByRole('button', { name: 'Abrir y avisarle a Ana' }));
        await waitFor(() => expect(made[0]?.body).toMatchObject({ received: '2026-12-20T10:00' }));
    });
});

it('sin un chat pregunta primero de quién es', async () => {
    show({ from: undefined });
    await box();
    expect(screen.getByLabelText('¿De quién es?')).toBeTruthy();
    expect(screen.queryByRole('textbox', { name: 'Qué pasó' })).toBeNull();
    expect(screen.queryByRole('button', { name: /^Abrir/ })).toBeNull();
});
