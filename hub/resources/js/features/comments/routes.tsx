import type { RouteObject } from 'react-router';

/* Comentarios de Instagram y Facebook (0.53.0, modulos.md M11), dentro de Conversaciones. */
export const workspaceRoutes: RouteObject[] = [{ path: 'comentarios', lazy: async () => ({ Component: (await import('./CommentsPage')).CommentsPage }) }];
