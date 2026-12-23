import type { RouteObject } from 'react-router';

/*
 * Plantillas y contenido (modulos.md M08). El editor de correo (GrapesJS) va en su propio chunk.
 * `plantillas/nueva?canal=&volver=` abre el editor en blanco (nace al guardar); `plantillas/:templateId?volver=` vuelve al guardar (0.28.0).
 */
export const workspaceRoutes: RouteObject[] = [
    { path: 'plantillas', lazy: async () => ({ Component: (await import('./TemplatesPage')).TemplatesPage }) },
    { path: 'plantillas/nueva', lazy: async () => ({ Component: (await import('./NewTemplateRoute')).NewTemplateRoute }) },
    { path: 'plantillas/:templateId', lazy: async () => ({ Component: (await import('./TemplateEditorPage')).TemplateEditorPage }) },
];
