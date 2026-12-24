import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { keys } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { ConnectProductPage } from './ConnectProductPage';
import {
    initialProductWorkspace,
    productLinkError,
    productParams,
    productQuery,
    productWorkspaces,
    scopeKey,
    workspaceHasApi,
} from './productLogic';

/*
 * Conectar un producto de Imagina sin copiar el token (0.34.0, revisión de módulos A14; docs/api-publica.md §8.1): la
 * persona elige el negocio y aprueba. Con varios negocios no se elige ninguno, y uno sin la API en el plan no se puede
 * elegir.
 */

function ws(id: string, name: string, extra: Partial<Workspace> = {}): Workspace {
    return {
        id,
        name,
        slug: id,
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
        role: 'owner',
        abilities: ['manageApi'],
        requires_two_factor: false,
        ...extra,
    };
}

function me(workspaces: Workspace[]): Me {
    return {
        user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@agencia.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
        workspaces,
        require_two_factor: false,
    };
}

const PARAMS = {
    client_id: 'crm',
    redirect_uri: 'https://crm.imagina.cloud/growth/callback',
    state: 'xyz',
    code_challenge: 'abc123',
    code_challenge_method: 'S256',
};

const INFO = {
    product: { key: 'crm', name: 'Imagina CRM', scopes: ['contacts:read', 'leads:write'], events: [], include_pii: false },
    redirect_host: 'crm.imagina.cloud',
    webhook: true,
    webhook_host: 'crm.imagina.cloud',
    deny_url: 'https://crm.imagina.cloud/growth/callback?error=access_denied&state=xyz',
};

function renderPage(data: Me, info: typeof INFO | null = INFO) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, data);
    const query = productQuery(PARAMS);
    if (info) client.setQueryData(['ecosystem-consent', query], info);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[info ? `/conectar-producto?${query}` : '/conectar-producto?error=invalid_client']}>
                <ConnectProductPage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(cleanup);

describe('lógica de /conectar-producto', () => {
    it('reenvía solo los parámetros del flujo, en el mismo orden y sin vacíos', () => {
        const search = new URLSearchParams('state=xyz&otro=1&client_id=crm&webhook_url=&redirect_uri=https%3A%2F%2Fcrm.imagina.cloud%2Fcb');
        const params = productParams(search);
        expect(params).toEqual({ client_id: 'crm', redirect_uri: 'https://crm.imagina.cloud/cb', state: 'xyz' });
        expect(productQuery(params)).toBe('client_id=crm&redirect_uri=https%3A%2F%2Fcrm.imagina.cloud%2Fcb&state=xyz');
    });

    it('solo ofrece los negocios donde la persona administra la API', () => {
        const list = productWorkspaces([ws('ws_a', 'A'), ws('ws_b', 'B', { abilities: ['manageSites'] })]);
        expect(list.map((w) => w.id)).toEqual(['ws_a']);
        expect(productWorkspaces(undefined)).toEqual([]);
    });

    it('un plan sin la API no se puede elegir; sin la lista de módulos decide el hub', () => {
        expect(workspaceHasApi(ws('a', 'A', { modules: ['api', 'inbox'] }))).toBe(true);
        expect(workspaceHasApi(ws('a', 'A', { modules: ['inbox'] }))).toBe(false);
        expect(workspaceHasApi(ws('a', 'A'))).toBe(true);
    });

    it('con un solo negocio con la API lo elige; con varios o sin la API, ninguno', () => {
        expect(initialProductWorkspace([ws('ws_a', 'A')])).toBe('ws_a');
        expect(initialProductWorkspace([ws('ws_a', 'A'), ws('ws_b', 'B')])).toBe('');
        expect(initialProductWorkspace([ws('ws_a', 'A', { modules: ['inbox'] })])).toBe('');
        expect(initialProductWorkspace([])).toBe('');
    });

    it('lee el error que manda el hub y el texto de cada alcance', () => {
        expect(productLinkError(new URLSearchParams(''))).toBeNull();
        expect(productLinkError(new URLSearchParams('error=invalid_client'))).toBe('invalid_client');
        expect(productLinkError(new URLSearchParams('error=invalid_redirect_uri'))).toBe('invalid_redirect_uri');
        expect(productLinkError(new URLSearchParams('error=raro'))).toBe('other');
        expect(scopeKey('contacts:read')).toBe('integrations.scope.contacts_read');
    });
});

describe('ConnectProductPage', () => {
    it('con varios negocios no elige ninguno, dice qué podrá hacer el producto y no deja elegir un plan sin la API', async () => {
        const user = userEvent.setup();
        renderPage(me([ws('ws_a', 'Clínica Norte'), ws('ws_b', 'Café del Eje'), ws('ws_c', 'Tienda Sur', { modules: ['inbox'] })]));

        expect(screen.getByText('Conectar Imagina CRM con tu negocio')).toBeInTheDocument();
        expect(screen.getByText('¿Qué negocio conectas?')).toBeInTheDocument();
        const radios = screen.getAllByRole('radio');
        expect(radios).toHaveLength(3);
        expect(radios.every((r) => !(r as HTMLInputElement).checked)).toBe(true);
        expect(screen.getByRole('radio', { name: /Tienda Sur/ })).toBeDisabled();
        expect(screen.getByText('Su plan no incluye la API')).toBeInTheDocument();
        expect(screen.getByText('Ver y buscar contactos (datos enmascarados)')).toBeInTheDocument();
        expect(screen.getByText('Crear leads, cambiarlos de etapa y anotarles notas y tareas')).toBeInTheDocument();
        expect(screen.getByText(/Recibir avisos al instante.*que llegarán a crm\.imagina\.cloud/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Aprobar y volver/ })).toBeDisabled();
        expect(screen.getByText('Elige el negocio para seguir')).toBeInTheDocument();

        await user.click(screen.getByRole('radio', { name: /Café del Eje/ }));
        expect(screen.getByRole('button', { name: /Aprobar y volver/ })).toBeEnabled();
        expect(screen.getByText('Volverás a crm.imagina.cloud para terminar')).toBeInTheDocument();
    });

    it('con un solo negocio queda elegido', () => {
        renderPage(me([ws('ws_b', 'Café del Eje')]));
        expect(screen.getByRole('radio', { name: /Café del Eje/ })).toBeChecked();
        expect(screen.getByRole('button', { name: /Aprobar y volver/ })).toBeEnabled();
    });

    it('sin un negocio donde administre la API, lo dice y no ofrece aprobar', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte', { abilities: ['manageSites'] })]));
        expect(screen.getByText(/No administras ningún negocio/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Aprobar y volver/ })).toBeNull();
        expect(screen.getByRole('button', { name: 'Cancelar' })).toBeInTheDocument();
    });

    it('con un enlace inválido avisa sin pedir nada', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte')]), null);
        expect(screen.getByRole('alert')).toHaveTextContent('El enlace para conectar no es válido o venció');
        expect(screen.queryByRole('radio')).toBeNull();
    });
});
