import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { TemplateCategory } from '../api';
import type { AiEmail } from './aiEmail';
import { AiEmailDialog } from './AiEmailDialog';

/*
 * El diálogo «Crear con IA» del editor de correo (modulos.md M08, 0.63.0): el pedido, el correo con los datos de
 * ejemplo y «Usar este correo». Textos reales de es-CO.
 */

const workspace: Workspace = {
    id: 'ws_1',
    name: 'Pinturas del Eje',
    slug: 'pinturas-del-eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    industry: null,
    legal_name: null,
    privacy_policy_url: null,
    settings: {},
    status: 'active',
    role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing', 'useAi'],
    requires_two_factor: false,
};

const me: Me = {
    user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@pinturas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const email: AiEmail = {
    id: 'aic_1',
    subject: 'Hola {{ contacto.nombre }}, llegó el invierno',
    preheader: 'Abrigos con 20 % hasta el domingo',
    sections: [{ type: 'text', title: null, text: 'Hola' }],
    left_out: 'El precio de los abrigos, que no escribiste.',
};

function setup({ category = 'marketing', canFillSubject = true }: { category?: TemplateCategory; canFillSubject?: boolean } = {}) {
    const calls: { path: string; body: unknown }[] = [];
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        calls.push({ path, body });
        if (path.endsWith('/copilot/content/email')) return Promise.resolve(email);
        if (path.endsWith('/templates/preview')) {
            return Promise.resolve({ ok: true, subject: 'Hola Laura, llegó el invierno', preheader: 'Abrigos con 20 % hasta el domingo', html: '<p>Hola Laura</p>', text: null, whatsapp: null, sms: null, checks: [] });
        }
        return Promise.reject(new Error(path));
    });
    const compose = vi.fn(() => '<p>compilado</p>');
    const onUse = vi.fn();
    const onOpenChange = vi.fn();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <AiEmailDialog open onOpenChange={onOpenChange} category={category} business={workspace.name} compose={compose} onUse={onUse} canFillSubject={canFillSubject} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { calls, compose, onUse, onOpenChange };
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Crear el correo con IA', () => {
    it('pide el objetivo, arma el correo y lo muestra con los datos de ejemplo', async () => {
        const { calls, compose, onUse, onOpenChange } = setup();
        const create = screen.getByRole('button', { name: 'Crear el correo' });
        expect(create).toBeDisabled();

        fireEvent.click(screen.getByRole('button', { name: 'Novedades' }));
        fireEvent.change(screen.getByLabelText('¿Qué quieres lograr con este correo?'), { target: { value: 'Contar que llegó la colección de invierno' } });
        fireEvent.change(screen.getByLabelText('Oferta o datos importantes (opcional)'), { target: { value: '20 % hasta el domingo' } });
        fireEvent.click(create);

        await screen.findByText('Lo que la IA dejó por fuera para no inventar');
        expect(calls[0]).toEqual({
            path: '/api/w/ws_1/copilot/content/email',
            body: { goal: 'Contar que llegó la colección de invierno', offer: '20 % hasta el domingo', audience: null, kind: 'news', category: 'marketing' },
        });
        expect(compose).toHaveBeenCalledWith(email);
        // La vista previa se pide con el HTML compilado y el asunto con el nombre solo si existe.
        await waitFor(() => expect(calls[1]?.path).toBe('/api/w/ws_1/templates/preview'));
        expect(calls[1]?.body).toEqual({
            channel: 'email',
            category: 'marketing',
            subject: 'Hola{% if contacto.nombre != "" %} {{ contacto.nombre }}{% endif %}, llegó el invierno',
            preheader: 'Abrigos con 20 % hasta el domingo',
            body_html: '<p>compilado</p>',
        });
        expect(await screen.findByText('Hola Laura, llegó el invierno')).toBeInTheDocument();
        expect(screen.getByText('El precio de los abrigos, que no escribiste.')).toBeInTheDocument();

        fireEvent.click(screen.getByLabelText('Usar también el asunto y el preencabezado'));
        fireEvent.click(screen.getByRole('button', { name: 'Usar este correo' }));
        expect(onUse).toHaveBeenCalledWith(email, false);
        expect(onOpenChange).toHaveBeenCalledWith(false);
    });

    it('«Cambiar el pedido» vuelve al formulario con lo escrito', async () => {
        setup();
        fireEvent.change(screen.getByLabelText('¿Qué quieres lograr con este correo?'), { target: { value: 'Dar la bienvenida' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear el correo' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Cambiar el pedido' }));
        expect(screen.getByLabelText('¿Qué quieres lograr con este correo?')).toHaveValue('Dar la bienvenida');
    });

    it('un correo de utilidad lo dice y no ofrece el asunto si no se puede llenar', async () => {
        const { calls, onUse } = setup({ category: 'transactional', canFillSubject: false });
        expect(screen.getByText(/Esta plantilla es de utilidad/)).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('¿Qué quieres lograr con este correo?'), { target: { value: 'Recordar la cita' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear el correo' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Usar este correo' }));
        expect((calls[0]?.body as { category: string }).category).toBe('utility');
        expect(screen.queryByLabelText('Usar también el asunto y el preencabezado')).toBeNull();
        expect(onUse).toHaveBeenCalledWith(email, false);
    });
});
