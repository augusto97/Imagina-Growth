import { Navigate, type RouteObject } from 'react-router';

/** «Nueva automatización» se elige en la biblioteca: una dirección escrita a mano (`/flujos/nuevo`) lleva ahí. */
const toLibrary = <Navigate to={{ pathname: '..', search: '?tab=biblioteca' }} relative="path" replace />;

/** Flujos (M09): lista, biblioteca de 20 flujos y constructor con React Flow. */
export const workspaceRoutes: RouteObject[] = [
    { path: 'flujos', lazy: async () => ({ Component: (await import('./FlowsPage')).FlowsPage }) },
    // Antes caían en el constructor como si «nuevo» fuera una automatización (0.61.0).
    { path: 'flujos/nuevo', element: toLibrary },
    { path: 'flujos/nueva', element: toLibrary },
    // El lienzo ocupa todo el ancho de la pantalla (guards.tsx, fullBleed).
    { path: 'flujos/:flowId', handle: { fullBleed: true }, lazy: async () => ({ Component: (await import('./builder/FlowBuilderPage')).FlowBuilderPage }) },
];
