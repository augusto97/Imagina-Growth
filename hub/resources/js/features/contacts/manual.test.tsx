import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ContactPicker } from './ContactPicker';
import NewContactDialog from './NewContactDialog';
import { emptyManualForm, manualPayload, manualProblem, prefillFromQuery } from './manual';

/* «Agregar una persona a mano» (K1): lo puro y el diálogo. */

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'sonrisa',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'agent',
    abilities: ['viewWorkspace', 'useLeads'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Luisa', email: 'luisa@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode) {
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
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo puro', () => {
    it('lo que se escribió en el buscador va al campo que le corresponde', () => {
        expect(prefillFromQuery('ana@correo.co').email).toBe('ana@correo.co');
        expect(prefillFromQuery('+57 300 123 4567').phone).toBe('+57 300 123 4567');
        expect(prefillFromQuery('3001234567').phone).toBe('3001234567');
        expect(prefillFromQuery('Ana María').name).toBe('Ana María');
        expect(prefillFromQuery('  ')).toEqual(emptyManualForm());
    });

    it('pide nombre, WhatsApp o correo y cómo dio el permiso', () => {
        const form = emptyManualForm();
        expect(manualProblem(form)).toBe('name');
        form.name = 'Ana';
        expect(manualProblem(form)).toBe('reach');
        form.email = 'no-es-correo';
        expect(manualProblem(form)).toBe('email');
        form.email = '';
        form.phone = '3001234567';
        form.permissions.whatsapp = true;
        expect(manualProblem(form)).toBe('how');
        form.how = 'in_person';
        expect(manualProblem(form)).toBeNull();
        // El permiso de un canal sin dirección no cuenta.
        const onlyEmail = { ...form, how: '' as const, permissions: { whatsapp: false, email: true } };
        expect(manualProblem(onlyEmail)).toBeNull();
    });

    it('sin permiso marcado no manda consentimiento; con permiso, el canal, cómo y la nota', () => {
        const form = { ...emptyManualForm(), name: '  Ana   María ', phone: '300 123 4567', email: '' };
        expect(manualPayload(form)).toEqual({ name: 'Ana María', phone: '300 123 4567', email: null, permissions: [] });
        const allowed = { ...form, permissions: { whatsapp: true, email: true }, how: 'phone_call' as const, note: '  Llamó el lunes ' };
        expect(manualPayload(allowed).permissions).toEqual([{ channel: 'whatsapp', how: 'phone_call', note: 'Llamó el lunes' }]);
        // Con los dos canales, cómo lo dio y la nota valen para ambos.
        expect(manualPayload({ ...allowed, email: 'ana@correo.co', note: '' }).permissions).toEqual([
            { channel: 'whatsapp', how: 'phone_call', note: null },
            { channel: 'email', how: 'phone_call', note: null },
        ]);
    });
});

describe('Nueva persona', () => {
    it('guarda con el permiso y su forma, y avisa', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001234567', created: true, consents: ['whatsapp'], skipped: [] });
        const saved = vi.fn();
        render(wrap(<NewContactDialog open onOpenChange={() => undefined} initial={prefillFromQuery('3001234567')} onSaved={saved} />));
        const user = userEvent.setup();

        await user.click(screen.getByRole('button', { name: 'Guardar persona' }));
        expect(screen.getByText('Escribe el nombre.')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        await user.type(screen.getByLabelText('Nombre'), 'Ana Gómez');
        await user.click(screen.getByLabelText('Por WhatsApp'));
        await user.click(screen.getByRole('button', { name: 'Guardar persona' }));
        expect(screen.getByText('Elige cómo te dio el permiso.')).toBeTruthy();

        await user.selectOptions(screen.getByLabelText('¿Cómo te lo dio?'), 'in_person');
        await user.click(screen.getByRole('button', { name: 'Guardar persona' }));
        await waitFor(() => expect(saved).toHaveBeenCalled());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts', {
            name: 'Ana Gómez',
            phone: '3001234567',
            email: null,
            permissions: [{ channel: 'whatsapp', how: 'in_person', note: null }],
        });
        expect(useToasts.getState().toasts[0]?.title).toBe('Ana Gómez quedó en tus personas');
        // Sin correo no se puede marcar el permiso por correo.
        expect(screen.getByLabelText<HTMLInputElement>('Por correo').disabled).toBe(true);
    });

    it('dice qué se puede dejar vacío, y con dos permisos pregunta una sola vez cómo los dio', async () => {
        render(wrap(<NewContactDialog open onOpenChange={() => undefined} initial={{ ...prefillFromQuery('3001234567'), email: 'ana@correo.co' }} onSaved={() => undefined} />));
        const user = userEvent.setup();
        expect(screen.queryByLabelText('¿Cómo te lo dio?')).toBeNull();
        await user.click(screen.getByLabelText('Por WhatsApp'));
        await user.click(screen.getByLabelText('Por correo'));
        // Antes, «¿Cómo te lo dio?» solo se sabía obligatorio al fallar; ahora se dice para qué se guarda.
        expect(screen.getByLabelText('¿Cómo te lo dio?')).toHaveAccessibleDescription('Queda guardado como prueba del permiso.');
        expect(screen.getByLabelText(/^Nota/)).toHaveAccessibleName('Nota (opcional)');
    });

    it('«Guardar y escribirle» la guarda y abre su chat, sin un aviso encima de lo que va a escribir', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001234567', created: true, consents: [], skipped: [] });
        const saved = vi.fn();
        const write = vi.fn();
        render(wrap(<NewContactDialog open onOpenChange={() => undefined} onSaved={saved} onWrite={write} />));
        const user = userEvent.setup();
        await user.type(screen.getByLabelText('Nombre'), 'Ana Gómez');
        await user.type(screen.getByLabelText('Correo'), 'ana@correo.co');
        await user.click(screen.getByRole('button', { name: 'Guardar y escribirle' }));
        // Para escribirle hace falta su WhatsApp, y lo dice en ese campo.
        await waitFor(() => expect(screen.getByLabelText('WhatsApp')).toHaveFocus());
        expect(screen.getByLabelText('WhatsApp')).toHaveAccessibleDescription(/Para escribirle, agrega su WhatsApp\./);
        expect(screen.getByLabelText('Correo')).toBeValid();
        expect(post).not.toHaveBeenCalled();
        await user.type(screen.getByLabelText('WhatsApp'), '3001234567');
        await user.click(screen.getByRole('button', { name: 'Guardar y escribirle' }));
        await waitFor(() => expect(write).toHaveBeenCalledWith(expect.objectContaining({ id: 'ct_1' })));
        expect(saved).not.toHaveBeenCalled();
        expect(useToasts.getState().toasts).toEqual([]);
    });

    it('si ya estaba, lo dice aunque se vaya a su chat; donde no se puede escribir, el botón no sale', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001234567', created: false, consents: [], skipped: [] });
        const user = userEvent.setup();
        render(wrap(<NewContactDialog open onOpenChange={() => undefined} initial={{ ...prefillFromQuery('3001234567'), name: 'Ana Gómez' }} onSaved={() => undefined} onWrite={() => undefined} />));
        await user.click(screen.getByRole('button', { name: 'Guardar y escribirle' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Ana Gómez ya estaba: se unió con lo que escribiste'));
        cleanup();
        render(wrap(<NewContactDialog open onOpenChange={() => undefined} onSaved={() => undefined} />));
        expect(screen.queryByRole('button', { name: 'Guardar y escribirle' })).toBeNull();
    });
});

describe('ContactPicker', () => {
    it('dice cuántas personas encontró, y si no salen todas, que escriba más', async () => {
        const people = ['Ana Gómez', 'Andrea Ruiz'].map((name, i) => ({ id: `ct_${i}`, name, email: null, phone: null }));
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: people, meta: { total: 2 } });
        render(wrap(<ContactPicker id="p" value={null} onChange={() => undefined} canAdd />));
        const user = userEvent.setup();
        const input = screen.getByPlaceholderText('Nombre, WhatsApp o correo');
        // La zona está desde el comienzo: si naciera con el texto, el lector no lo diría.
        const said = screen.getByRole('status');
        expect(said).toBeEmptyDOMElement();
        await user.type(input, 'an');
        await waitFor(() => expect(said).toHaveTextContent('2 personas encontradas'));
        get.mockResolvedValue({ data: people, meta: { total: 24 } });
        await user.type(input, 'a');
        await waitFor(() => expect(said).toHaveTextContent('Salen 2 de 24: escribe más para encontrar a quien buscas.'));
        get.mockResolvedValue({ data: [], meta: { total: 0 } });
        await user.type(input, 'x');
        await waitFor(() => expect(said).toHaveTextContent('No hay nadie con ese nombre, WhatsApp o correo.'));
    });

    it('si no aparece nadie, ofrece agregar a la persona con lo que se escribió', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        const chosen = vi.fn();
        render(wrap(<ContactPicker id="p" value={null} onChange={chosen} canAdd />));
        const user = userEvent.setup();
        await user.type(screen.getByPlaceholderText('Nombre, WhatsApp o correo'), 'Rosa Pérez');
        const add = await screen.findByRole('option', { name: 'Agregar «Rosa Pérez» como persona nueva' });
        await user.click(add);
        expect((await screen.findByLabelText<HTMLInputElement>('Nombre')).value).toBe('Rosa Pérez');
    });

    it('quien no puede agregar personas solo busca', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        render(wrap(<ContactPicker id="p" value={null} onChange={() => undefined} canAdd={false} />));
        const user = userEvent.setup();
        await user.type(screen.getByPlaceholderText('Nombre, WhatsApp o correo'), 'Rosa');
        expect(await screen.findByText('No hay nadie con ese nombre, WhatsApp o correo.')).toBeTruthy();
        expect(screen.queryByRole('option', { name: /Agregar/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /Agregar/ })).toBeNull();
    });

    it('se elige con las flechas y Enter, y nunca a alguien de la búsqueda anterior', async () => {
        const ana = { id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001112233' };
        const andrea = { id: 'ct_2', name: 'Andrea Ruiz', email: null, phone: '+573004445566' };
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve({ data: url.includes('andrea') ? [andrea] : [ana, andrea] }));
        const chosen = vi.fn();
        const { rerender } = render(wrap(<ContactPicker id="p" value={null} onChange={chosen} canAdd />));
        const user = userEvent.setup();
        await user.tab();
        await user.keyboard('an');
        await screen.findByRole('option', { name: /Ana Gómez/, selected: true });
        // Sigue escribiendo y toca Enter antes de que llegue lo nuevo: Ana no queda elegida.
        await user.keyboard('drea{Enter}');
        expect(chosen).not.toHaveBeenCalled();
        await screen.findByRole('option', { name: /Andrea Ruiz/, selected: true });
        await user.keyboard('{Enter}');
        expect(chosen).toHaveBeenCalledWith(andrea);
        rerender(wrap(<ContactPicker id="p" value={andrea} onChange={chosen} canAdd />));
        expect(screen.getByRole('button', { name: 'Cambiar' })).toHaveFocus();
    });
});
