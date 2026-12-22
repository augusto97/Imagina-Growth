import type { RouteObject } from 'react-router';

/** «Cobros» (0.81.0): todos los enlaces de pago del negocio. */
export const workspaceRoutes: RouteObject[] = [{ path: 'cobros', lazy: async () => ({ Component: (await import('./ChargesPage')).ChargesPage }) }];
