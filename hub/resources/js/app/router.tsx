import { createBrowserRouter, Navigate, type RouteObject } from 'react-router';
import { FullPageSkeleton, NotFoundPage, RequireAuth, RootRedirect, RouteErrorPage, WorkspaceLayout } from '@/components/layout/guards';
import { RootLayout } from '@/components/layout/RootLayout';
import { moduleWorkspaceRoutes, withFeatureTexts } from '@/app/modules';

/*
 * Rutas de la SPA. Las públicas van en español; /connect la fija el plugin
 * (api-connector.md §3.1). Cada pantalla se carga bajo demanda, también el ingreso
 * (zod y react-hook-form no entran en el arranque de quien ya tiene sesión), y espera
 * sus textos junto con su chunk (app/routeTexts.ts). Mientras carga la primera, el
 * esqueleto de la página (`HydrateFallback`).
 */
const publicRoutes: RouteObject[] = [
    { path: '/login', lazy: async () => ({ Component: (await import('@/features/auth/LoginPage')).LoginPage }) },
    { path: '/registro', lazy: async () => ({ Component: (await import('@/features/auth/RegisterPage')).RegisterPage }) },
    { path: '/recuperar', lazy: async () => ({ Component: (await import('@/features/auth/PasswordResetPages')).ForgotPasswordPage }) },
    { path: '/restablecer/:token', lazy: async () => ({ Component: (await import('@/features/auth/PasswordResetPages')).ResetPasswordPage }) },
    { path: '/verificacion', lazy: async () => ({ Component: (await import('@/features/auth/TwoFactorChallengePage')).TwoFactorChallengePage }) },
];

export const router = createBrowserRouter([
    {
        element: <RootLayout />,
        HydrateFallback: FullPageSkeleton,
        // Un error fuera de un espacio de trabajo (o en su marco) ocupa la pantalla, sin la traza de React Router (0.59.0).
        errorElement: <RouteErrorPage />,
        children: [
            ...withFeatureTexts('auth', publicRoutes),
            ...withFeatureTexts('team', [{ path: '/invitacion/:token', lazy: async () => ({ Component: (await import('@/features/team/InvitationPage')).InvitationPage }) }]),
            {
                element: <RequireAuth />,
                children: [
                    { path: '/', element: <RootRedirect /> },
                    { path: '/bandeja', element: <RootRedirect to="bandeja" /> },
                    // La dirección corta de «App en el celular», para abrirla en el teléfono o mandarla al equipo (0.85.0).
                    { path: '/celular', element: <RootRedirect to="celular" /> },
                    ...withFeatureTexts('connect', [
                        { path: '/connect', lazy: async () => ({ Component: (await import('@/features/connect/ConnectPage')).ConnectPage }) },
                        // Un producto de Imagina pide conectarse sin copiar el token (0.34.0, A14; docs/api-publica.md §8.1).
                        { path: '/conectar-producto', lazy: async () => ({ Component: (await import('@/features/connect/ConnectProductPage')).ConnectProductPage }) },
                        // Claude pide conectarse al servidor MCP con OAuth (0.34.0, A14; docs/api-publica.md §11).
                        { path: '/conectar-mcp', lazy: async () => ({ Component: (await import('@/features/connect/ConnectMcpPage')).ConnectMcpPage }) },
                    ]),
                    // «Mi cuenta», junto a Seguridad, y el enlace que llega al correo nuevo (0.81.0).
                    ...withFeatureTexts('account', [
                        { path: '/cuenta', lazy: async () => ({ Component: (await import('@/features/account/AccountPage')).AccountPage }) },
                        { path: '/confirmar-correo/:token', lazy: async () => ({ Component: (await import('@/features/account/ConfirmEmailPage')).ConfirmEmailPage }) },
                    ]),
                    ...withFeatureTexts('security', [{ path: '/seguridad', lazy: async () => ({ Component: (await import('@/features/security/SecurityPage')).SecurityPage }) }]),
                    ...withFeatureTexts('onboarding', [
                        { path: '/onboarding', lazy: async () => ({ Component: (await import('@/features/onboarding/CreateWorkspacePage')).CreateWorkspacePage }) },
                        // Primera vez (rediseño v2 §4): la bienvenida y el asistente, a pantalla completa (fuera del menú).
                        { path: '/w/:workspaceId/bienvenida', lazy: async () => ({ Component: (await import('@/features/onboarding/WelcomePage')).WelcomePage }) },
                        { path: '/w/:workspaceId/configurar', lazy: async () => ({ Component: (await import('@/features/onboarding/SetupWizardPage')).SetupWizardPage }) },
                    ]),
                    // El panel de la plataforma para quien la administra y no tiene un negocio propio (0.84.0); si lo tiene, abre en él.
                    ...withFeatureTexts('platform', [{ path: '/plataforma', lazy: async () => ({ Component: (await import('@/features/platform/PlatformEntry')).PlatformEntry }) }]),
                    {
                        path: '/w/:workspaceId',
                        element: <WorkspaceLayout />,
                        children: [
                            {
                                // Si una pantalla falla, el error sale dentro del menú y se puede seguir a otra (0.59.0).
                                errorElement: <RouteErrorPage />,
                                children: [
                                    ...withFeatureTexts('home', [{ index: true, lazy: async () => ({ Component: (await import('@/features/home/HomePage')).HomePage }) }]),
                                    ...withFeatureTexts('sites', [
                                        { path: 'sitios', lazy: async () => ({ Component: (await import('@/features/sites/SitesPage')).SitesPage }) },
                                        { path: 'sitios/:siteId', lazy: async () => ({ Component: (await import('@/features/sites/SiteDetailPage')).SiteDetailPage }) },
                                    ]),
                                    ...withFeatureTexts('team', [{ path: 'equipo', lazy: async () => ({ Component: (await import('@/features/team/TeamPage')).TeamPage }) }]),
                                    ...withFeatureTexts('settings', [
                                        { path: 'ajustes', lazy: async () => ({ Component: (await import('@/features/settings/WorkspaceSettingsPage')).WorkspaceSettingsPage }) },
                                    ]),
                                    ...withFeatureTexts('audit', [{ path: 'auditoria', lazy: async () => ({ Component: (await import('@/features/audit/AuditPage')).AuditPage }) }]),
                                    ...moduleWorkspaceRoutes,
                                    { path: '*', element: <NotFoundPage /> },
                                ],
                            },
                        ],
                    },
                ],
            },
            { path: '/home', element: <Navigate to="/" replace /> },
            { path: '*', element: <NotFoundPage /> },
        ],
    },
]);
