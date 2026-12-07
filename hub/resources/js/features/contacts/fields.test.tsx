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
import ContactFieldsDialog from './ContactFieldsDialog';
import { type ContactField, fieldDisplay, fieldInput, fieldProblem, fieldValue, parseOptions } from './fields';
import { buildAttributes, definedAttributes } from './profile/DataTab';

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'editContacts', 'manageWorkspace'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const size: ContactField = { id: 'cf_1', key: 'talla', label: 'Talla', type: 'enum', options: ['S', 'M', 'L'], sensitive: false, ai_fill: true, ai_hint: null };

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

describe('campos propios del contacto', () => {
    it('lee las opciones de una lista sin vacías ni repetidas', () => {
        expect(parseOptions('S\n m \n\nM, L\nl')).toEqual(['S', 'm', 'L']);
    });

    it('pasa el valor guardado al formulario y de vuelta con su tipo', () => {
        expect(fieldInput(true)).toBe('true');
        expect(fieldInput(42)).toBe('42');
        expect(fieldInput(null)).toBe('');
        expect(fieldValue({ type: 'number' }, ' 1,5 ')).toBe(1.5);
        expect(fieldValue({ type: 'number' }, 'dos')).toBe('dos');
        expect(fieldValue({ type: 'bool' }, 'false')).toBe(false);
        expect(fieldValue({ type: 'date' }, '2027-03-15')).toBe('2027-03-15');
        expect(fieldValue({ type: 'text' }, '   ')).toBeUndefined();
        expect(fieldValue({ type: 'text' }, 'x'.repeat(200))).toHaveLength(120);
        expect(fieldDisplay({ type: 'bool' }, false, 'Sí', 'No')).toBe('No');
    });

    it('no deja guardar un campo sin nombre, repetido o una lista corta', () => {
        expect(fieldProblem({ label: ' ' }, [])).toBe('label');
        expect(fieldProblem({ label: 'talla' }, [size])).toBe('duplicate');
        expect(fieldProblem({ label: 'Color', type: 'enum', options: ['Rojo'] }, [size])).toBe('options');
        expect(fieldProblem({ label: 'Color', type: 'enum', options: ['Rojo', 'Azul'] }, [size])).toBeNull();
    });

    it('el perfil manda los campos con su tipo y no deja una fila suelta con la clave de un campo', () => {
        const fields = [
            { key: 'talla', label: 'Talla', type: 'enum' as const, options: ['S', 'M'], sensitive: false },
            { key: 'mascotas', label: 'Mascotas', type: 'number' as const, options: null, sensitive: false },
            { key: 'barrio', label: 'Barrio', type: 'text' as const, options: null, sensitive: false },
        ];
        expect(definedAttributes(fields, { talla: 'M', mascotas: '2', barrio: '' })).toEqual({ talla: 'M', mascotas: 2 });
        expect(buildAttributes([{ key: 'talla', value: 'L', original: undefined }], new Set(['talla'])).invalid).toEqual(['talla']);
    });

    it('crea un campo que la IA puede llenar', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [size], can_manage: true, max: 50, types: ['text', 'number', 'date', 'bool', 'enum'] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...size, id: 'cf_2', key: 'barrio', label: 'Barrio', type: 'text', options: null });
        render(wrap(<ContactFieldsDialog onClose={() => undefined} />));

        expect(await screen.findByText('Talla')).toBeInTheDocument();
        expect(screen.getByText('La IA lo llena')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Nuevo campo' }));

        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(screen.getByRole('alert')).toHaveTextContent('Ponle un nombre al campo.');
        expect(post).not.toHaveBeenCalled();

        await user.type(screen.getByLabelText('Nombre'), 'Barrio');
        await user.click(screen.getByRole('switch', { name: /La IA puede llenarlo/ }));
        await user.type(screen.getByLabelText('Pista para la IA (opcional)'), 'Donde vive');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));

        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/fields', { label: 'Barrio', type: 'text', options: null, sensitive: false, ai_fill: true, ai_hint: 'Donde vive' });
        await waitFor(() => expect(useToasts.getState().toasts[0]).toMatchObject({ title: 'Campo guardado' }));
    });

    it('un campo delicado no lo llena la IA y quien no administra solo mira', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [], can_manage: true, max: 50, types: [] });
        const post = vi.spyOn(api, 'post').mockResolvedValue(size);
        render(wrap(<ContactFieldsDialog onClose={() => undefined} />));

        await user.click(await screen.findByRole('button', { name: 'Nuevo campo' }));
        await user.type(screen.getByLabelText('Nombre'), 'Alergias');
        await user.click(screen.getByRole('switch', { name: /La IA puede llenarlo/ }));
        await user.click(screen.getByRole('switch', { name: /Es un dato delicado/ }));
        expect(screen.getByRole('switch', { name: /La IA puede llenarlo/ })).toBeDisabled();
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/fields', expect.objectContaining({ sensitive: true, ai_fill: false }));
    });

    it('sin permiso no ofrece crear ni borrar', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [size], can_manage: false, max: 50, types: [] });
        render(wrap(<ContactFieldsDialog onClose={() => undefined} />));
        expect(await screen.findByText('Solo el dueño o un administrador cambia los campos.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Nuevo campo' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Borrar «Talla»' })).toBeNull();
    });
});
