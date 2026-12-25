import type { RouteObject } from 'react-router';

/* Bandeja de conversaciones (M11). `bandeja/agente` lo registra el agente de IA (otro módulo). */
const page = async () => ({
    Component: (await import('./InboxPage')).InboxPage,
});

export const workspaceRoutes: RouteObject[] = [
    // Llena el alto de la pantalla: lista y chat con su propio desplazamiento (pageLayout.ts, «fill»).
    { path: 'bandeja', handle: { fill: true }, lazy: page },
    { path: 'bandeja/:conversation', handle: { fill: true }, lazy: page },
    // Los correos que llegaron y no son un chat (0.96.0, `mail/`).
    { path: 'bandeja/otros-correos', lazy: async () => ({ Component: (await import('./mail/OtherMailPage')).OtherMailPage }) },
];
