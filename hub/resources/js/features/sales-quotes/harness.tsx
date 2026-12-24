import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, type RouteObject, RouterProvider } from 'react-router';
import { vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import * as http from '@/lib/api';
import { me, workspace } from './fixtures';

/* Lo que comparten las pruebas de las pantallas de las cotizaciones: un hub de mentira, el tamaño de la pantalla y el marco del negocio. */

export interface Call {
    method: string;
    /** Después de `/api/w/ws_1/`, sin los filtros. */
    path: string;
    query: URLSearchParams;
    body: Record<string, unknown>;
}

type Answer = (call: Call) => unknown;

/** Contesta por «MÉTODO ruta». Devolver un `Error` es que el hub dijo que no. Lo que no se esperaba falla con su nombre. */
export function fakeHub(answers: Record<string, Answer>): { calls: Call[]; of: (key: string) => Call[]; set: (key: string, answer: Answer) => void } {
    const calls: Call[] = [];
    const known = { ...answers };
    const run = (method: string, url: string, body: unknown): Promise<unknown> => {
        const [path = '', query = ''] = url.replace(/^.*\/w\/ws_1\//, '').split('?');
        const call: Call = { method, path, query: new URLSearchParams(query), body: (body ?? {}) as Record<string, unknown> };
        calls.push(call);
        const answer = known[`${method} ${path}`];
        if (answer === undefined) return Promise.reject(new Error(`Nadie contesta ${method} ${path}`));
        const said = answer(call);
        return said instanceof Error ? Promise.reject(said) : Promise.resolve(said);
    };
    vi.spyOn(http.api, 'get').mockImplementation(((url: string) => run('GET', url, null)) as typeof http.api.get);
    vi.spyOn(http.api, 'post').mockImplementation(((url: string, body: unknown) => run('POST', url, body)) as typeof http.api.post);
    vi.spyOn(http.api, 'put').mockImplementation(((url: string, body: unknown) => run('PUT', url, body)) as typeof http.api.put);
    vi.spyOn(http.api, 'delete').mockImplementation(((url: string) => run('DELETE', url, null)) as typeof http.api.delete);
    vi.spyOn(http, 'apiRequest').mockImplementation(((url: string, o: http.RequestOptions = {}) => run(o.method ?? 'GET', url, o.body)) as typeof http.apiRequest);
    return {
        calls,
        of: (key) => calls.filter((c) => `${c.method} ${c.path}` === key),
        set: (key, answer) => {
            known[key] = answer;
        },
    };
}

/** El hub dijo que no, con lo que manda para arreglarlo. */
export const refuse = (status: number, message: string, body: Record<string, unknown> = {}, fields: Record<string, string> = {}): http.ApiError => new http.ApiError(status, status === 422 ? 'validation' : status === 409 ? 'conflict' : 'unknown', message, fields, body);

/** En un celular: los renglones son tarjetas que se abren abajo. */
export function onPhone(): void {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
}

/** Una pantalla del negocio. `at`: en qué dirección. Devuelve el enrutador para mirar a dónde llevó algo. */
export function show(node: ReactNode, { at = '/w/ws_1/leads', ws = {}, routes = [] }: { at?: string; ws?: Partial<Workspace>; routes?: RouteObject[] } = {}) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const here = { ...workspace, ...ws } as Workspace;
    const page = (
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: here, me: { user: me, workspaces: [here] } as never }}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>
    );
    const router = createMemoryRouter([...routes, { path: '*', element: page }], { initialEntries: [at] });
    return { ...render(<RouterProvider router={router} />), router, client };
}
