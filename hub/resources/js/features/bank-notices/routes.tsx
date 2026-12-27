import type { RouteObject } from 'react-router';

/** Cobros → «Avisos del banco» (0.96.0): los pagos que avisa el banco por correo. */
export const workspaceRoutes: RouteObject[] = [{ path: 'cobros/banco', lazy: async () => ({ Component: (await import('./BankNoticesPage')).BankNoticesPage }) }];
