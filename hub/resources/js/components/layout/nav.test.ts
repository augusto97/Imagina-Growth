import { describe, expect, it } from 'vitest';
import { moduleWorkspaceRoutes } from '@/app/modules';
import type { Ability } from '@/api/types';
import esCO from '@/locales/es-CO.json';
import sections from '@/locales/es-CO/sections.json';
import i18n from '@/lib/i18n';
import tools from '../../../../tests/fixtures/nav/tools.json';
import {
    activeChild,
    itemPurpose,
    itemUnlock,
    landingPath,
    sectionPurpose,
    textBusinessType,
    textKeys,
    flattenNav,
    freshTools,
    groupedItems,
    itemInUse,
    itemLock,
    locate,
    locatePage,
    menuItems,
    NAV_GROUPS,
    SECTIONS,
    sectionLock,
    sectionName,
    toolItems,
    visibleSections,
    type NavContext,
    type NavItem,
} from './nav';
import { workspacePaths } from './testRoutes';

const ALL: Ability[] = [
    'viewWorkspace',
    'viewDashboards',
    'manageWorkspace',
    'manageBilling',
    'manageMembers',
    'viewSites',
    'manageSites',
    'viewAllContacts',
    'viewAssignedContacts',
    'manageMarketing',
    'viewAuditLog',
    'useInbox',
    'useLeads',
    'manageApi',
];

const keys = (ctx: NavContext) => flattenNav(visibleSections(ctx)).map((i) => i.key);
const base = '/w/ws_1';
const item = (key: string): NavItem => {
    const found = SECTIONS.flatMap((s) => s.items).find((i) => i.key === key);
    if (!found) {
        throw new Error(key);
    }
    return found;
};

describe('secciones del menú (rediseño v2 §3, enfoque v3 §2)', () => {
    it('seis secciones con Conversaciones arriba, cada entrada con su nombre, su «para qué sirve» y un atajo único', () => {
        expect(SECTIONS.filter((s) => !s.admin).map((s) => s.key)).toEqual(['home', 'conversations', 'customers', 'results', 'strategies', 'settings']);
        const nav = esCO.nav as Record<string, unknown> & { sections: Record<string, string>; groups: Record<string, string> };
        for (const group of NAV_GROUPS) {
            expect(nav.groups[group], group).toBeTypeOf('string');
        }
        const purposes = sections.sections as unknown as Record<string, { purpose?: string }> & { items: Record<string, string> };
        for (const section of SECTIONS) {
            expect(nav.sections[section.key], section.key).toBeTypeOf('string');
            expect(purposes[section.key]?.purpose, section.key).toBeTypeOf('string');
            for (const entry of section.items) {
                expect(nav[entry.key], entry.key).toBeTypeOf('string');
                expect(purposes.items[entry.key], entry.key).toBeTypeOf('string');
                for (const child of entry.children ?? []) {
                    expect(nav[child.key], child.key).toBeTypeOf('string');
                }
            }
        }
        const shortcuts = flattenNav().flatMap((i) => (i.shortcut ? [i.shortcut] : []));
        expect(new Set(shortcuts).size).toBe(shortcuts.length);
    });

    it('las URL de siempre siguen y cada una cae en su sección', () => {
        const all = visibleSections({ abilities: [...ALL, 'viewAgency', 'platformAdmin'] });
        const where = (path: string) => {
            const loc = locate(all, `${base}${path}`, base);
            return loc ? `${loc.section.key}/${loc.item?.key ?? '-'}${loc.isDetail ? '+' : ''}` : null;
        };
        expect(where('')).toBe('home/-');
        expect(where('/estrategias')).toBe('strategies/-');
        expect(where('/clientes')).toBe('customers/-');
        expect(where('/contactos')).toBe('customers/contacts');
        expect(where('/contactos/ct_1')).toBe('customers/contacts+');
        expect(where('/contactos/importar')).toBe('customers/contacts+');
        expect(where('/segmentos/nuevo')).toBe('customers/segments+');
        expect(where('/bandeja')).toBe('conversations/inbox');
        expect(where('/bandeja/cv_1')).toBe('conversations/inbox+');
        expect(where('/comentarios')).toBe('conversations/comments');
        expect(where('/bandeja/agente')).toBe('conversations/agent');
        expect(where('/tableros')).toBe('conversations/boards');
        expect(where('/ventas-sin-cerrar')).toBe('conversations/lostSales');
        // «Cobros» (0.81.0) solo sale en el menú si el negocio cobra por enlace, y no es una sección aparte.
        const withCharges = (charges: boolean) => visibleSections({ abilities: ALL, connections: { site: 'none', channels: ['whatsapp'], charges } }).find((s) => s.key === 'conversations')?.items.map((i) => i.key) ?? [];
        expect(withCharges(true)).toContain('charges');
        expect(withCharges(false)).not.toContain('charges');
        // «Casos» (0.91.0) igual: desde el primero, con la página para recibirlos o si lo pidieron en sus ajustes, que son parte de él.
        const withCases = (cases: boolean) => {
            const ctx: NavContext = { abilities: ALL, connections: { site: 'none', channels: [], cases } };
            const visible = visibleSections(ctx);
            const at = (path: string) => locatePage(visible, ctx, `${base}${path}`, base);
            return { shown: visible.some((s) => s.items.some((i) => i.key === 'cases')), at: [at('/casos'), at('/casos/ajustes')].map((loc) => `${loc?.section.key}/${loc?.item?.key}${loc?.isDetail ? '+' : ''}`) };
        };
        // Quien llega desde el buscador antes del primero sabe igual en qué sección está.
        expect(withCases(true)).toEqual({ shown: true, at: ['conversations/cases', 'conversations/cases+'] });
        expect(withCases(false)).toEqual({ shown: false, at: ['conversations/cases', 'conversations/cases+'] });
        // Las herramientas de Mensajes y En tu web viven en Estrategias, con sus URL de siempre.
        expect(where('/flujos/fl_1')).toBe('strategies/flows+');
        expect(where('/campanas/calendario')).toBe('strategies/calendar');
        expect(where('/aprobar/apq_1')).toBe('strategies/campaigns+');
        expect(where('/canales/plantillas-whatsapp')).toBe('strategies/templates');
        expect(where('/en-el-sitio/w_1')).toBe('strategies/onsite+');
        expect(where('/en-el-sitio/cotizador/qc_1')).toBe('strategies/quotes+');
        expect(where('/en-el-sitio/avisos')).toBe('strategies/watches');
        expect(where('/resenas')).toBe('strategies/reviews');
        expect(where('/analitica/embudo')).toBe('results/analytics+');
        expect(where('/inteligencia/predicciones')).toBe('results/predictions');
        expect(where('/inteligencia/preguntale')).toBe('results/intelligence+');
        expect(where('/reportes')).toBe('results/reports');
        expect(where('/sitios/st_1')).toBe('settings/connections+');
        expect(where('/canales')).toBe('settings/connections');
        expect(where('/contactos-x')).toBeNull();
        expect(where('/estrategias/carritos')).toBe('strategies/-');
    });

    it('sin datos del plan ni del sitio muestra todo lo que el rol permite, sin candados', () => {
        const ctx: NavContext = { abilities: ALL };
        const all = keys(ctx);
        expect(all).toContain('loyalty');
        expect(all).toContain('leads');
        expect(all).toContain('quotes');
        expect(all).not.toContain('agency');
        expect(all).not.toContain('platform');
        expect(SECTIONS.flatMap((s) => s.items).every((i) => itemLock(i, ctx) === null)).toBe(true);
    });

    it('lo que está fuera del plan no se oculta: lleva candado con el plan que lo incluye', () => {
        const ctx: NavContext = { abilities: ALL, modules: ['onsite', 'reviews', 'ai'], upgradePlans: { loyalty: 'Tienda · Crece' } };
        const visible = keys(ctx);
        for (const shown of ['inbox', 'loyalty', 'referrals', 'leads', 'agenda', 'quotes', 'onsite', 'flows']) {
            expect(visible).toContain(shown);
        }
        expect(itemLock(item('loyalty'), ctx)).toEqual({ kind: 'plan', module: 'loyalty', plan: 'Tienda · Crece' });
        expect(itemLock(item('inbox'), ctx)).toEqual({ kind: 'plan', module: 'inbox', plan: null });
        expect(itemLock(item('onsite'), ctx)).toBeNull();
        expect(itemLock(item('flows'), ctx)).toBeNull();
    });

    it('sin web conectada, lo que depende de ella enseña qué falta; una web que se desconectó conserva sus datos', () => {
        const none: NavContext = { abilities: ALL, connections: { site: 'none', channels: [] } };
        expect(itemLock(item('analytics'), none)).toEqual({ kind: 'site', state: 'none' });
        expect(itemLock(item('contacts'), none)).toBeNull();
        expect(itemLock(item('inbox'), none)).toEqual({ kind: 'channel' });
        expect(itemLock(item('analytics'), { ...none, connections: { site: 'pending', channels: [] } })).toEqual({ kind: 'site', state: 'pending' });
        expect(itemLock(item('analytics'), { ...none, connections: { site: 'disconnected', channels: [] } })).toBeNull();
        // El correo no conversa en la bandeja; WhatsApp sí.
        expect(itemLock(item('inbox'), { ...none, connections: { site: 'connected', channels: ['email'] } })).toEqual({ kind: 'channel' });
        expect(itemLock(item('inbox'), { ...none, connections: { site: 'connected', channels: ['whatsapp'] } })).toBeNull();
        // Las encuestas de un negocio de servicios no necesitan la web (0.78.0); las reseñas de una tienda sí.
        expect(itemLock(item('reviews'), { ...none, businessType: 'services' })).toBeNull();
        expect(itemLock(item('reviews'), { ...none, businessType: 'store' })).toEqual({ kind: 'site', state: 'none' });
        // El plan se resuelve primero.
        expect(itemLock(item('loyalty'), { ...none, modules: [] })?.kind).toBe('plan');
    });

    // La línea de código (0.95.0): Shopify, Wix y las demás no mandan pedidos, así que lo que vive de ellos no se ofrece.
    const LINE: NonNullable<NavContext['capabilities']>['can'] = ['widgets', 'visits', 'product_feed'];
    const NEEDS_PLUGIN = ['predictions', 'survey', 'todayStore', 'recommendations', 'watches', 'banners', 'loyalty', 'referrals'];

    it('una tienda en Shopify no ve lo que depende de los pedidos, y sí «Hoy» con sus leads', () => {
        for (const businessType of [null, 'store', 'both'] as const) {
            const shop = keys({ abilities: ALL, businessType, capabilities: { store: true, services: false, can: LINE, orders: false } });
            for (const hidden of NEEDS_PLUGIN) {
                expect(shop, `${businessType} ${hidden}`).not.toContain(hidden);
            }
            for (const shown of ['today', 'leads', 'inbox', 'agent', 'onsite', 'flows', 'campaigns', 'analytics', 'reviews', 'insights']) {
                expect(shop, `${businessType} ${shown}`).toContain(shown);
            }
        }
        // Una tienda de siempre no cambia, ni un negocio del que todavía no se sabe.
        const woo = keys({ abilities: ALL, businessType: 'store', capabilities: { store: true, services: false, can: [...LINE, 'orders', 'coupons', 'loyalty', 'product_page', 'restock'], orders: true } });
        expect(woo).toEqual(expect.arrayContaining(NEEDS_PLUGIN));
        expect(woo).not.toContain('today');
        expect(keys({ abilities: ALL, businessType: 'store', capabilities: { store: null, services: null, can: null, orders: null } })).toEqual(expect.arrayContaining(NEEDS_PLUGIN));
    });

    it('en su URL dice que hace falta el plugin antes que el plan, y lo que el negocio ya usa sigue abierto', () => {
        const shop: NavContext = { abilities: ALL, businessType: 'store', modules: [], capabilities: { store: true, services: false, can: LINE, orders: false }, connections: { site: 'connected', channels: [] } };
        expect(itemLock(item('loyalty'), shop)).toEqual({ kind: 'web' });
        expect(itemLock(item('predictions'), shop)).toEqual({ kind: 'web' });
        expect(itemLock(item('onsite'), shop)).toEqual({ kind: 'plan', module: 'onsite', plan: null });
        // Se cambió de WooCommerce a Shopify con sus puntos andando: la gente tiene saldo, y su pantalla sigue ahí.
        const moved: NavContext = { ...shop, modules: ['loyalty'], inUse: ['loyalty'] };
        expect(keys(moved)).toContain('loyalty');
        expect(itemLock(item('loyalty'), moved)).toBeNull();
        // Con pedidos de antes o por la API, lo que sale de los pedidos también.
        const withOrders: NavContext = { ...shop, capabilities: { store: true, services: false, can: LINE, orders: true } };
        expect(keys(withOrders)).toEqual(expect.arrayContaining(['predictions', 'todayStore', 'survey']));
        // Fijada en el menú, no desaparece: explica por qué.
        const pinned: NavContext = { ...shop, pins: ['watches'] };
        expect(keys(pinned)).toContain('watches');
        expect(itemLock(item('watches'), pinned)).toEqual({ kind: 'web' });
    });

    it('la sección lleva la marca solo si todas sus entradas esperan lo mismo', () => {
        const ctx: NavContext = { abilities: ALL, connections: { site: 'none', channels: [] } };
        const list = visibleSections(ctx);
        const lockOf = (key: string) => {
            const section = list.find((s) => s.key === key);
            if (!section) {
                throw new Error(key);
            }
            return sectionLock(section, ctx);
        };
        // Estrategias tiene captación que no necesita la web (páginas de captura, QR de WhatsApp, leads de anuncios).
        expect(lockOf('strategies')).toBeNull();
        expect(itemLock(item('capturePages'), ctx)).toBeNull();
        expect(itemLock(item('onsite'), ctx)).toEqual({ kind: 'site', state: 'none' });
        expect(lockOf('results')).toEqual({ kind: 'site', state: 'none' });
        expect(lockOf('conversations')).toEqual({ kind: 'channel' });
        expect(lockOf('customers')).toBeNull();
        expect(lockOf('home')).toBeNull();
    });

    it('una tienda sin servicios ve el embudo (Leads) pero no agenda ni cotizador; un sitio sin WooCommerce no ve lo exclusivo de tiendas', () => {
        const store = keys({ abilities: ALL, capabilities: { store: true, services: false } });
        expect(store).toContain('loyalty');
        expect(store).toContain('leads');
        expect(store).not.toContain('agenda');
        expect(store).not.toContain('quotes');
        const services = keys({ abilities: ALL, capabilities: { store: false, services: true } });
        expect(services).not.toContain('loyalty');
        expect(services).not.toContain('referrals');
        expect(services).not.toContain('recommendations');
        expect(services).toContain('reviews');
        expect(services).toContain('leads');
    });

    it('un administrador que no paga ve «Plan y facturación» en Ajustes (0.81.0); marketing, no', () => {
        const settings = (abilities: Ability[]) => visibleSections({ abilities }).find((s) => s.key === 'settings')?.items.map((i) => i.key) ?? [];
        expect(settings(['viewWorkspace', 'viewDashboards', 'manageWorkspace'])).toEqual(expect.arrayContaining(['billing', 'consumption']));
        expect(settings(['viewWorkspace', 'viewDashboards', 'manageMarketing'])).not.toContain('billing');
    });

    it('quita las secciones que quedan vacías para el rol', () => {
        const agent: Ability[] = ['viewWorkspace', 'viewAssignedContacts', 'useInbox', 'useLeads'];
        const list = visibleSections({ abilities: agent, modules: ['inbox'], capabilities: { store: true, services: false } });
        expect(list.map((s) => s.key)).toEqual(['conversations', 'customers', 'settings']);
    });


    it('Conexiones es una sola pantalla: sin pantallas hermanas (tu web y los canales son tarjetas)', () => {
        const connections = item('connections');
        expect(connections.children).toBeUndefined();
        expect(activeChild(connections, `${base}/conexiones`, base)).toBeNull();
    });

    it('el tipo de negocio decide por encima de los sitios: un negocio sin tienda no ve carritos, pedidos ni catálogo', () => {
        // Un consultorio que vende bonos con WooCommerce: los sitios dicen tienda, el negocio dice servicios.
        const services = keys({ abilities: ALL, businessType: 'services', capabilities: { store: true, services: false } });
        for (const hidden of ['loyalty', 'referrals', 'recommendations', 'watches', 'banners']) {
            expect(services).not.toContain(hidden);
        }
        expect(services).toContain('leads');
        const store = keys({ abilities: ALL, businessType: 'store', capabilities: { store: null, services: null } });
        expect(store).toContain('loyalty');
        expect(store).toContain('leads');
        expect(store).not.toContain('agenda');
        const both = keys({ abilities: ALL, businessType: 'both' });
        expect(both).toContain('loyalty');
        expect(both).toContain('agenda');
    });

    it('una pantalla fuera del menú se ubica por su entrada, no por la carpeta (el cotizador en una tienda, E21)', () => {
        const base = '/w/ws_1';
        const ctx: NavContext = { abilities: ALL, businessType: 'store' };
        const visible = visibleSections(ctx);
        // Sin el cotizador en el menú, la URL caía en «Popups y formularios».
        expect(locate(visible, `${base}/en-el-sitio/cotizador`, base)?.item?.key).not.toBe('quotes');
        const page = locatePage(visible, ctx, `${base}/en-el-sitio/cotizador`, base);
        expect(page?.item?.key).toBe('quotes');
        // La sección es la del menú: su subnavegación no muestra lo que no aplica a una tienda.
        expect(page?.section.items.some((i) => i.key === 'quotes')).toBe(false);
        expect(locatePage(visible, ctx, `${base}/en-el-sitio/popups`, base)?.item?.key).toBe(locate(visible, `${base}/en-el-sitio/popups`, base)?.item?.key);
        // Lo que el rol no puede abrir no se ubica.
        const seller: NavContext = { abilities: ['viewWorkspace', 'useInbox'], businessType: 'store' };
        expect(locatePage(visibleSections(seller), seller, `${base}/en-el-sitio/cotizador`, base)?.item?.key).not.toBe('quotes');
    });

    it('«Crear con IA» no es una entrada del menú, pero su página se ubica en Plantillas (0.34.0, M13)', () => {
        const ctx: NavContext = { abilities: ALL, businessType: 'store', modules: null };
        expect(SECTIONS.flatMap((s) => s.items).some((i) => i.key === 'copilot' || i.to === 'copiloto')).toBe(false);
        expect(toolItems().map((i) => i.key)).not.toContain('copilot');
        const page = locatePage(visibleSections(ctx), ctx, `${base}/copiloto`, base);
        expect(page?.item?.key).toBe('templates');
        // Se abre desde Plantillas, pero no es Plantillas: el menú no la marca como la actual (0.59.0).
        expect(page?.opened?.key).toBe('copilot');
        expect(locatePage(visibleSections(ctx), ctx, `${base}/plantillas`, base)?.opened).toBeUndefined();
        expect(locatePage(visibleSections(ctx), ctx, `${base}/canales/plantillas-whatsapp`, base)?.opened).toBeUndefined();
    });

    it('la sección de clientes usa la palabra de la vertical', () => {
        expect(sectionName(i18n.t, 'customers', 'health')).toBe('Pacientes');
        expect(sectionName(i18n.t, 'customers', 'education')).toBe('Estudiantes');
        expect(sectionName(i18n.t, 'customers', 'store')).toBe('Clientes');
        expect(sectionName(i18n.t, 'customers', null)).toBe('Clientes');
        expect(sectionName(i18n.t, 'strategies', 'health')).toBe('Estrategias');
    });
});

describe('lo que no se usa no aparece (enfoque v3 §3)', () => {
    const ctx = (inUse: string[] | null, pins: string[] = []): NavContext => ({ abilities: ALL, inUse, pins });
    const strategies = SECTIONS.find((s) => s.key === 'strategies');
    if (!strategies) {
        throw new Error('strategies');
    }

    it('las herramientas de Estrategias son las mismas del hub (NavTools::KEYS), en el mismo orden y grupos', () => {
        expect(toolItems().map((i) => i.key)).toEqual(tools.tools);
        for (const group of NAV_GROUPS) {
            expect(
                toolItems()
                    .filter((i) => i.group === group)
                    .map((i) => i.key),
                group,
            ).toEqual(tools.groups[group]);
        }
        // Solo Estrategias tiene herramientas; las demás secciones no se esconden.
        expect(SECTIONS.filter((s) => s.key !== 'strategies').flatMap((s) => s.items.filter((i) => i.group !== undefined))).toEqual([]);
    });

    it('una herramienta sale si se usa o la persona la fijó; sin el dato, salen todas', () => {
        expect(itemInUse(item('flows'), ctx(['flows']))).toBe(true);
        expect(itemInUse(item('campaigns'), ctx(['flows']))).toBe(false);
        expect(itemInUse(item('campaigns'), ctx(['flows'], ['campaigns']))).toBe(true);
        expect(itemInUse(item('campaigns'), ctx(null))).toBe(true);
        // Lo que no es herramienta nunca se esconde por esto.
        expect(itemInUse(item('contacts'), ctx([]))).toBe(true);
        expect(itemInUse(item('inbox'), ctx([]))).toBe(true);
    });

    it('el menú muestra lo que se usa, lo fijado y la herramienta abierta, por grupo', () => {
        const shown = menuItems(strategies, ctx(['flows', 'reviews'], ['whatsappLinks']), 'banners').map((i) => i.key);
        expect(shown).toEqual(['flows', 'whatsappLinks', 'banners', 'reviews']);
        expect(groupedItems(menuItems(strategies, ctx(['flows', 'reviews'], ['whatsappLinks']))).map((g) => [g.group, g.items.map((i) => i.key)])).toEqual([
            ['messages', ['flows']],
            ['capture', ['whatsappLinks']],
            ['loyalty', ['reviews']],
        ]);
        expect(menuItems(strategies, ctx([]))).toEqual([]);
        // Todas siguen en ⌘K y en los atajos «g x» (visibleSections no las esconde).
        expect(keys(ctx([]))).toContain('flows');
        expect(keys(ctx([]))).toContain('reviews');
    });

    it('el punto de «nuevo»: la primera vez nada es nuevo; lo que aparece después sí, hasta abrirlo', () => {
        expect(freshTools(['flows'], null)).toEqual({ fresh: [], seen: ['flows'] });
        expect(freshTools(['flows', 'reviews'], ['flows'])).toEqual({ fresh: ['reviews'], seen: ['flows'] });
        expect(freshTools(['flows', 'reviews'], ['flows'], 'reviews')).toEqual({ fresh: [], seen: ['flows', 'reviews'] });
        // Lo que deja de salir se olvida: si vuelve, es nuevo otra vez.
        expect(freshTools(['reviews'], ['flows', 'reviews'])).toEqual({ fresh: [], seen: ['reviews'] });
        expect(freshTools(['flows', 'reviews'], ['reviews'])).toEqual({ fresh: ['flows'], seen: ['reviews'] });
    });
});

describe('toda ruta abre su grupo en el menú (0.59.0)', () => {
    it('cada pantalla de un módulo se ubica en una sección, también la que no sale en el menú de ese negocio', () => {
        const base = '/w/ws_1';
        // Las que solo redirigen a otra pantalla.
        const redirects = new Set(['mensajes', 'en-tu-web']);
        const paths = [...new Set(workspacePaths(moduleWorkspaceRoutes))].filter((p) => p !== '' && p !== '*' && !redirects.has(p));
        expect(paths).toContain('leads-de-anuncios');
        for (const businessType of ['store', 'services', 'both'] as const) {
            const ctx: NavContext = { abilities: [...ALL, 'useAi', 'manageServices', 'viewAgency', 'platformAdmin'], businessType };
            const visible = visibleSections(ctx);
            for (const path of paths) {
                const url = `${base}/${path.replace(/:[A-Za-z]+/g, 'x_1')}`;
                const page = locatePage(visible, ctx, url, base);
                expect(page, `${businessType} ${path}`).not.toBeNull();
                expect(visible.some((s) => s.key === page?.section.key), `${businessType} ${path}`).toBe(true);
            }
        }
        // Leads de anuncios en una tienda: no sale en el menú, pero su ruta abre Estrategias.
        const store: NavContext = { abilities: ALL, businessType: 'store' };
        expect(locate(visibleSections(store), `${base}/leads-de-anuncios`, base)).toBeNull();
        expect(locatePage(visibleSections(store), store, `${base}/leads-de-anuncios`, base)?.section.key).toBe('strategies');
    });
});

describe('los textos siguen el tipo de negocio (0.59.0)', () => {
    it('busca la variante de la vertical, luego la del tipo de negocio y al final la de siempre', () => {
        expect(textKeys('sections.items.contacts', 'health', 'services')).toEqual(['sections.items.contacts_health', 'sections.items.contacts_services', 'sections.items.contacts']);
        expect(textKeys('sections.items.contacts', null, 'store')).toEqual(['sections.items.contacts']);
        expect(textBusinessType({ businessType: null, capabilities: { store: false, services: true } })).toBe('services');
        expect(textBusinessType({ businessType: 'both', capabilities: { store: false, services: true } })).toBe('both');
    });

    it('una clínica no lee «te compraron» en Personas, sino quién le escribió o agendó; una tienda sí', () => {
        const clinic = { vertical: 'health', businessType: 'services' as const, capabilities: null };
        const store = { vertical: 'store', businessType: 'store' as const, capabilities: null };
        expect(itemPurpose(i18n.t, 'contacts', store)).toContain('te compraron');
        expect(itemPurpose(i18n.t, 'contacts', clinic)).toContain('agendaron');
        expect(itemPurpose(i18n.t, 'contacts', { vertical: null, businessType: null, capabilities: { store: false, services: true } })).not.toMatch(/tienda|compraron/);
        // Sin variante propia, el texto de siempre.
        expect(itemPurpose(i18n.t, 'boards', clinic)).toBe(itemPurpose(i18n.t, 'boards', store));
        expect(itemUnlock(i18n.t, 'reviews', clinic)).not.toContain('tienda');
        expect(itemUnlock(i18n.t, 'boards', clinic)).toBe(itemPurpose(i18n.t, 'boards', clinic));
        // La sección: la vertical primero; sin ella, el tipo de negocio.
        expect(sectionPurpose(i18n.t, 'customers', 'health', 'services')).toBe('Quién te visita, quién no ha vuelto y a quién toca llamar');
        expect(sectionPurpose(i18n.t, 'customers', null, 'services')).toContain('contrata');
        expect(sectionPurpose(i18n.t, 'customers', null, 'store')).toContain('te compra');
    });

    it('ninguna entrada que ve un negocio de servicios habla de su tienda', () => {
        const ctx: NavContext = { abilities: ALL, businessType: 'services', vertical: null };
        for (const entry of flattenNav(visibleSections(ctx))) {
            if ('items' in entry) continue;
            expect(itemPurpose(i18n.t, entry.key, ctx), entry.key).not.toMatch(/tu tienda/);
            expect(itemUnlock(i18n.t, entry.key, ctx), entry.key).not.toMatch(/tu tienda/);
        }
    });
});

describe('a dónde entra cada perfil (0.68.0)', () => {
    it('con el Inicio a la vista, entra al Inicio', () => {
        expect(landingPath(base, { abilities: ALL })).toBe(base);
    });

    it('sin el Inicio (un agente), entra a su primera sección', () => {
        const agent: NavContext = { abilities: ['viewWorkspace', 'viewAssignedContacts', 'useInbox'] };
        const target = landingPath(base, agent);
        expect(target).not.toBe(base);
        expect(target.startsWith(`${base}/`)).toBe(true);
        expect(target).toContain('bandeja');
    });

    it('sin ninguna sección a la vista, se queda en la base', () => {
        expect(landingPath(base, { abilities: [] })).toBe(base);
    });
});
