import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState, type ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { CHANNEL_ICON, NODE_META, PALETTE, branchesOf, summarize } from '../catalog';
import type { FlowOptions, GraphNode } from '../types';
import { describeNode } from './describe';
import { NodePanel } from './NodePanel';

/* El paso «Aviso del navegador» (`send_push`, 0.57.0): título (60), texto (140), a dónde lleva y su vista previa. */

const t = i18n.t.bind(i18n);

const options: FlowOptions = {
    nodes: [{ type: 'send_push', category: 'action', phase: null, branches: [null], limits: { title: 60, body: 140 }, links: ['cart', 'product', 'store', 'url'] }],
    events: ['cart.abandoned'],
    templates: [],
    segments: [],
    flows: [],
    date_attributes: [],
    threshold_metrics: [],
};

const workspace = {
    id: 'ws_1',
    name: 'Tenis del Eje',
    slug: 'eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageMarketing'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const node = (config: Record<string, unknown>): GraphNode => ({ id: 's1', type: 'send_push', config });

function wrap(children: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

let last: Record<string, unknown> = {};

function Panel({ initial, readOnly = false }: { initial: Record<string, unknown>; readOnly?: boolean }) {
    const [config, setConfig] = useState(initial);
    return (
        <NodePanel
            node={node(config)}
            options={options}
            issues={[]}
            readOnly={readOnly}
            webhookSecret={null}
            onChange={(next) => {
                last = next;
                setConfig(next);
            }}
            onDelete={() => undefined}
            onEditTemplate={() => undefined}
            onCreateTemplate={() => undefined}
        />
    );
}

afterEach(() => {
    cleanup();
    last = {};
});

describe('el catálogo', () => {
    it('es una acción con una sola salida, en la paleta y con el ícono del canal', () => {
        expect(NODE_META.send_push?.category).toBe('action');
        expect(branchesOf({ type: 'send_push', config: {} })).toEqual([null]);
        expect(PALETTE.some((group) => group.types.includes('send_push'))).toBe(true);
        expect(CHANNEL_ICON.push).toBeDefined();
        expect(t('flows.nodes.send_push')).toBe('Aviso del navegador');
        expect(t('flows.channels.push')).toBe('Avisos del navegador');
        expect(t('analytics.messaging.channel.push')).toBe('Avisos del navegador');
    });

    it('el resumen y la tarjeta del lienzo: el título, el texto y a dónde lleva', () => {
        expect(summarize(t, node({ title: '', body: '', link: 'cart' }), options)).toBe('Escribe el título y el texto del aviso');
        const full = describeNode(t, node({ title: '¿Olvidaste algo?', body: 'Tu carrito te espera en {{ tienda.nombre }}.', link: 'cart' }), { options });
        expect(full).toMatchObject({ title: 'Aviso del navegador', summary: '¿Olvidaste algo?', incomplete: false, details: ['Lleva al carrito'] });
        expect(full.message).toContain('Tu carrito te espera en');

        expect(describeNode(t, node({ title: 'Hola', body: '' }), { options }).incomplete).toBe(true);
        expect(describeNode(t, node({ title: 'Hola', body: 'Mira', link: 'url', url: 'http://x.co' }), { options })).toMatchObject({ incomplete: true, details: ['Lleva a otra página'] });
    });
});

describe('el panel del paso', () => {
    it('escribe el título y el texto con su contador y los ve en la vista previa', async () => {
        const user = userEvent.setup();
        render(wrap(<Panel initial={{ title: '', body: '', link: 'cart' }} />));

        const title = screen.getByLabelText('Título');
        expect(title).toHaveAttribute('maxLength', '60');
        expect(screen.getByLabelText('Texto')).toHaveAttribute('maxLength', '140');
        await user.type(title, 'Volviste');
        expect(screen.getByText('8/60')).toBeInTheDocument();
        await user.type(screen.getByLabelText('Texto'), 'Tus tenis te esperan en {{{{ tienda.nombre }}');
        expect(last).toMatchObject({ title: 'Volviste', body: 'Tus tenis te esperan en {{ tienda.nombre }}', link: 'cart' });

        const preview = screen.getByRole('group', { name: 'Vista previa del aviso en Android' });
        expect(within(preview).getByText('Volviste')).toBeInTheDocument();
        expect(within(preview).getByText('Tus tenis te esperan en Tenis del Eje')).toBeInTheDocument();
        await user.click(screen.getByRole('radio', { name: 'Computadora' }));
        expect(screen.getByRole('group', { name: 'Vista previa del aviso en Computadora' })).toBeInTheDocument();
    });

    it('a otra página pide una dirección https; al volver al carrito la quita', async () => {
        const user = userEvent.setup();
        render(wrap(<Panel initial={{ title: 'Oferta', body: 'Solo hoy', link: 'cart' }} />));

        const link = screen.getByLabelText('A dónde lleva');
        expect(within(link).getAllByRole('option').map((o) => o.textContent)).toEqual(['Al carrito', 'Al producto', 'A la tienda', 'A otra página']);
        await user.selectOptions(link, 'url');
        const url = screen.getByLabelText('Dirección');
        await user.type(url, 'http://tienda.co');
        expect(screen.getByText('Escribe una dirección completa que empiece con https://')).toBeInTheDocument();
        await user.clear(url);
        await user.type(url, 'https://tienda.co/ofertas');
        expect(screen.queryByText('Escribe una dirección completa que empiece con https://')).not.toBeInTheDocument();
        expect(last).toMatchObject({ link: 'url', url: 'https://tienda.co/ofertas' });

        await user.selectOptions(link, 'product');
        expect(last).toMatchObject({ link: 'product', url: undefined });
        expect(screen.queryByLabelText('Dirección')).not.toBeInTheDocument();
        // Al producto, el aviso lleva su foto.
        expect(within(screen.getByRole('group', { name: 'Vista previa del aviso en Android' })).getByRole('img', { name: 'Foto del producto' })).toBeInTheDocument();
    });

    it('en solo lectura no se cambia nada', () => {
        render(wrap(<Panel initial={{ title: 'Oferta', body: 'Solo hoy', link: 'store' }} readOnly />));
        expect(screen.getByLabelText('Título')).toBeDisabled();
        expect(screen.getByLabelText('Texto')).toBeDisabled();
        expect(screen.getByLabelText('A dónde lleva')).toBeDisabled();
    });
});
