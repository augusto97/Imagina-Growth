import type { WebLine } from '@/features/any-web/types';

/** Formas JSON de la API interna (hub/app/Http/Controllers/Spa). */

export type WorkspaceRole = 'owner' | 'admin' | 'marketing' | 'agent' | 'viewer';

export type Ability =
    | 'viewWorkspace'
    | 'viewDashboards'
    | 'manageWorkspace'
    | 'deleteWorkspace'
    | 'manageBilling'
    | 'manageMembers'
    | 'viewSites'
    | 'manageSites'
    | 'viewAllContacts'
    | 'viewAssignedContacts'
    | 'exportContacts'
    | 'deleteContacts'
    | 'mergeContacts'
    | 'editContacts'
    | 'viewPaymentData'
    | 'manageMarketing'
    | 'viewAuditLog'
    | 'useInbox'
    | 'manageInbox'
    | 'useAi'
    | 'answerCalls'
    | 'useLeads'
    | 'manageServices'
    | 'manageApi'
    | 'viewAgency'
    | 'platformAdmin';

/** Plazos de un negocio cerrado (0.34.0, A14; cumplimiento.md §10): 30 días para descargar o reabrir y borrado a los 60. */
export interface WorkspaceClosure {
    closed_at: string;
    export_until: string;
    purge_at: string | null;
    can_reopen: boolean;
}

export interface Workspace {
    id: string;
    name: string;
    slug: string;
    account_id: string;
    country: string;
    timezone: string;
    currency: string;
    locale: string;
    industry: string | null;
    /** A qué se dedica (rediseño v2 §11.1): `store`, `professional`, `health`… Se edita con el PATCH del espacio de trabajo. */
    vertical?: string | null;
    legal_name: string | null;
    privacy_policy_url: string | null;
    settings: Record<string, unknown>;
    status: string;
    /** «Cerrar este negocio» (0.34.0, A14): solo en un negocio cerrado, que ve solo su dueño durante los 30 días para descargar. */
    closure?: WorkspaceClosure | null;
    /** Entra por la agencia sin ser del equipo del negocio (0.34.0, A14): la franja «Estás como soporte en …». */
    support?: boolean;
    /** Por dónde entra como soporte (0.44.0): la agencia dueña o el administrador de la plataforma. null si es del equipo. */
    support_via?: 'agency' | 'platform' | null;
    role: WorkspaceRole | null;
    abilities: Ability[];
    requires_two_factor: boolean;
    /** Marca que ve el panel en este espacio de trabajo (M22, marca blanca). */
    branding?: WorkspaceBranding;
    /** Kit de marca del negocio (0.30.0): el color que usan el chat, los widgets nuevos y los correos. */
    brand_kit?: { color: string | null };
    /** M21: estado de facturación de la cuenta (aviso de gracia o suspensión). */
    billing?: {
        status: 'trial' | 'active' | 'grace' | 'suspended';
        /** Por qué está en gracia o suspendido (0.81.0): factura vencida, prueba terminada, volumen de este negocio o a mano. */
        reason?: 'overdue' | 'trial' | 'overage' | 'manual' | null;
        grace_ends_at: string | null;
        trial_ends_at: string | null;
    };
    /** Módulos del plan activos en este espacio de trabajo (M21; el menú oculta los demás). */
    modules?: PlanModule[];
    /** Tipo de negocio según sus sitios y su plan: null = todavía no se sabe. */
    capabilities?: WorkspaceCapabilities;
    /** Web y canales conectados, para los «bloqueos que enseñan» del menú y las páginas (rediseño v2 §3). */
    connections?: WorkspaceConnections;
    /** Para cada módulo fuera del plan, el nombre del plan más barato que lo incluye. */
    upgrade_plans?: Partial<Record<PlanModule, string>>;
    /**
     * Tienda, servicios o ambos (rediseño v2 §11.1): lo elegido en el asistente, la vertical o lo que dicen los sitios.
     * null: todavía no se sabe (el menú muestra todo).
     */
    business_type?: 'store' | 'services' | 'both' | null;
    /** Las herramientas de Estrategias que se usan (0.15.0, docs/diseno/enfoque-v3.md §3): salen en el menú. */
    in_use?: string[];
    /** Las herramientas que esta persona fijó en el menú en este espacio de trabajo (`PUT nav-pins`). */
    nav_pins?: string[];
    /**
     * Llamadas de WhatsApp (0.35.0, docs/diseno/llamadas-whatsapp.md): null si no se ofrecen (interruptor de la plataforma
     * apagado o sin un número oficial); si no, si algún número ya las tiene activadas.
     */
    calls?: { enabled: boolean } | null;
    /**
     * Dónde están los servidores de la plataforma (`LegalPages::hosting`, config `igr.legal.hosting_*`): el proveedor, su
     * país y, para la transferencia internacional, «la Unión Europea (Alemania)» o solo el país.
     */
    hosting?: { provider: string | null; country: string | null; where: string | null };
}

/**
 * `site`: `connected` (algún sitio conectado o con fallas), `disconnected` (se conectó alguna vez: sus datos siguen),
 * `pending` (conexión empezada sin terminar) o `none`. `channels`: canales con una cuenta en uso (email, whatsapp…).
 */
export interface WorkspaceConnections {
    site: 'connected' | 'disconnected' | 'pending' | 'none';
    channels: string[];
    /** Cobros (0.51.0): hay Mercado Pago o Wompi conectado y activo («Cobrar» en el chat). */
    payments?: boolean;
    /** Usa cobros (0.81.0): tiene o tuvo una pasarela, o algún enlace de pago. Con eso sale «Cobros» en el menú. */
    charges?: boolean;
    /** La plataforma ya puede conectar cuentas de Google (0.90.0): las listas ofrecen «Guardar en una hoja». */
    sheets?: boolean;
    /** Usa casos (0.91.0): ya hubo uno, su página los recibe o los pidió en los ajustes. Con eso sale «Casos» en el menú. */
    cases?: boolean;
}

/** Módulos del plan (config/igr-plans.php). */
export type PlanModule =
    | 'onsite'
    | 'loyalty'
    | 'referrals'
    | 'reviews'
    | 'inbox'
    | 'ai'
    | 'ai_agent'
    | 'services'
    | 'bookings'
    | 'quotes'
    | 'api'
    | 'mcp'
    | 'agency_reports'
    | 'white_label';

export interface WorkspaceCapabilities {
    /** Tiene una web que vende productos: WooCommerce o, desde la 0.95.0, Shopify y Tiendanube (false: solo páginas; null: sin webs). */
    store: boolean | null;
    /** Vende servicios (leads, agenda, cotizador). false: solo tienda; null: sin datos. */
    services: boolean | null;
    /** Lo que puede alguna de sus webs (0.95.0; se pregunta con `websCan`). null: todavía no se sabe. */
    can?: SiteCan[] | null;
    /** ¿Ve pedidos? De una web que los manda, de antes o por la API. */
    orders?: boolean | null;
}

export interface WorkspaceBranding {
    name: string;
    logo_url: string | null;
    primary_color: string | null;
    white_label: boolean;
    /** La marca es de la agencia (M22); si no, la de la plataforma (Plataforma → Marca, en `igrRuntime.brand`). */
    agency?: boolean;
    /** Con marca blanca, el color de la agencia que pinta el panel (lib/brand.ts deriva los tokens con AA). */
    panel_color?: string | null;
}

export interface Me {
    user: {
        id: string;
        name: string;
        email: string;
        locale: string;
        two_factor_enabled: boolean;
        two_factor_pending: boolean;
        /** 0.81.0: la plataforma le quitó la verificación (perdió el celular) y se le pide activarla otra vez, con cualquier rol. */
        two_factor_reset?: boolean;
        /** 0.81.0: el correo nuevo que falta confirmar («Mi cuenta»). */
        pending_email?: { email: string; expires_at: string } | null;
        is_platform_admin: boolean;
        /** El aviso de que el menú cambió (0.20.0): solo para quien usó el menú de antes de la 0.15.0, una vez. */
        menu_notice?: boolean;
    };
    workspaces: Workspace[];
    require_two_factor: boolean;
    /** 0.68.0: quien administra la plataforma entró como esta persona («Entrar como esta persona»). */
    impersonation?: Impersonation | null;
    /** La versión publicada (0.84.0): si no es la que abrió la pestaña, «Hay una versión nueva» (`app/AppNotice.tsx`). */
    version?: string;
}

/** La entrada «como esta persona» de `/api/me` (0.68.0). */
export interface Impersonation {
    id: string;
    /** Quien entró (administra la plataforma). */
    by: string;
    /** La persona como la que se entró. */
    user: string;
    started_at: string;
    expires_at: string;
    /** Si la persona entrara ella misma, la app le pediría activar la verificación en dos pasos. */
    needs_two_factor: boolean;
}

export type SiteStatus = 'pending' | 'connected' | 'degraded' | 'disconnected';

export interface BackfillEntity {
    total?: number;
    sent?: number;
}

export interface Backfill {
    status: 'queued' | 'running' | 'paused' | 'completed' | 'failed' | null;
    phase: string | null;
    from: string | null;
    started_at: string | null;
    finished_at: string | null;
    entities: Record<string, BackfillEntity>;
    progress: number | null;
    error: string | null;
    reported_at: string | null;
}

/** Semáforo de salud del sitio (docs/auditoria-2026-11.md U4; SiteHealth del hub). */
export type SiteHealthState = 'ok' | 'lagging' | 'no_data';

export type SiteHealthCauseKey =
    | 'disconnected'
    | 'pending'
    | 'never_received'
    | 'waiting_first_data'
    | 'server_late'
    | 'server_silent'
    | 'cron_late'
    | 'outbox_late'
    | 'browser_missing'
    | 'browser_late'
    | 'plugin_outdated'
    | 'rejections'
    | 'outbox_dead'
    | 'backfill_stalled'
    | 'backfill_failed'
    | 'address_pending'
    | 'address_instead'
    | 'coupons_failing'
    | 'requests_blocked'
    | 'consent_unreadable'
    // Una web con la línea de código (0.95.0): desconectada, sin pegar, ya no está o su web no la deja cargar.
    | 'line_off'
    | 'line_missing'
    | 'line_gone'
    | 'line_blocked';

export interface SiteHealthCause {
    key: SiteHealthCauseKey;
    severity: 'error' | 'warning';
    params: Record<string, string | number>;
}

export interface SiteHealthStatus {
    state: SiteHealthState;
    causes: SiteHealthCause[];
    checked_at: string;
}

/** Con qué está hecha una web (0.95.0). `other`: a la medida, o una que no reconocimos. */
export type SitePlatform = 'woocommerce' | 'wordpress' | 'shopify' | 'tiendanube' | 'wix' | 'webflow' | 'squarespace' | 'other';

/** Qué puede una web (App\\Domain\\Sites\\Support\\SiteCapabilities): el panel pregunta por esto, nunca por la plataforma. */
export type SiteCan =
    | 'widgets'
    | 'visits'
    | 'product_feed'
    | 'orders'
    | 'coupons'
    | 'loyalty'
    | 'product_page'
    | 'push'
    | 'restock'
    | 'live_stock'
    | 'own_forms'
    | 'commands';

export interface Site {
    id: string;
    name: string | null;
    url: string;
    host: string;
    platform: SitePlatform;
    /** Con el plugin de WordPress o con la línea de código (0.95.0). */
    install: 'plugin' | 'script';
    can: SiteCan[];
    status: SiteStatus;
    plugin_version: string | null;
    wp_version: string | null;
    wc_version: string | null;
    connected_at: string | null;
    last_seen_at: string | null;
    last_event_at: string | null;
    /** La última visita con la línea de código funcionando (0.95.0); con el plugin, null. */
    script_seen_at?: string | null;
    backfill: Backfill | null;
    health_status?: SiteHealthStatus | null;
}

/** Qué es otra dirección desde la que llegan datos con las claves de un sitio (0.84.0, api-connector.md §4.3). */
export type AddressAnswer = 'copy' | 'moved' | 'both';

export interface SiteAddress {
    id: string;
    address: string;
    url: string;
    status: 'pending' | 'copy' | 'allowed' | 'former';
    first_seen_at: string;
    last_seen_at: string | null;
    former_at: string | null;
    decided_at: string | null;
    /** Datos que esperan la respuesta y cuántos días se guardan. */
    held_events: number;
    held_days: number;
    /** Si nadie responde y la de siempre se calla un día, se sigue en esta. */
    moves_alone: boolean;
    suggestion: 'copy' | 'moved' | null;
    reason: 'test_address' | 'store_was_test' | 'former' | 'store_sends' | 'store_stopped' | null;
}

/** El cambio de dirección que se hizo solo y nadie ha confirmado (api-connector.md §4.3). */
export interface SiteMoved {
    id: string;
    address: string;
    from: string;
    reason: 'redirect' | 'visits' | 'silent';
    at: string;
}

export interface SiteDetail extends Site {
    addresses?: SiteAddress[];
    moved?: SiteMoved | null;
    /** Solo una web con la línea de código (0.95.0): los pasos, el código, cómo está y sus direcciones. */
    web?: WebLine | null;
    public_key: string;
    rest_url: string | null;
    timezone: string | null;
    currency: string | null;
    php_version: string | null;
    capabilities: Record<string, unknown>;
    settings: Record<string, unknown>;
    health: {
        outbox_pending?: number;
        outbox_dead?: number;
        oldest_pending_at?: string | null;
        last_error?: string | null;
        heartbeat_at?: string;
    };
    secret_rotated_at: string | null;
}

export interface ReconciliationRow {
    status: string;
    wc_count: number;
    hub_count: number;
    wc_total: string;
    hub_total: string;
    ok: boolean;
}

export type Reconciliation =
    | { available: false }
    | {
          available: true;
          ok: boolean;
          currency: string | null;
          rows: ReconciliationRow[];
          totals: {
              wc_count: number;
              hub_count: number;
              wc_total: string;
              hub_total: string;
              wc_refunded?: string;
              hub_refunded?: string;
              refunds_ok?: boolean;
          };
          from: string | null;
          until: string | null;
      };

export interface IngestRejection {
    event_id: string | null;
    event: string | null;
    reason: string;
    detail: string | null;
    created_at: string;
}

export interface SiteShowResponse {
    site: SiteDetail;
    /** null: una web con la línea de código no manda pedidos que conciliar (0.95.0). */
    reconciliation: Reconciliation | null;
    rejections: IngestRejection[];
    events_24h: { event: string; c: number }[];
}

export interface Overview {
    currency: string;
    sites: { total: number; connected: number };
    orders: { total: number; paid: number; cod_pending: number };
    revenue_ws: string;
    contacts: { total: number; customers: number };
    events_24h: number | null;
}

/** El perfil de quien entra a los negocios de todos los clientes de una agencia: su dueño o su equipo (0.87.0). */
export type AgencyRole = 'owner' | 'member';

export interface Member {
    id: string;
    name: string;
    email: string;
    role: WorkspaceRole;
    two_factor_enabled: boolean;
    last_login_at: string | null;
    /** Atendiendo la bandeja ahora (0.61.0, `InboxPresence`): puede recibir un chat. */
    online?: boolean;
    /** En qué anda (0.88.0, `features/inbox/teamStatus.ts`) y a qué hora dijo que volvía. */
    status?: 'available' | 'pause' | 'lunch' | 'meeting' | 'off' | 'absent';
    back_at?: string | null;
    /** Los nombres de sus equipos de la bandeja (0.61.0). */
    teams?: string[];
    /** Entra además a los negocios de todos los clientes de la agencia (0.87.0). Solo le llega a quien administra el equipo. */
    agency?: AgencyRole | null;
    /** Los otros negocios de la agencia donde es del equipo: ahí va a seguir entrando. Solo le llega al dueño de la agencia. */
    also_in?: string[];
}

export interface PendingInvitation {
    id: string;
    email: string;
    role: WorkspaceRole;
    expires_at: string;
    /** Vencida (se sigue mostrando 30 días para reenviarla). */
    expired?: boolean;
    /** Al aceptarla entra además a los negocios de todos los clientes de la agencia (0.87.0). */
    agency?: AgencyRole | null;
}

/** Invitación recién emitida (invitar, «Copiar enlace» o «Reenviar»): con el enlace en claro, que no se vuelve a ver. */
export interface IssuedInvitation extends PendingInvitation {
    invite_url: string;
}

/** Personas del equipo (miembros e invitaciones pendientes) frente al límite del plan; `limit` null = sin límite. */
export interface TeamSeats {
    used: number;
    limit: number | null;
}

export interface MembersResponse {
    members: Member[];
    invitations: PendingInvitation[];
    seats?: TeamSeats;
    /** La agencia de este negocio (0.87.0): quiénes son sus dueños, si quien mira puede quitar ese acceso y cuántos salieron de un equipo y todavía entran. */
    agency?: { name: string; owners: string[]; can_remove: boolean; review: number } | null;
}

export interface ContactRow {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
    city: string | null;
    lifecycle_stage: string | null;
    orders_count: number;
    revenue_total_ws: string;
    last_order_at: string | null;
    last_seen_at: string | null;
}

export interface Paginated<T> {
    data: T[];
    meta: { total: number; page: number; per_page: number };
}

export interface ConnectCode {
    code: string;
    redirect_url: string | null;
    expires_at: string;
}

export interface InvitationPreview {
    workspace: string | null;
    email: string;
    role: WorkspaceRole;
    expires_at: string;
    has_account: boolean;
    /** Al aceptarla entra además a los negocios de todos los clientes de la agencia (0.87.0). */
    agency?: boolean;
}
