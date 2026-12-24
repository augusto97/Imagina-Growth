import type { RouteObject } from 'react-router';

/* Casos (0.91.0): lo que el dueño prende y ajusta del formulario público de peticiones, quejas y reclamos. */
export const workspaceRoutes: RouteObject[] = [{ path: 'casos/formulario', lazy: async () => ({ Component: (await import('./form/CaseFormPage')).CaseFormPage }) }];
