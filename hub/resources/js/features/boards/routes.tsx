import type { RouteObject } from 'react-router';

/* Tableros con columnas propias (0.43.0, modulos.md M11), dentro de Conversaciones. */
export const workspaceRoutes: RouteObject[] = [{ path: 'tableros', lazy: async () => ({ Component: (await import('./BoardsPage')).BoardsPage }) }];
