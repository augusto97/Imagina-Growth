import type { RouteObject } from 'react-router';

/** Aprobar una campaña dentro de la app (0.94.0): a donde lleva el aviso de «te piden aprobar». */
export const workspaceRoutes: RouteObject[] = [{ path: 'aprobar/:approvalId', lazy: async () => ({ Component: (await import('./ApprovePage')).ApprovePage }) }];
