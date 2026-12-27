import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { moduleWorkspaceRoutes } from '@/app/modules';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { locatePage, navContext, SECTIONS, visibleSections } from './nav';
import { SectionNav, SectionNavIcons, SectionNavTree } from './SectionNav';
import { workspacePaths } from './testRoutes';

/*
 * La fila de secciones (celular, tableta y barra contraída) y la subnavegación de la barra lateral dicen siempre dónde está la
 * persona (0.84.0): la pantalla abierta sale marcada aunque no esté en el menú de ese negocio o no se use, y es la única.
 */

const abilities: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageWorkspace', 'manageMembers', 'viewAllContacts', 'viewAssignedContacts', 'manageMarketing', 'viewAuditLog', 'useInbox', 'useLeads', 'manageApi'];
const base = '/w/ws_1';

function show(path: string, over: Partial<Workspace>, kind: 'row' | 'tree' | 'icons' = 'row') {
    const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', locale: 'es-CO', currency: 'COP', abilities, in_use: [], nav_pins: [], ...over } as unknown as Workspace;
    const ctx = navContext(workspace);
    const [pathname = '', search = ''] = path.split('?');
    const page = locatePage(visibleSections(ctx), ctx, `${base}${pathname === '' ? '' : '/'}${pathname}`, base);
    if (!page || page.section.items.length === 0) return null;
    const Nav = kind === 'row' ? SectionNav : kind === 'tree' ? SectionNavTree : SectionNavIcons;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[`${base}/${pathname}${search ? `?${search}` : ''}`]}>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as never }}>
                        <Nav section={page.section} location={page} base={base} ctx={ctx} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return screen.getAllByRole('link').filter((a) => a.hasAttribute('aria-current'));
}

afterEach(() => {
    cleanup();
    localStorage.clear();
});

/** Las rutas de `nav.ts` (entradas, las que también son suyas y las que se abren desde ellas) y las de los módulos, con sus detalles. */
const fromNav = SECTIONS.filter((s) => s.items.length > 0).flatMap((s) => [s.to, ...s.items.flatMap((i) => [i.to, ...(i.also ?? []), ...(i.opens ?? []).map((o) => o.to)])]);
const routes = [...new Set([...fromNav, ...workspacePaths(moduleWorkspaceRoutes).map((p) => p.replace(/:[A-Za-z]+/g, 'x_1'))])].filter((p) => p !== '' && !['*', 'mensajes', 'en-tu-web'].includes(p));

describe('siempre hay una sola pestaña marcada', () => {
    it('en cada ruta del menú y de los módulos, para una tienda, un negocio de servicios y los dos', () => {
        expect(routes.length).toBeGreaterThan(50);
        const wrong: string[] = [];
        let seen = 0;
        for (const business_type of ['store', 'services', 'both'] as const) {
            for (const path of routes) {
                const current = show(path, { business_type });
                cleanup();
                if (current === null) continue;
                seen++;
                if (current.length !== 1) wrong.push(`${business_type} ${path}: ${current.length === 0 ? 'ninguna' : current.map((a) => a.textContent).join(' y ')}`);
            }
        }
        expect(wrong).toEqual([]);
        expect(seen).toBeGreaterThan(150);
        // Más de 200 pantallas: con el computador ocupado tarda más de los 5 segundos de siempre.
    }, 30_000);

    it.each([
        // Los que vio la revisión, en un negocio de servicios que no usa nada de eso.
        ['cobros', 'Todos los cobros'],
        ['cobros/banco', 'Avisos del banco'],
        ['encuesta', '¿Cómo nos conociste?'],
        ['en-el-sitio/avisos', 'Avisos de stock y precio'],
        ['fidelizacion', 'Puntos y recompensas'],
        ['referidos', 'Referidos y afiliados'],
        // Una subpantalla marca a su madre.
        ['inteligencia/predicciones', 'Tus datos con IA'],
        // «Crear con IA» se abre desde Plantillas y no es Plantillas: sale con su nombre mientras está abierta.
        ['copiloto', 'Crear con IA'],
        ['clientes', 'Resumen'],
        ['estrategias?vista=herramientas', 'Todas las herramientas'],
    ])('%s marca «%s»', (path, name) => {
        expect(show(path, { business_type: 'services' })?.map((a) => a.textContent)).toEqual([name]);
    });

    it('en una tienda, «Predicciones» es su propia pestaña', () => {
        expect(show('inteligencia/predicciones', { business_type: 'store' })?.map((a) => a.textContent)).toEqual(['Predicciones']);
    });

    it('la abierta sale en su lugar de siempre, no al final', () => {
        show('cobros', { business_type: 'services' });
        const names = screen.getAllByRole('link').map((a) => a.textContent);
        // Con su hermana, «Avisos del banco» (0.96.0), en medio.
        expect(names.indexOf('Todos los cobros')).toBe(names.indexOf('Comentarios') - 2);
    });

    it('en la barra lateral también, y lo que no aplica al negocio no se ofrece fijar', () => {
        expect(show('fidelizacion', { business_type: 'services' }, 'tree')?.map((a) => a.textContent)).toEqual(['Puntos y recompensas']);
        const tree = screen.getByRole('group', { name: 'Secciones de Estrategias' });
        expect(within(tree).getByRole('list', { name: 'Fidelizar y reputación' })).toBeInTheDocument();
        expect(within(tree).queryByRole('button', { name: /Fijar en el menú/ })).not.toBeInTheDocument();
        cleanup();
        expect(show('copiloto', { business_type: 'services' }, 'tree')?.map((a) => a.textContent)).toEqual(['Crear con IA']);
        cleanup();
        expect(show('cobros', { business_type: 'services' }, 'icons')?.map((a) => a.getAttribute('aria-label'))).toEqual(['Cobros']);
    });
});
