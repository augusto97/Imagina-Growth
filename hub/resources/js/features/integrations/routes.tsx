import type { RouteObject } from 'react-router';

/* API e integraciones (M19): tokens, webhooks, servidor MCP y ecosistema Imagina. */
export const workspaceRoutes: RouteObject[] = [
    { path: 'integraciones', lazy: async () => ({ Component: (await import('./IntegrationsPage')).IntegrationsPage }) },
    // Imagina Base (0.64.0): clientes, leads y pedidos a una lista, de ida y vuelta.
    { path: 'integraciones/imagina-base', lazy: async () => ({ Component: (await import('./base/ImaginaBasePage')).ImaginaBasePage }) },
];
