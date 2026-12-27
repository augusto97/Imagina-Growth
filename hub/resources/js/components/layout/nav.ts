import {
    BarChart3,
    Bell,
    Bot,
    Building2,
    Calculator,
    CalendarDays,
    CalendarHeart,
    ClipboardList,
    CreditCard,
    FileChartColumn,
    FileText,
    Gauge,
    Gift,
    HandCoins,
    Home,
    Inbox,
    LifeBuoy,
    Lightbulb,
    Link2,
    ListChecks,
    type LucideIcon,
    Megaphone,
    MessageCircleQuestion,
    MessageSquareHeart,
    MessageSquareQuote,
    MessagesSquare,
    MousePointerClick,
    PanelTop,
    RadioTower,
    Rocket,
    ServerCog,
    Settings2,
    Settings,
    Share2,
    Shapes,
    ShieldCheck,
    Smartphone,
    Sparkles,
    SquareKanban,
    Store,
    Target,
    TrendingUp,
    Users,
    UsersRound,
    WandSparkles,
    Webhook,
    Workflow,
    LineChart,
    LayoutTemplate,
    Magnet,
    QrCode,
} from 'lucide-react';
import type { TFunction } from 'i18next';
import type { Ability, PlanModule, SiteCan, Workspace, WorkspaceCapabilities, WorkspaceConnections } from '@/api/types';
import type { IconTone } from '@/components/ui/icon-tile';
import { websCan } from '@/lib/webs';

/*
 * Navegación del panel: seis secciones con nombre de resultado (0.15.0 «Enfoque», docs/diseno/enfoque-v3.md §2):
 * Inicio, Conversaciones, Clientes, Resultados, Estrategias y Configuración. La usan la barra lateral, el menú del
 * celular (que monta la misma barra), la subnavegación de cada sección (`SectionNav`), las páginas de entrada de cada
 * sección, la miga del `PageHeader`, la paleta ⌘K y los atajos «g x».
 *
 * Las URL de siempre no cambian: una sección agrupa rutas existentes y tiene su página de entrada (`to`), que
 * explica en tarjetas lo que hay dentro. El Inicio es una sola página (sin `items`); Estrategias y Resultados tienen
 * su propia página de entrada (el catálogo y el Resumen). Mensajes y En tu web dejaron de ser secciones: sus
 * herramientas viven en Estrategias, agrupadas por para qué sirven (`group`), y sus URL de entrada llevan a la pestaña
 * «Herramientas» del catálogo.
 *
 * Lo que no se usa no aparece (enfoque-v3.md §3): una herramienta de Estrategias sale en el menú solo si se usa, la
 * usa una estrategia o la persona la fijó (`itemInUse`, con `workspace.in_use` y `workspace.nav_pins` de /api/me). Las
 * demás siguen en el catálogo, en ⌘K, en los atajos y en su URL.
 *
 * Para agregar una pantalla:
 *   1. Agrega un NavItem en la sección que corresponda (en el orden en que debe salir en la subnavegación).
 *   2. Agrega su nombre en nav.<key> y su «para qué sirve» en sections.items.<key> (locales/es-CO).
 *   3. Si depende del plan, `module`; si solo aplica a tiendas o a servicios, `audience`; si pide un permiso,
 *      `ability`; si necesita la web o un canal conectado, `requires`. Fuera del plan o sin lo que necesita, la
 *      entrada NO se oculta: lleva un candado y la página muestra `LockedState` («bloqueos que enseñan»).
 *      Solo se ocultan lo que el rol no puede ver y lo que no aplica al tipo de negocio.
 *      Si depende de lo que manda una tienda con nuestro plugin (pedidos, puntos, la ficha del producto), `needs`: sin una web
 *      que lo pueda tampoco sale, y en su URL dice por qué (0.95.0).
 *   4. Si la pantalla vive en otra URL que debe contar como suya (Conexiones absorbe Sitios y Canales), `also`.
 *   `shortcut` es la tecla después de «g» (sin repetir).
 *   5. Una herramienta de Estrategias lleva `group` y su clave también en `NavTools::KEYS` del hub y en
 *      `tests/fixtures/nav/tools.json` (lo revisan las dos pruebas).
 */

/** Tiendas WooCommerce o negocios de servicios (leads, agenda, cotizador). */
export type NavAudience = 'store' | 'services';

/** Lo que una pantalla necesita para servir: la web conectada o un canal de conversación (WhatsApp, Messenger, Instagram). */
export type NavRequirement = 'site' | 'channel';

/** Los grupos de las herramientas de Estrategias, en su orden (enfoque-v3.md §2.1); su nombre va en nav.groups.<grupo>. */
export const NAV_GROUPS = ['messages', 'capture', 'sell', 'loyalty'] as const;
export type NavGroup = (typeof NAV_GROUPS)[number];

/** Una pantalla que se abre desde una entrada sin ser ella (`NavItem.opens`); su nombre va en nav.<key>. */
export interface NavOpened {
    key: string;
    to: string;
    icon: LucideIcon;
}

export interface NavItem {
    /** Nombre en nav.<key> y «para qué sirve» en sections.items.<key>. */
    key: string;
    /** Ruta relativa a /w/:workspaceId. */
    to: string;
    icon: LucideIcon;
    /** Color del mosaico del ícono en la página de entrada de la sección. */
    tone?: IconTone;
    ability?: Ability;
    /** Módulo del plan que la habilita (M21). */
    module?: PlanModule;
    /** Solo para tiendas (se oculta si el sitio no tiene WooCommerce) o solo para servicios. */
    audience?: NavAudience;
    /**
     * Lo que alguna de sus webs tiene que poder (0.95.0, `websCan`): en Shopify o Wix, con la línea de código, no hay pedidos ni puntos, y conectar otra vez
     * la misma web no lo arregla. Si el negocio ya la usa (la dejó andando antes de cambiar de web), sigue como estaba.
     */
    needs?: SiteCan;
    /** También para una tienda que no manda sus pedidos (0.95.0): ahí se vende conversando y lo que toca hoy son sus leads. */
    withoutOrders?: boolean;
    /** Requisitos verificables; sin ellos la página enseña qué falta en lugar de verse vacía. */
    requires?: NavRequirement[];
    /** La web solo hace falta para lo de la tienda: a un negocio de servicios no se le bloquea (encuestas, 0.78.0). */
    siteForStore?: boolean;
    /** Otras rutas que pertenecen a esta entrada. */
    also?: string[];
    /**
     * Pantallas que se abren desde esta entrada pero no son ella (0.59.0: «Crear con IA», `copiloto`, desde Plantillas):
     * despliegan la sección y la miga las ubica aquí, pero la entrada no se marca como la pantalla actual. Mientras están
     * abiertas salen a su lado con su propio nombre (nav.<key>), y son ellas las que se marcan (0.84.0).
     */
    opens?: NavOpened[];
    /**
     * La entrada que se marca en su lugar si esta no sale en el menú del negocio (0.84.0: «Predicciones» en uno de servicios
     * es parte de «Tus datos con IA»). Sin ella, la pantalla abierta sale en su lugar de siempre mientras la persona está ahí.
     */
    parent?: string;
    /**
     * Pantallas hermanas que la entrada agrupa (Conexiones: WhatsApp y anuncios, tu web, canales). Se muestran debajo de
     * la entrada cuando está activa; su nombre va en nav.<key>. Sus rutas deben estar en `to` o en `also`.
     */
    children?: { key: string; to: string }[];
    /** Tecla después de «g». */
    shortcut?: string;
    /**
     * Solo sale si el negocio la usa: «Cobros» (0.81.0), cuando hay una pasarela o algún enlace de pago; «Casos» (0.91.0), desde el primero, con
     * la página para recibirlos o si lo pidieron en sus ajustes.
     */
    onlyIf?: 'charges' | 'cases';
    /** Herramienta de Estrategias: el grupo de la subnavegación. Sale en el menú solo si se usa (`itemInUse`). */
    group?: NavGroup;
}

export interface NavSection {
    /** Nombre en nav.sections.<key> y «para qué sirve» en sections.<key>.purpose. */
    key: string;
    /** Página de entrada, relativa a /w/:workspaceId ('' = Inicio). */
    to: string;
    icon: LucideIcon;
    tone: IconTone;
    /** Permiso para ver la sección cuando no tiene entradas (Inicio, Estrategias). */
    ability?: Ability;
    /** Subnavegación; vacía = la sección es una sola página. */
    items: NavItem[];
    shortcut?: string;
    /** Agencia y plataforma: van aparte, al final del menú. */
    admin?: boolean;
    /** La página de entrada tiene detalles propios en su URL (`/estrategias/:clave` abre la hoja de una estrategia). */
    entryInside?: boolean;
    /**
     * La entrada a la que lleva la sección en el menú, en lugar de su página de entrada (0.25.1: Conversaciones abre la
     * bandeja, lo que más se usa). La página de entrada sigue en su URL. Ver `sectionLink`.
     */
    direct?: string;
}

export const SECTIONS: NavSection[] = [
    {
        key: 'home',
        to: '',
        icon: Home,
        tone: 'indigo',
        ability: 'viewDashboards',
        items: [],
        shortcut: 'h',
    },
    {
        key: 'conversations',
        to: 'conversaciones',
        icon: MessagesSquare,
        tone: 'emerald',
        direct: 'bandeja',
        items: [
            {
                key: 'inbox',
                to: 'bandeja',
                icon: Inbox,
                tone: 'emerald',
                ability: 'useInbox',
                module: 'inbox',
                requires: ['channel'],
                shortcut: 'b',
            },
            {
                key: 'agent',
                to: 'bandeja/agente',
                icon: Bot,
                tone: 'violet',
                ability: 'useInbox',
                module: 'ai_agent',
                requires: ['channel'],
            },
            {
                // Tableros con columnas propias (0.43.0): cada asesor arma los suyos; se mueven también desde el chat.
                key: 'boards',
                to: 'tableros',
                icon: SquareKanban,
                tone: 'sky',
                ability: 'useInbox',
                module: 'inbox',
                requires: ['channel'],
            },
            {
                // Ventas que se quedaron en los chats (0.50.0): cuánto valían, por qué y a quién escribirle.
                key: 'lostSales',
                to: 'ventas-sin-cerrar',
                icon: HandCoins,
                tone: 'amber',
                ability: 'viewAllContacts',
                module: 'inbox',
                requires: ['channel'],
            },
            {
                // Todos los enlaces de pago (0.81.0), también los de citas y los del agente: solo si el negocio usa cobros. Al lado, los
                // pagos que avisa el banco por correo (0.96.0).
                key: 'charges',
                to: 'cobros',
                also: ['cobros/banco'],
                children: [
                    { key: 'allCharges', to: 'cobros' },
                    { key: 'bankNotices', to: 'cobros/banco' },
                ],
                icon: CreditCard,
                tone: 'emerald',
                ability: 'useInbox',
                onlyIf: 'charges',
            },
            {
                // Quejas, devoluciones, garantías y solicitudes con número, fecha y responsable (0.91.0). No pide un canal: también llegan por su página.
                key: 'cases',
                to: 'casos',
                icon: LifeBuoy,
                tone: 'orange',
                ability: 'useInbox',
                module: 'inbox',
                onlyIf: 'cases',
            },
            {
                // Comentarios de Instagram y Facebook (0.53.0): verlos, contestarlos en público u ocultarlos y escribir por privado.
                key: 'comments',
                to: 'comentarios',
                icon: MessageSquareHeart,
                tone: 'violet',
                ability: 'useInbox',
                module: 'inbox',
                requires: ['channel'],
            },
        ],
    },
    {
        key: 'customers',
        to: 'clientes',
        icon: Users,
        tone: 'sky',
        items: [
            {
                key: 'contacts',
                to: 'contactos',
                icon: Users,
                tone: 'sky',
                ability: 'viewAssignedContacts',
                shortcut: 'c',
            },
            {
                key: 'segments',
                to: 'segmentos',
                icon: Shapes,
                tone: 'violet',
                ability: 'viewAllContacts',
                shortcut: 'n',
            },
            {
                key: 'today',
                to: 'hoy',
                icon: ListChecks,
                tone: 'amber',
                ability: 'useLeads',
                module: 'services',
                audience: 'services',
                withoutOrders: true,
                parent: 'todayStore',
                shortcut: 'y',
            },
            {
                // «Hoy» de la tienda (0.27.0, K4): a quién le tocaba volver a comprar y los VIP que se están yendo.
                key: 'todayStore',
                to: 'hoy/tienda',
                icon: ListChecks,
                tone: 'amber',
                ability: 'viewAllContacts',
                audience: 'store',
                needs: 'orders',
                parent: 'today',
            },
            {
                // El embudo es de todos (0.41.0): una tienda también sigue a sus posibles compradores. Lo decide el plan.
                key: 'leads',
                to: 'leads',
                icon: Target,
                tone: 'rose',
                ability: 'useLeads',
                module: 'services',
                shortcut: 'd',
            },
            {
                key: 'agenda',
                to: 'agenda',
                icon: CalendarDays,
                tone: 'teal',
                ability: 'useLeads',
                module: 'bookings',
                audience: 'services',
                shortcut: 'g',
            },
        ],
    },
    {
        key: 'results',
        to: 'resultados',
        icon: TrendingUp,
        tone: 'emerald',
        items: [
            {
                key: 'analytics',
                to: 'analitica',
                icon: BarChart3,
                tone: 'indigo',
                ability: 'viewDashboards',
                requires: ['site'],
                shortcut: 'a',
            },
            {
                key: 'reports',
                to: 'reportes',
                icon: FileChartColumn,
                tone: 'emerald',
                ability: 'viewDashboards',
                requires: ['site'],
                also: ['inteligencia/informes'],
                shortcut: 'o',
            },
            {
                key: 'insights',
                to: 'hallazgos',
                icon: Lightbulb,
                tone: 'amber',
                ability: 'viewDashboards',
                requires: ['site'],
                shortcut: 'i',
            },
            // Predicciones de compra (próxima compra, abandono, valor futuro) y la encuesta de la página de gracias: solo tiendas.
            {
                key: 'predictions',
                to: 'inteligencia/predicciones',
                icon: LineChart,
                tone: 'violet',
                ability: 'viewDashboards',
                audience: 'store',
                needs: 'orders',
                requires: ['site'],
                parent: 'intelligence',
            },
            {
                key: 'intelligence',
                to: 'inteligencia',
                icon: Sparkles,
                tone: 'indigo',
                ability: 'viewDashboards',
                requires: ['site'],
                shortcut: 'k',
            },
            {
                key: 'measurement',
                to: 'medicion',
                icon: RadioTower,
                tone: 'sky',
                ability: 'viewDashboards',
                requires: ['site'],
                shortcut: 'm',
            },
            {
                key: 'survey',
                to: 'encuesta',
                icon: MessageCircleQuestion,
                tone: 'rose',
                ability: 'viewDashboards',
                audience: 'store',
                needs: 'orders',
                requires: ['site'],
            },
        ],
    },
    {
        // El catálogo es la entrada (`/estrategias`, y `/estrategias/:clave` con la hoja abierta); debajo, las herramientas en uso.
        key: 'strategies',
        to: 'estrategias',
        icon: Rocket,
        tone: 'violet',
        ability: 'viewDashboards',
        shortcut: 'x',
        entryInside: true,
        items: [
            // Mensajes automáticos y campañas.
            {
                key: 'flows',
                to: 'flujos',
                icon: Workflow,
                tone: 'indigo',
                ability: 'viewDashboards',
                group: 'messages',
                shortcut: 'f',
            },
            {
                key: 'campaigns',
                to: 'campanas',
                also: ['aprobar'],
                icon: Megaphone,
                tone: 'orange',
                ability: 'viewDashboards',
                group: 'messages',
                shortcut: 'p',
            },
            {
                key: 'calendar',
                to: 'campanas/calendario',
                icon: CalendarHeart,
                tone: 'rose',
                ability: 'viewDashboards',
                group: 'messages',
            },
            {
                key: 'templates',
                to: 'plantillas',
                icon: FileText,
                tone: 'sky',
                ability: 'viewDashboards',
                // «Crear con IA» (`copiloto`) ya no es una entrada del menú (0.34.0, M13): se abre desde Plantillas y desde los botones de cada pantalla.
                also: ['canales/plantillas-whatsapp'],
                opens: [{ key: 'copilot', to: 'copiloto', icon: WandSparkles }],
                group: 'messages',
                shortcut: 't',
            },
            // Captar contactos. Sin web (rediseño v2 §11.3): páginas de captura, QR de WhatsApp y leads de anuncios no la necesitan.
            {
                key: 'onsite',
                to: 'en-el-sitio',
                icon: MousePointerClick,
                tone: 'teal',
                ability: 'viewDashboards',
                module: 'onsite',
                requires: ['site'],
                group: 'capture',
                shortcut: 'w',
            },
            {
                key: 'capturePages',
                to: 'paginas-de-captura',
                icon: LayoutTemplate,
                tone: 'violet',
                ability: 'viewDashboards',
                module: 'onsite',
                group: 'capture',
            },
            {
                key: 'whatsappLinks',
                to: 'whatsapp-qr',
                icon: QrCode,
                tone: 'emerald',
                ability: 'viewDashboards',
                module: 'onsite',
                group: 'capture',
            },
            {
                key: 'leadAds',
                to: 'leads-de-anuncios',
                icon: Magnet,
                tone: 'sky',
                ability: 'viewDashboards',
                module: 'services',
                audience: 'services',
                group: 'capture',
            },
            {
                key: 'quotes',
                to: 'en-el-sitio/cotizador',
                icon: Calculator,
                tone: 'emerald',
                ability: 'viewDashboards',
                module: 'quotes',
                audience: 'services',
                requires: ['site'],
                group: 'capture',
                shortcut: 'q',
            },
            // Vender más en tu web.
            {
                key: 'recommendations',
                to: 'en-el-sitio/recomendaciones',
                icon: Store,
                tone: 'indigo',
                ability: 'viewDashboards',
                audience: 'store',
                needs: 'product_page',
                requires: ['site'],
                group: 'sell',
            },
            {
                key: 'watches',
                to: 'en-el-sitio/avisos',
                icon: Bell,
                tone: 'orange',
                ability: 'viewDashboards',
                audience: 'store',
                needs: 'restock',
                requires: ['site'],
                group: 'sell',
            },
            {
                key: 'banners',
                to: 'en-el-sitio/banners',
                icon: PanelTop,
                tone: 'sky',
                ability: 'viewDashboards',
                audience: 'store',
                needs: 'product_page',
                requires: ['site'],
                group: 'sell',
            },
            // Fidelizar y reputación.
            {
                key: 'loyalty',
                to: 'fidelizacion',
                icon: Gift,
                tone: 'rose',
                ability: 'viewDashboards',
                module: 'loyalty',
                audience: 'store',
                needs: 'loyalty',
                requires: ['site'],
                group: 'loyalty',
                shortcut: 'l',
            },
            {
                key: 'referrals',
                to: 'referidos',
                icon: Share2,
                tone: 'violet',
                ability: 'viewDashboards',
                module: 'referrals',
                audience: 'store',
                needs: 'loyalty',
                requires: ['site'],
                group: 'loyalty',
                shortcut: 'r',
            },
            {
                key: 'reviews',
                to: 'resenas',
                icon: MessageSquareQuote,
                tone: 'amber',
                ability: 'viewDashboards',
                module: 'reviews',
                requires: ['site'],
                siteForStore: true,
                group: 'loyalty',
                shortcut: 'v',
            },
        ],
    },
    {
        key: 'settings',
        to: 'configuracion',
        icon: Settings,
        tone: 'slate',
        items: [
            {
                key: 'connections',
                to: 'conexiones',
                icon: Link2,
                tone: 'indigo',
                ability: 'viewWorkspace',
                // Centro único (frente de Configuración): `sitios` y `canales` llevan a su tarjeta; `sitios/:id` es su detalle.
                also: ['sitios', 'canales'],
                shortcut: 's',
            },
            {
                key: 'team',
                to: 'equipo',
                icon: UsersRound,
                tone: 'sky',
                ability: 'viewWorkspace',
                shortcut: 'e',
            },
            {
                key: 'workspace',
                to: 'ajustes',
                icon: Settings2,
                tone: 'slate',
                ability: 'viewWorkspace',
            },
            {
                key: 'consent',
                to: 'consentimiento',
                icon: ShieldCheck,
                tone: 'emerald',
                ability: 'viewWorkspace',
            },
            {
                // Instalar la app y activar las notificaciones (0.85.0): de cada persona, así que lo ven todos los perfiles.
                key: 'phone',
                to: 'celular',
                icon: Smartphone,
                tone: 'sky',
                ability: 'viewWorkspace',
            },
            {
                key: 'billing',
                to: 'facturacion',
                icon: CreditCard,
                tone: 'violet',
                // 0.81.0: un administrador ve el plan y el uso; las facturas y el cambio de plan, solo quien paga (`BillingPage`).
                ability: 'manageWorkspace',
            },
            {
                key: 'consumption',
                to: 'consumo',
                icon: Gauge,
                tone: 'violet',
                ability: 'viewDashboards',
            },
            {
                // Ajustes → IA (0.70.0): lo que incluye la plataforma, la clave propia del negocio y el modelo de cada cosa.
                key: 'aiSettings',
                to: 'ia',
                icon: Sparkles,
                tone: 'violet',
                ability: 'viewDashboards',
            },
            {
                key: 'integrations',
                to: 'integraciones',
                icon: Webhook,
                tone: 'orange',
                ability: 'manageApi',
            },
            {
                key: 'audit',
                to: 'auditoria',
                icon: ClipboardList,
                tone: 'slate',
                ability: 'viewAuditLog',
            },
        ],
    },
    {
        key: 'agency',
        to: 'agencia',
        icon: Building2,
        tone: 'slate',
        ability: 'viewAgency',
        items: [],
        admin: true,
    },
    {
        key: 'platform',
        to: 'plataforma',
        icon: ServerCog,
        tone: 'slate',
        ability: 'platformAdmin',
        items: [],
        admin: true,
    },
];

/** Lo que decide qué se ve y qué lleva candado: permisos del rol, plan, tipo de negocio y conexiones. */
export interface NavContext {
    abilities: readonly Ability[];
    /** undefined o null: todavía no se sabe, nada lleva candado por plan. */
    modules?: readonly string[] | null;
    capabilities?: WorkspaceCapabilities | null;
    /** undefined o null: no se sabe, nada lleva candado por conexión. */
    connections?: WorkspaceConnections | null;
    upgradePlans?: Partial<Record<PlanModule, string>> | null;
    /** Tienda, servicios o ambos; null o undefined: se decide con `capabilities`. */
    businessType?: Workspace['business_type'];
    /** A qué se dedica (`store`, `health`…): cambia algunas palabras («Pacientes» en salud). */
    vertical?: string | null;
    /** Las herramientas de Estrategias que se usan (`workspace.in_use`). undefined o null: no se sabe, todas salen. */
    inUse?: readonly string[] | null;
    /** Las que la persona fijó en el menú (`workspace.nav_pins`). */
    pins?: readonly string[] | null;
}

export function navContext(
    workspace: Pick<Workspace, 'abilities' | 'modules' | 'capabilities' | 'connections' | 'upgrade_plans' | 'business_type' | 'vertical' | 'in_use' | 'nav_pins'>,
): NavContext {
    return {
        abilities: workspace.abilities,
        modules: workspace.modules ?? null,
        capabilities: workspace.capabilities ?? null,
        connections: workspace.connections ?? null,
        upgradePlans: workspace.upgrade_plans ?? null,
        businessType: workspace.business_type ?? null,
        vertical: workspace.vertical ?? null,
        inUse: workspace.in_use ?? null,
        pins: workspace.nav_pins ?? null,
    };
}

/**
 * ¿Sale en el menú? (enfoque-v3.md §3). Lo que no es herramienta de Estrategias (sin `group`) siempre; una herramienta,
 * si se usa (tiene algo o la usa una estrategia activa o en pausa, `in_use`) o la persona la fijó (`pins`). Sin el dato,
 * todas. Lo que no sale sigue en el catálogo («Herramientas»), en ⌘K, en los atajos y en su URL.
 */
export function itemInUse(item: Pick<NavItem, 'key' | 'group'>, ctx: Pick<NavContext, 'inUse' | 'pins'>): boolean {
    if (!item.group || !Array.isArray(ctx.inUse)) {
        return true;
    }
    return ctx.inUse.includes(item.key) || (ctx.pins ?? []).includes(item.key);
}

/** ¿La fijó la persona? (para «Fijar en el menú» / «Quitar del menú»). */
export function itemPinned(item: Pick<NavItem, 'key'>, ctx: Pick<NavContext, 'pins'>): boolean {
    return (ctx.pins ?? []).includes(item.key);
}

/**
 * La entrada que se marca en el menú: la de la pantalla abierta o, si no sale en el menú de este negocio, la que la
 * representa (`parent`). null en la página de entrada de la sección y en las demás secciones.
 */
export function activeItemKey(section: Pick<NavSection, 'key' | 'items'>, location: NavLocation | null): string | null {
    const item = location?.section.key === section.key ? location.item : null;
    if (!item) {
        return null;
    }
    const shows = (key: string | undefined) => section.items.some((i) => i.key === key);
    return item.parent !== undefined && !shows(item.key) && shows(item.parent) ? item.parent : item.key;
}

/**
 * Las entradas de una sección que salen en el menú, en su orden: las que se usan y, siempre, la que la persona tiene
 * abierta (así se ubica aunque haya llegado por ⌘K o por un enlace). También si esa pantalla no aplica al negocio y por
 * eso no está en `section.items` (0.84.0: los puntos en una clínica): antes no quedaba ninguna marcada.
 */
export function menuItems(section: Pick<NavSection, 'key' | 'items'>, ctx: NavContext, activeKey: string | null = null): NavItem[] {
    const shown = new Set(section.items.filter((item) => itemInUse(item, ctx)).map((item) => item.key));
    const all = SECTIONS.find((s) => s.key === section.key)?.items ?? section.items;
    return all.filter((item) => item.key === activeKey || shown.has(item.key));
}

/** Las entradas por grupo, en el orden de `NAV_GROUPS` (las que no tienen grupo, primero y sin título). */
export function groupedItems<T extends { group?: NavGroup | null }>(items: readonly T[]): { group: NavGroup | null; items: T[] }[] {
    const out: { group: NavGroup | null; items: T[] }[] = [];
    const loose = items.filter((i) => !i.group);
    if (loose.length > 0) {
        out.push({ group: null, items: loose });
    }
    for (const group of NAV_GROUPS) {
        const inGroup = items.filter((i) => i.group === group);
        if (inGroup.length > 0) {
            out.push({ group, items: inGroup });
        }
    }
    return out;
}

/** Las herramientas de Estrategias (las entradas con `group`), en su orden: la misma lista que `NavTools::KEYS` del hub. */
export function toolItems(sections: readonly NavSection[] = SECTIONS): NavItem[] {
    return sections.flatMap((s) => s.items.filter((i) => i.group !== undefined));
}

/**
 * Las herramientas que acaban de aparecer en el menú (el punto de «nuevo», enfoque-v3.md §3). `seen` es lo que la
 * persona ya conoce en este navegador; null la primera vez: todo lo de ahora cuenta como conocido y nada es nuevo.
 * Devuelve las nuevas y la lista conocida al día (lo que ya no sale se olvida, así vuelve a ser nuevo si regresa).
 */
export function freshTools(shown: readonly string[], seen: readonly string[] | null, visiting: string | null = null): { fresh: string[]; seen: string[] } {
    if (seen === null) {
        return { fresh: [], seen: [...shown] };
    }
    const known = new Set(seen.filter((k) => shown.includes(k)));
    if (visiting !== null && shown.includes(visiting)) {
        known.add(visiting);
    }
    return {
        fresh: shown.filter((k) => !known.has(k)),
        seen: shown.filter((k) => known.has(k)),
    };
}

/** El nombre de una sección con la palabra de la vertical cuando la tiene («Pacientes» en salud: nav.sections.customers_health). */
export function sectionName(t: TFunction, key: string, vertical?: string | null): string {
    return t(`nav.sections.${key}`, { context: vertical ?? undefined });
}

/**
 * Las variantes de un texto para este negocio, de la más a la menos específica (0.59.0): la vertical («_health») y el
 * tipo de negocio («_services»), y al final el texto de siempre. Así un negocio de servicios no lee «en tu tienda».
 */
export function textKeys(key: string, vertical?: string | null, businessType?: string | null): string[] {
    const variants = [vertical, businessType === 'services' ? 'services' : null].filter((v): v is string => typeof v === 'string' && v !== '');
    return [...new Set(variants)].map((v) => `${key}_${v}`).concat(key);
}

/** El «para qué sirve» de una sección, con la palabra de la vertical y, si no la tiene, la del tipo de negocio. */
export function sectionPurpose(t: TFunction, key: string, vertical?: string | null, businessType?: string | null): string {
    return t(textKeys(`sections.${key}.purpose`, vertical, businessType), { defaultValue: '' });
}

/** El tipo de negocio para los textos: el que eligió o, sin él, «services» si no tiene tienda (como `itemVisible`). */
export function textBusinessType(ctx: Pick<NavContext, 'businessType' | 'capabilities'>): NavContext['businessType'] {
    return ctx.businessType ?? (ctx.capabilities?.store === false ? 'services' : null);
}

type TextContext = Pick<NavContext, 'vertical' | 'businessType' | 'capabilities'>;

/** El «para qué sirve» de una entrada (las tarjetas de la página de entrada, el catálogo, el bloqueo) para este negocio. */
export function itemPurpose(t: TFunction, key: string, ctx: TextContext): string {
    return t(textKeys(`sections.items.${key}`, ctx.vertical, textBusinessType(ctx)));
}

/** Lo que gana el negocio al desbloquear una entrada (`LockedPage`); sin texto propio, su «para qué sirve». */
export function itemUnlock(t: TFunction, key: string, ctx: TextContext): string {
    return t(textKeys(`sections.unlocks.${key}`, ctx.vertical, textBusinessType(ctx)), { defaultValue: itemPurpose(t, key, ctx) });
}

/** ¿Ninguna de sus webs puede con esa pantalla (0.95.0)? No si el negocio ya la usa: lo que dejó andando antes de cambiar de web sigue ahí. */
function noWebCan(item: Pick<NavItem, 'needs'> & { key?: string }, ctx: Pick<NavContext, 'capabilities' | 'inUse'>): boolean {
    return item.needs !== undefined && !websCan(ctx, item.needs) && !(item.key !== undefined && (ctx.inUse ?? []).includes(item.key));
}

/** ¿Aplica al rol, al tipo de negocio y a lo que pueden sus webs? (lo que no aplica se oculta; lo que falta lleva candado). */
export function itemVisible(item: Pick<NavItem, 'ability' | 'audience' | 'onlyIf' | 'needs' | 'withoutOrders'> & { key?: string }, ctx: NavContext): boolean {
    if (item.ability && !ctx.abilities.includes(item.ability)) {
        return false;
    }
    if (noWebCan(item, ctx) && !(item.key !== undefined && (ctx.pins ?? []).includes(item.key))) {
        return false;
    }
    if (item.onlyIf && ctx.connections?.[item.onlyIf] !== true) {
        return false;
    }
    // El tipo de negocio (asistente, vertical o sitios) decide; sin él, las capacidades. Solo se oculta cuando el dato
    // existe y dice que no aplica: un negocio sin tienda no ve carritos, pedidos ni catálogo; con null se muestra todo.
    const type = ctx.businessType ?? null;
    if (item.audience === 'store' && (type === 'services' || (type === null && ctx.capabilities?.store === false))) {
        return false;
    }
    if (item.audience === 'services' && (type === 'store' || (type === null && ctx.capabilities?.services === false))) {
        return item.withoutOrders === true && !websCan(ctx, 'orders');
    }
    return true;
}

/** Por qué una pantalla no puede servir: ninguna de sus webs puede con ella, está fuera del plan, o falta conectar la web o un canal de conversación. */
export type NavLock = { kind: 'web' } | { kind: 'plan'; module: PlanModule; plan: string | null } | { kind: 'site'; state: 'none' | 'pending' } | { kind: 'channel' };

/** Canales que conversan en la bandeja (el chat de la web desde la 0.21.0). El correo, solo si hay un buzón que recibe (`mailbox`, 0.96.0): `email` es la cuenta que envía. */
export const CONVERSATION_CHANNELS = ['whatsapp', 'messenger', 'instagram', 'web', 'mailbox'] as const;

export function hasConversationChannel(connections: WorkspaceConnections): boolean {
    return connections.channels.some((c) => (CONVERSATION_CHANNELS as readonly string[]).includes(c));
}

/** El primer bloqueo que aplica, en el orden en que conviene resolverlos (plan, web, canal), o null si está lista. */
export function itemLock(item: Pick<NavItem, 'module' | 'requires' | 'siteForStore' | 'needs'> & { key?: string }, ctx: NavContext): NavLock | null {
    // Antes que el plan (0.95.0): nadie cambia de plan por algo que en su web no va a funcionar.
    if (noWebCan(item, ctx)) {
        return { kind: 'web' };
    }
    if (item.module && Array.isArray(ctx.modules) && !ctx.modules.includes(item.module)) {
        return {
            kind: 'plan',
            module: item.module,
            plan: ctx.upgradePlans?.[item.module] ?? null,
        };
    }
    const connections = ctx.connections;
    if (!connections) {
        return null;
    }
    // Una web que se desconectó conserva sus datos: no se bloquea (el aviso de salud del sitio explica qué hacer).
    const needsSite = item.requires?.includes('site') && !(item.siteForStore && !itemVisible({ audience: 'store' }, ctx));
    if (needsSite && (connections.site === 'none' || connections.site === 'pending')) {
        return { kind: 'site', state: connections.site };
    }
    if (item.requires?.includes('channel') && !hasConversationChannel(connections)) {
        return { kind: 'channel' };
    }
    return null;
}

/** Las secciones con las entradas que aplican; una sección sin entradas visibles (y que las tenía) no se muestra. */
export function visibleSections(ctx: NavContext, sections: readonly NavSection[] = SECTIONS): NavSection[] {
    return sections.flatMap((s) => {
        if (s.items.length === 0) {
            return !s.ability || ctx.abilities.includes(s.ability) ? [s] : [];
        }
        const items = s.items.filter((i) => itemVisible(i, ctx));
        return items.length > 0 ? [{ ...s, items }] : [];
    });
}

/** Un bloqueo común a toda la sección (todas sus entradas lo tienen), para la marca del menú y el aviso de la entrada. */
export function sectionLock(section: NavSection, ctx: NavContext): NavLock | null {
    if (section.items.length === 0) {
        return null;
    }
    const locks = section.items.map((i) => itemLock(i, ctx));
    const first = locks[0];
    if (!first || locks.some((l) => l === null || l.kind !== first.kind)) {
        return null;
    }
    return first;
}

export function sectionPath(base: string, section: Pick<NavSection, 'to'>): string {
    return section.to === '' ? base : `${base}/${section.to}`;
}

/**
 * A dónde lleva la sección en el menú y en la barra de abajo: a su entrada `direct` si la persona la puede ver
 * (Conversaciones → la bandeja, 0.25.1), si no a su página de entrada.
 */
export function sectionLink(base: string, section: Pick<NavSection, 'to' | 'direct' | 'items'>, ctx: NavContext): string {
    const item = section.direct !== undefined ? section.items.find((i) => i.to === section.direct) : undefined;
    return item && itemVisible(item, ctx) ? itemPath(base, item) : sectionPath(base, section);
}

/**
 * La entrada del espacio de trabajo para esta persona (0.68.0): el Inicio si lo puede ver; si no (un Agente o «Solo
 * chats»), la primera sección de su menú, así `/w/{ws}` (al iniciar sesión o cambiar de negocio) nunca cae en una
 * pantalla sin permiso.
 */
export function landingPath(base: string, ctx: NavContext, sections: readonly NavSection[] = SECTIONS): string {
    const home = sections.find((s) => s.to === '');
    if (!home || !home.ability || ctx.abilities.includes(home.ability)) {
        return base;
    }
    const first = visibleSections(ctx, sections).find((s) => s.to !== '');
    return first ? sectionLink(base, first, ctx) : base;
}

export function itemPath(base: string, item: Pick<NavItem, 'to'>): string {
    return item.to === '' ? base : `${base}/${item.to}`;
}

/** Todas las entradas (para ⌘K y los atajos), con las secciones de una sola página como entradas. */
export function flattenNav(sections: readonly NavSection[] = SECTIONS): (NavItem | NavSection)[] {
    return sections.flatMap<NavItem | NavSection>((s) => (s.items.length === 0 ? [s] : s.items));
}

/** La pantalla hermana activa de una entrada con `children` (la ruta más larga que coincide), o null. */
export function activeChild(item: Pick<NavItem, 'children'>, pathname: string, base: string): string | null {
    const path = pathname.replace(/\/+$/, '');
    let best: { key: string; length: number } | null = null;
    for (const child of item.children ?? []) {
        const target = `${base}/${child.to}`;
        if ((path === target || path.startsWith(`${target}/`)) && (best === null || child.to.length > best.length)) {
            best = { key: child.key, length: child.to.length };
        }
    }
    return best?.key ?? null;
}

/** Dónde está la persona: la sección, la entrada de la subnavegación y si es la página de entrada o un detalle. */
export interface NavLocation {
    section: NavSection;
    /** null en la página de entrada de la sección o en una sección de una sola página. */
    item: NavItem | null;
    /** La página de entrada de la sección (o la sección de una sola página). */
    isEntry: boolean;
    /** Una pantalla dentro de la entrada (un contacto, un flujo, «importar»…). */
    isDetail: boolean;
    /** La pantalla abierta si se abre desde la entrada sin ser ella (`opens`): se marca ella y no la entrada. */
    opened?: NavOpened;
}

function matchPath(path: string, target: string): 'exact' | 'inside' | null {
    if (path === target) {
        return 'exact';
    }
    return path.startsWith(`${target}/`) ? 'inside' : null;
}

/** La entrada más específica que coincide (en-el-sitio/cotizador gana a en-el-sitio; canales/plantillas-whatsapp a canales). */
/**
 * Dónde está una pantalla para la miga, el bloqueo y la subnavegación. Se busca entre todo lo que el rol puede abrir
 * (aunque no aplique al tipo de negocio y no salga en el menú: el cotizador en una tienda se abre por su URL), así una
 * pantalla fuera del menú no queda bajo la entrada de su carpeta («Estrategias › Popups y formularios» en
 * `en-el-sitio/cotizador`, E21). La sección es la del menú (`visible`), para que la subnavegación no muestre lo oculto.
 */
export function locatePage(visible: readonly NavSection[], ctx: NavContext, pathname: string, base: string, sections: readonly NavSection[] = SECTIONS): NavLocation | null {
    const reachable = sections.flatMap((s) => {
        if (s.items.length === 0) return !s.ability || ctx.abilities.includes(s.ability) ? [s] : [];
        const items = s.items.filter((i) => !i.ability || ctx.abilities.includes(i.ability));
        return items.length > 0 ? [{ ...s, items }] : [];
    });
    const found = locate(reachable, pathname, base);
    if (found === null) return locate(visible, pathname, base);
    const section = visible.find((s) => s.key === found.section.key);
    return section ? { ...found, section } : found;
}

export function locate(sections: readonly NavSection[], pathname: string, base: string): NavLocation | null {
    const path = pathname.replace(/\/+$/, '');
    const candidates: {
        section: NavSection;
        item: NavItem | null;
        to: string;
        allowInside: boolean;
        opened?: NavOpened;
    }[] = sections.flatMap((section) => [
        {
            section,
            item: null,
            to: section.to,
            allowInside: section.items.length === 0 || section.entryInside === true,
        },
        ...section.items.flatMap((item) => [
            ...[item.to, ...(item.also ?? [])].map((to) => ({
                section,
                item,
                to,
                allowInside: true,
            })),
            ...(item.opens ?? []).map((opened) => ({ section, item, to: opened.to, allowInside: true, opened })),
        ]),
    ]);
    let best:
        | {
              section: NavSection;
              item: NavItem | null;
              length: number;
              exact: boolean;
              opened?: NavOpened;
          }
        | undefined;
    for (const c of candidates) {
        const match = c.to === '' ? (path === base ? 'exact' : null) : matchPath(path, `${base}/${c.to}`);
        if (match === null || (match === 'inside' && !c.allowInside)) {
            continue;
        }
        if (best === undefined || c.to.length > best.length) {
            best = {
                section: c.section,
                item: c.item,
                length: c.to.length,
                exact: match === 'exact',
                opened: c.opened,
            };
        }
    }
    if (best === undefined) {
        return null;
    }
    return {
        section: best.section,
        item: best.item,
        isEntry: best.item === null,
        isDetail: best.item !== null && !best.exact,
        ...(best.opened ? { opened: best.opened } : {}),
    };
}
