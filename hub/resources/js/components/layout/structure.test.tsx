import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { Mail } from 'lucide-react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { AccountFrame } from '@/features/account/AccountFrame';
import { AuthLayout } from '@/features/auth/AuthLayout';
import { ReachBar } from '@/features/segments/SegmentPeek';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { focusMain } from '@/lib/focus';
import '@/lib/i18n';
import { NotFoundPage } from './ErrorPages';
import { StandalonePage } from './StandalonePage';

beforeEach(() => vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('sin red')))));
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const show = (page: ReactNode, at = '/') =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[at]}>{page}</MemoryRouter>
        </QueryClientProvider>,
    );

const me = { user: { id: 'usr_1', name: 'Laura Ríos', email: 'laura@tienda.test' }, workspaces: [] } as unknown as Me;

/** El título de la pantalla, dentro de la única zona principal. */
const heading = (name: string) => within(screen.getByRole('main')).getByRole('heading', { level: 1, name });

describe('las pantallas fuera del panel', () => {
    it('entrar, tu cuenta y conectar: el título y lo que se hace van en la zona principal, y el logo arriba', () => {
        const { unmount } = show(
            <AuthLayout title="Inicia sesión" footer={<a href="/registro">Crea tu cuenta</a>}>
                <input aria-label="Correo" />
            </AuthLayout>,
        );
        expect(heading('Inicia sesión')).toBeInTheDocument();
        expect(within(screen.getByRole('main')).getByRole('link', { name: 'Crea tu cuenta' })).toBeInTheDocument();
        expect(within(screen.getByRole('banner')).getByText('Imagina Growth')).toBeInTheDocument();
        unmount();

        const account = show(
            <AccountFrame me={me} title="Mi cuenta" page="/cuenta" next="/">
                <p>Tus datos</p>
            </AccountFrame>,
        );
        expect(heading('Mi cuenta')).toBeInTheDocument();
        expect(within(screen.getByRole('banner')).getByRole('link', { name: 'Volver' })).toBeInTheDocument();
        account.unmount();

        show(
            <StandalonePage>
                <Card>
                    <CardHeader>
                        <CardTitle as="h1">Conectar tu tienda</CardTitle>
                    </CardHeader>
                </Card>
            </StandalonePage>,
        );
        expect(heading('Conectar tu tienda')).toBeInTheDocument();
    });

    it('una dirección que no existe también, y al cerrar un diálogo el foco encuentra a dónde volver', () => {
        show(<NotFoundPage />, '/noexiste');
        focusMain();
        expect(heading('No encontramos esta página')).toHaveFocus();
    });

    it('ninguna se queda sin su marco', () => {
        const pages = import.meta.glob<string>(['/resources/js/features/**/*.tsx'], { query: '?raw', import: 'default', eager: true });
        const router = Object.values(import.meta.glob<string>('/resources/js/app/router.tsx', { query: '?raw', import: 'default', eager: true })).join('');
        const outside = [...router.matchAll(/path: '(\/[^']*)'.*?import\('@\/(features\/[^']+)'\)/g)].map(([, path, file]) => ({ path, file: `/resources/js/${file}.tsx` }));
        expect(outside.length).toBeGreaterThan(14);
        const bare = outside.filter(({ file }) => !/<(AuthLayout|AccountFrame|StandalonePage|OnboardingShell|main)\b/.test(pages[file] ?? ''));
        expect(bare).toEqual([]);
    });
});

it('una lista de datos se lee como lista: solo nombres y valores en cada fila, y nunca con otro papel', () => {
    const screens = import.meta.glob<string>(['/resources/js/{features,components}/**/*.tsx', '!**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });
    expect(Object.keys(screens).filter((file) => /<dl\b[^>]*\srole=/.test(screens[file] ?? ''))).toEqual([]);

    const workspace = { id: 'ws_1', locale: 'es-CO' } as unknown as Workspace;
    render(
        <WorkspaceContext.Provider value={{ workspace, me }}>
            <dl>
                <ReachBar icon={Mail} tone="igr:bg-info-icon" label="Correo" value={42} share={60} />
            </dl>
        </WorkspaceContext.Provider>,
    );
    const row = screen.getByText('Correo').closest('dl')?.firstElementChild;
    expect([...(row?.children ?? [])].map((node) => node.tagName)).toEqual(['DT', 'DD', 'DD']);
});

it('una gráfica escondida al lector de pantalla, que oye su tabla, tampoco se queda con el foco', () => {
    const screens = import.meta.glob<string>(['/resources/js/{features,components}/**/*.tsx', '!**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });
    const charts = Object.entries(screens).flatMap(([file, source]) =>
        [...source.matchAll(/aria-hidden(?:="true"|=\{true\})?>\s*<ResponsiveContainer[^>]*>\s*(<\w+Chart\b[^>]*>)/g)].map(([, chart]) => ({ file, chart })),
    );
    expect(charts.length).toBeGreaterThan(1);
    expect(charts.filter(({ chart }) => !chart?.includes('accessibilityLayer={false}'))).toEqual([]);
});

it('el título de una tarjeta va justo debajo del de la página', () => {
    render(<CardTitle>Tus negocios</CardTitle>);
    expect(screen.getByRole('heading', { level: 2, name: 'Tus negocios' })).toBeInTheDocument();
    cleanup();
    render(<CardTitle as="h3">Por servicio</CardTitle>);
    expect(screen.getByRole('heading', { level: 3, name: 'Por servicio' })).toBeInTheDocument();
});

it('una tabla a la vista es la compartida: se desliza con el teclado y dice que sigue', () => {
    const screens = import.meta.glob<string>(['/resources/js/features/**/*.tsx', '!**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });
    // El mes de la agenda es una cuadrícula que siempre cabe; el mapa de calor es de los resultados.
    const own = ['/agenda/CalendarSidebar.tsx', '/analytics/components/charts-lite.tsx'];
    const raw = Object.keys(screens).filter((file) => !own.some((name) => file.endsWith(name)) && /<table(?![^>]*igr:sr-only)/.test(screens[file] ?? ''));
    expect(raw).toEqual([]);
});

it('un enlace a un archivo propio (PDF, foto, copia) deja saber desde dónde se abre: sin eso el hub no reconoce la sesión', () => {
    const screens = import.meta.glob<string>(['/resources/js/{features,components}/**/*.tsx', '!**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });
    // Las direcciones propias se arman con el negocio: `informePdfUrl(workspace.id, …)`. Con `noreferrer`, Sanctum responde 401.
    const links = Object.entries(screens).flatMap(([file, source]) =>
        [...source.matchAll(/href=\{\w+\(workspace\.id\b/g)].map(({ index }) => ({ file, tag: source.slice(source.lastIndexOf('<', index), source.indexOf('<', index)) })),
    );
    expect(links.length).toBeGreaterThan(15);
    expect(links.filter(({ tag }) => tag.includes('noreferrer')).map(({ file }) => file)).toEqual([]);
});
