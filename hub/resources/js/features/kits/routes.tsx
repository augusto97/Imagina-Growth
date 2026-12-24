import type { RouteObject } from 'react-router';

/** «Negocio listo por oficio» (0.89.0) para quien ya usa la app: Configuración → Tu negocio → «Lo de tu oficio». */
export const workspaceRoutes: RouteObject[] = [{ path: 'ajustes/oficio', lazy: async () => ({ Component: (await import('./KitPage')).KitPage }) }];
