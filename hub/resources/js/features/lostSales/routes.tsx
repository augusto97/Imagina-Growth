import type { RouteObject } from 'react-router';

/* Ventas que se quedaron en los chats (0.50.0, modulos.md M11), dentro de Conversaciones. */
export const workspaceRoutes: RouteObject[] = [{ path: 'ventas-sin-cerrar', lazy: async () => ({ Component: (await import('./LostSalesPage')).LostSalesPage }) }];
