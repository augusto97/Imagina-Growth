import type { SiteCan } from '@/api/types';
import type { BusinessHours } from '@/features/settings/hours';

/* Tipos de «En el sitio» (M12): espejo de WidgetPresenter y WidgetStats en el hub. */

/**
 * `web_chat` (0.21.0, docs/diseno/chat-web.md §3.5): el chat de la web con el mismo agente de la bandeja. Conversión en
 * la tienda (0.55.0, `OnsiteWidget::CONVERSION_KINDS`): `store_bar`, `sticky_buy`, `cart_suggest` y `popularity`, sin
 * campos, consentimiento ni cupón (`store.ts`).
 */
export type WidgetKind =
    | 'popup'
    | 'embedded_form'
    | 'bar'
    | 'spin_wheel'
    | 'teaser'
    | 'two_step'
    | 'quiz'
    | 'wa_widget'
    | 'referral_welcome'
    | 'web_chat'
    | 'store_bar'
    | 'sticky_buy'
    | 'cart_suggest'
    | 'popularity';
export type WidgetStatus = 'draft' | 'active' | 'paused' | 'archived';
export type TriggerType = 'exit_intent' | 'time' | 'scroll' | 'immediate' | 'click';
export type FieldKey = 'email' | 'phone' | 'first_name' | 'last_name';
export type ConsentChannel = 'email' | 'whatsapp' | 'sms';
export type CouponKind = 'percent' | 'fixed_cart' | 'free_shipping';

export interface WidgetField {
    key: FieldKey;
    type?: string;
    required: boolean;
    label: string;
}

export interface WidgetTheme {
    background: string;
    text: string;
    accent: string;
    accent_text: string;
}

/** El chat de la web no usa `theme`: trae solo `color` (el de la burbuja y la cabecera) y `position` (`right`|`left`). */
export interface WidgetDesign {
    position?: string;
    color?: string;
    layout?: 'image_left' | 'image_top' | 'text_only';
    display?: 'popup' | 'embedded';
    image_url?: string | null;
    /** Estilo de diseño (0.34.0, W11): la forma del cuadro, del botón y de los campos; sin valor es el clásico. */
    style?: WidgetStyle;
    /** Ajustes finos (0.59.0): afinan la forma del estilo y suman tamaño, fondo, letra y alineación; solo lo que se cambió. */
    look?: WidgetLook;
    theme: WidgetTheme;
    /** Chat de la web (0.26.0, chat-web.md §7): tema del panel, forma del botón, foto del agente y separación del borde. */
    mode?: ChatMode;
    launcher?: ChatLauncher;
    avatar_url?: string | null;
    offset_bottom?: number;
    offset_side?: number;
    /**
     * El botón y la ventana a la medida (0.59.0, chat-web.md §8, plugin 0.1.21; `LauncherStyle` del hub y `launcher.ts`):
     * el chat y el botón de WhatsApp comparten las del botón; las de la ventana son solo del chat. Sin valor, lo de antes.
     */
    launcher_icon?: string;
    launcher_image_url?: string | null;
    launcher_size?: number;
    launcher_bg?: string | null;
    launcher_fg?: string | null;
    launcher_shadow?: string;
    launcher_animation?: string;
    launcher_animation_delay?: number;
    launcher_badge?: boolean;
    mobile_position?: 'left' | 'right' | null;
    mobile_offset_bottom?: number | null;
    mobile_offset_side?: number | null;
    appear?: string;
    appear_after?: number;
    panel_width?: number;
    panel_height?: number;
    panel_radius?: number;
    font?: string;
    header?: string;
    header_color?: string | null;
    header_color2?: string | null;
    header_always?: boolean;
    visitor_bubble?: string | null;
    agent_bubble?: string | null;
    auto_open?: string;
    auto_open_after?: number;
}

export type WidgetStyle = 'classic' | 'rounded' | 'square' | 'bold';

/** Los ajustes finos del diseño (0.59.0, `WidgetSchema::LOOK`); `width`, `backdrop`, `font` y `align` llegan con el plugin 0.1.21. */
export interface WidgetLook {
    corners?: number;
    button?: 'match' | 'pill' | 'square';
    shadow?: 'none' | 'soft' | 'strong';
    stripe?: boolean;
    caps?: boolean;
    width?: 'narrow' | 'normal' | 'wide';
    backdrop?: 'none' | 'light' | 'normal' | 'dark';
    font?: 'site' | 'system' | 'serif';
    align?: 'start' | 'center';
}

/** Días y horas en que se muestra (0.59.0): el horario de atención o días ISO (1 = lunes) con una franja `HH:MM`. */
export type WidgetHours = { mode: 'business' } | { mode: 'custom'; days: number[]; from: string; to: string };

/** La barra de la tienda (0.55.0): envío gratis con progreso, «sale hoy» o la cuenta regresiva hasta el fin del widget. */
export type StoreBarMode = 'free_shipping' | 'ships_today' | 'countdown';
/** Qué cifra muestra la popularidad: unidades vendidas en 30 o 7 días, o visitas de la ficha en 30 días (nunca «personas»). */
export type PopularityMetric = 'sold_30d' | 'sold_7d' | 'views_30d';

export type ChatMode = 'light' | 'dark' | 'auto';
export type ChatLauncher = 'icon' | 'rounded' | 'label';
/** Cuándo ofrece el chat dejar el WhatsApp o el correo: al pasar a una persona o sin nadie, después de la primera respuesta o solo si lo pide. */
export type ChatContactMode = 'handoff' | 'early' | 'off';

export interface WidgetStep {
    title: string;
    body: string;
    fields: WidgetField[];
    cta: string;
    success: string;
    skip?: string;
}

export interface WidgetContent {
    title: string;
    body: string;
    fields: WidgetField[];
    cta: string;
    success: string;
    footer: string;
    step2?: WidgetStep;
    lose?: string;
    start?: string;
    contact_optional?: boolean;
    wa?: WaContent;
    url?: string;
    teaser?: string;
    /** Chat de la web (0.21.0): textos, «Seguir por WhatsApp» y la apertura cuando duda. Sin campos, cupón ni éxito. */
    subtitle?: string;
    greeting?: string;
    placeholder?: string;
    whatsapp?: boolean;
    /** «Llamar por WhatsApp» en el menú del chat (0.36.0), solo con `whatsapp` y un número con las llamadas activas. */
    whatsapp_call?: boolean;
    proactive?: ChatProactive;
    /** 0.26.0: el texto del botón con texto, las preguntas sugeridas del inicio, cuándo pedir los datos, calificar y sonido. */
    launcher_text?: string;
    suggestions?: string[];
    contact?: ChatContactMode;
    rating?: boolean;
    sound?: boolean;
    /**
     * 0.59.0 (plugin 0.1.21): «en línea» según el horario del negocio (`offline_text` fuera de él, con `{cuando}`), el
     * nombre del agente en el chat y los textos de las tarjetas de WhatsApp, de los datos y de la calificación.
     */
    status_hours?: boolean;
    agent_name?: string;
    offline_text?: string;
    whatsapp_title?: string;
    whatsapp_body?: string;
    contact_title?: string;
    contact_body?: string;
    rating_title?: string;
    rating_body?: string;
    /** Chat de la web (0.90.0): pedir un código antes de dar los datos de alguien, y las acciones propias que también lo esperan. */
    verify?: boolean;
    verify_actions?: string[];
    /** 0.30.0 (W4): el enlace para no aceptar («No, gracias»; vacío, sin enlace) y «Recíbelo por WhatsApp» (W3). */
    decline?: string;
    whatsapp_claim?: WhatsAppClaim;
    /**
     * Conversión en la tienda (0.55.0), sin `fields`, `body`, `success` ni `footer`. `store_bar`: `mode`, `text` y
     * `done_text` (≤160, con {faltan}, {minimo}, {tiempo} o {dia}), `amount` (envío gratis, decimal en la moneda del
     * espacio de trabajo), `cutoff` ('HH:MM') y `ship_days` (1 = lunes … 7 = domingo), más `cta` y `url` opcionales.
     * `sticky_buy`: `cta` y `show_price`. `cart_suggest`: `title`, `cta` y `limit` (1 a 4). `popularity`: `metric`,
     * `min` (3 a 1000) y `text` (≤120, con {n}).
     */
    mode?: StoreBarMode;
    text?: string;
    done_text?: string;
    amount?: string | null;
    cutoff?: string;
    ship_days?: number[];
    show_price?: boolean;
    limit?: number;
    metric?: PopularityMetric;
    min?: number;
}

/** «Comprobar quién es» en el chat de la web (0.90.0, `CheckSetup` del hub): por dónde puede salir el código hoy y qué falta para lo demás. */
export interface CheckSetup {
    email: { ready: boolean; from: string | null };
    whatsapp: {
        /** `none`: sin un número oficial · `missing`: falta crear el mensaje en Meta · los demás, como lo tiene Meta. */
        state: 'none' | 'missing' | 'pending' | 'rejected' | 'paused' | 'ready';
        account: string | null;
        number: string | null;
        reason: string | null;
        /** Lo que cobra Meta por cada código a un número del país del negocio; `local`, en su moneda si hay tasa de cambio. */
        cost: { usd: number; local: number | null; currency: string; country: string } | null;
    };
    /** Las acciones propias; `always`: esperan el código sin marcarlas. */
    actions: { key: string; name: string; kind: string; always: boolean }[];
    minutes: number;
    hours: number;
    /** El plugin que muestra la tarjeta y las webs con uno anterior. */
    plugin: string;
    old_sites: { id: string; name: string; plugin_version: string | null }[];
}

/** «Recíbelo por WhatsApp» del popup, el teaser y la ruleta: el botón y el mensaje que se escribe solo. */
export interface WhatsAppClaim {
    enabled: boolean;
    label: string;
    text: string;
}

/** La apertura cuando duda del chat de la web: un globo sobre la burbuja a los `delay` s, una vez por sesión. */
export interface ChatProactive {
    enabled: boolean;
    delay: number;
    page_types: string[];
    text: string;
}

export interface WidgetVariant {
    key: string;
    weight: number;
    design: WidgetDesign;
    content: WidgetContent;
}

export interface Targeting {
    trigger: { type: TriggerType; value: number | string | null };
    pages: { include: string[]; exclude: string[] };
    page_types: string[];
    devices: string[];
    new_visitors: boolean | null;
    utm: { source?: string; medium?: string; campaign?: string };
    referral: boolean;
    countries: string[];
    segments: string[];
    cart_value_min: string | null;
    hide_for_subscribers: boolean;
    frequency: { max_views: number; cooldown_days: number };
    /** Por ciudad (0.55.0): hasta 30; sin la ciudad del visitante (conocido o por Cloudflare), el widget no sale. */
    cities?: string[];
    /** Días y horas (0.59.0): sin la llave, siempre. Se aplica en el hub, no en el navegador. */
    hours?: WidgetHours;
}

export interface CouponSpec {
    kind: CouponKind;
    amount: string;
    expires_in_days: number;
    prefix: string;
    minimum_amount: string | null;
}

export interface Gift extends CouponSpec {
    enabled: boolean;
    /** Solo para quien no ha comprado (0.78.0); uno guardado antes puede no traerlo. */
    first_purchase_only?: boolean;
}

export interface Prize {
    key: string;
    label: string;
    weight: number;
    coupon: CouponSpec | null;
}

export type CouponConfig = Gift | { prizes: Prize[] };

export interface ConsentConfig {
    channels: ConsentChannel[];
    double_opt_in: boolean;
    template_id: string | null;
}

export interface QuizOption {
    key: string;
    label: string;
    next?: string;
    attributes?: Record<string, string>;
    /** La foto de la opción (0.34.0, W12): https o subida al hub. */
    image?: string;
}

export interface QuizQuestion {
    id: string;
    text: string;
    attribute?: string;
    options: QuizOption[];
}

export interface ProductRule {
    product_ids: string[];
    category_ids: string[];
    brands: string[];
    max_price: string | null;
    kind: 'trending' | 'best_sellers_category' | 'para_ti' | null;
}

export interface QuizRule {
    id?: string;
    label: string;
    match: Record<string, string[]>;
    products: ProductRule;
    message: string;
}

export interface Quiz {
    questions: QuizQuestion[];
    outcomes: { rules: QuizRule[]; fallback: { products: ProductRule; message: string }; limit: number };
}

export interface WidgetStatsRow {
    views: number;
    visitors: number;
    submissions: number;
    new_contacts: number;
    known_contacts: number;
    orders: number;
    buyers: number;
    revenue: string;
    submit_rate: number | null;
    conversion_rate: number | null;
    /** 0.30.0: de los envíos, los que llegaron por «Recíbelo por WhatsApp». */
    whatsapp?: number;
}

export interface WidgetSummary {
    id: string;
    name: string;
    kind: WidgetKind;
    status: WidgetStatus;
    live: boolean;
    priority: number;
    site_id: string | null;
    variants_count: number;
    gives_coupon: boolean;
    starts_at: string | null;
    ends_at: string | null;
    updated_at: string | null;
    created_at: string | null;
    stats?: WidgetStatsRow | null;
    /** 0.59.0: las reglas también llegan en la lista, para «cuándo se muestra» en cada fila. */
    targeting?: Targeting;
}

export interface WidgetDetail extends WidgetSummary {
    targeting: Targeting;
    variants: WidgetVariant[];
    consent_config: ConsentConfig;
    coupon_config: CouponConfig;
    quiz: Quiz | null;
    ab: { auto_winner: boolean; winner: { key: string; confidence: number; lift: number | null; decided_at: string } | null };
}

/**
 * El botón de WhatsApp (0.30.0, W9): número y texto de siempre, más el color (verde de WhatsApp o tu marca), el saludo
 * según tu horario (`{cuando}` = «mañana a las 8:00») y el texto de la ficha de producto (`{producto}` y `{url}`).
 */
export interface WaContent {
    number: string;
    text: string;
    /** `custom` (0.59.0): el color de `design.launcher_bg` y `launcher_fg`. */
    color?: 'whatsapp' | 'brand' | 'custom';
    greeting?: boolean;
    open_text?: string;
    closed_text?: string;
    product?: boolean;
    product_text?: string;
    /** «Llamar por WhatsApp» (0.36.0): sale solo si el número tiene las llamadas de WhatsApp activas (lo decide el hub). */
    call?: boolean;
}

/** Una plantilla de la galería (WidgetTemplates en el hub). Sus textos van en onsite.templates.<key>. */
export interface WidgetTemplate {
    key: string;
    kind: WidgetKind;
    /** `sell` (0.55.0): los de conversión en la tienda (barra de envío gratis, botón fijo, sugeridos, popularidad). */
    objective: 'capture' | 'sell' | 'exit' | 'quiz' | 'survey' | 'contact' | 'announce';
    audience: 'store' | 'services' | 'both';
    gives_coupon: boolean;
}

export interface OnsiteOptions {
    kinds: WidgetKind[];
    templates: WidgetTemplate[];
    page_types: string[];
    devices: string[];
    triggers: TriggerType[];
    /** `can` y `coupons` (0.95.0): lo que puede cada web y si en ella se puede dar un cupón (`webs.ts`). */
    sites: { id: string; name: string; url: string | null; status: string; can?: SiteCan[]; coupons?: boolean }[];
    /** Lo que necesita de la web cada tipo que no sale en todas (0.95.0). */
    needs?: Partial<Record<WidgetKind, SiteCan>>;
    /** 0.95.0: alguna de sus webs crea cupones. */
    coupons?: boolean;
    segments: { id: string; name: string; member_count: number }[];
    consent_texts: { kind: string; channel: string; version: string; label: string }[];
    email_templates: { id: string; name: string }[];
    categories: { id: string; name: string }[];
    brands: string[];
    workspace: { currency: string; country: string; timezone: string };
    /** El chat de la web llega con el plugin `min_plugin`: los sitios conectados con uno anterior no lo muestran (0.21.0). */
    web_chat?: {
        min_plugin: string;
        outdated_sites: { id: string; name: string; plugin_version: string | null }[];
        /** 0.26.0: el nombre con el que responde el chat (el de tu agente o tu negocio) y si hay un WhatsApp conectado. */
        agent_name?: string;
        has_whatsapp?: boolean;
        /** 0.26.0: el plugin con el chat rediseñado y los sitios con el 0.1.6 o el 0.1.7, que muestran el chat de antes. */
        redesign_plugin?: string;
        old_chat_sites?: { id: string; name: string; plugin_version: string | null }[];
        /** 0.32.0: el plugin con las fotos y los PDF del negocio en el chat y los sitios con el chat nuevo sin eso. */
        media_plugin?: string;
        no_media_sites?: { id: string; name: string; plugin_version: string | null }[];
        /** 0.59.0: el plugin con el botón y la ventana a la medida, los sitios con uno anterior, los íconos y las fuentes. */
        style_plugin?: string;
        old_style_sites?: { id: string; name: string; plugin_version: string | null }[];
        icons?: string[];
        icon_paths?: Record<string, string>;
        fonts?: Record<string, string | null>;
        check?: CheckSetup;
    };
    /** 0.26.1: el plugin con los widgets de la tienda nuevos (clic en un elemento, barra, colores de la marca) y los sitios con uno anterior. */
    store_widgets?: {
        plugin: string;
        old_sites: { id: string; name: string; plugin_version: string | null }[];
    };
    /** 0.55.0: los de conversión en la tienda llegan con el plugin `plugin`; con uno anterior `widgets.json` no los publica. */
    conversion_widgets?: {
        plugin: string;
        old_sites: { id: string; name: string; plugin_version: string | null }[];
    };
    /** 0.30.0: el plugin con el popup nuevo («No, gracias», hoja inferior, aplicar al carrito, «Recíbelo por WhatsApp»). */
    popup_widgets?: {
        plugin: string;
        old_sites: { id: string; name: string; plugin_version: string | null }[];
    };
    /** 0.59.0: el horario de atención del negocio en palabras, para «En tu horario de atención». */
    business_hours?: string;
    /** 0.34.0 (W11): los estilos de diseño, los tipos que los usan y los que llevan imagen, y los sitios con un plugin anterior al `plugin`. */
    design_styles?: {
        styles: WidgetStyle[];
        kinds: WidgetKind[];
        image_kinds: WidgetKind[];
        plugin: string;
        old_sites: { id: string; name: string; plugin_version: string | null }[];
        /** 0.59.0: los ajustes finos que necesitan el plugin nuevo, su versión y los sitios con uno anterior. */
        look_new?: (keyof WidgetLook)[];
        look_plugin?: string;
        look_old_sites?: { id: string; name: string; plugin_version: string | null }[];
    };
    /**
     * 0.30.0 (W9): el horario del saludo (null = sin guardar, va `default_hours`; un horario por día desde la 0.34.0,
     * `features/settings/hours.ts`), los colores y los sitios con un plugin anterior al `plugin`.
     */
    /** 0.36.0: «Llamar por WhatsApp» se ofrece si algún número tiene las llamadas activas; con un plugin anterior a `plugin` no sale. */
    calls?: {
        available: boolean;
        plugin: string;
        old_sites: { id: string; name: string; plugin_version: string | null }[];
    };
    wa_button?: {
        hours: BusinessHours | null;
        default_hours: BusinessHours;
        brand_color: string | null;
        whatsapp_color: string;
        plugin: string;
        old_sites: { id: string; name: string; plugin_version: string | null }[];
        /** 0.59.0: el plugin con la forma, el tamaño, la sombra, la animación y la posición en el celular. */
        style_plugin?: string;
        old_style_sites?: { id: string; name: string; plugin_version: string | null }[];
    };
}

export interface AbResult {
    leader: string | null;
    runner_up: string | null;
    lift: number | null;
    confidence: number | null;
    significant: boolean;
    enough_data: boolean;
}

export interface WidgetStatsDetail {
    range: { from: string; to: string };
    totals: WidgetStatsRow;
    variants: (WidgetStatsRow & { key: string })[];
    daily: { date: string; views: number; submissions: number }[];
    ab: AbResult | null;
    currency: string;
    winner: WidgetDetail['ab']['winner'];
}

export interface WidgetCaptureRow {
    contact: { id: string; name: string | null; email: string | null } | null;
    variant: string | null;
    was_known: boolean;
    coupon: string | null;
    /** El cupón que la tienda todavía no crea (0.84.0): en camino, o no lo pudo crear. */
    coupon_state?: 'pending' | 'failed' | null;
    prize: string | null;
    answers: Record<string, string> | null;
    captured_at: string;
}

/** Lo que se guarda con «Guardar» (PATCH). */
export interface WidgetDraft {
    name: string;
    site_id: string | null;
    priority: number;
    targeting: Targeting;
    variants: WidgetVariant[];
    consent_config: ConsentConfig;
    coupon_config: CouponConfig;
    quiz: Quiz | null;
    starts_at: string | null;
    ends_at: string | null;
    ab_auto_winner: boolean;
}

/** Resultados del chat de la web (0.26.0, `WebChatStats` del hub): `GET onsite/widgets/{id}/stats` de un `web_chat`. */
export interface WebChatStatsDetail {
    chat: {
        range: { from: string; to: string };
        totals: {
            chats: number;
            ai_only: number;
            with_team: number;
            handoffs: number;
            contacts: number;
            ai_rate: number | null;
            contact_rate: number | null;
            ratings: number;
            rating_avg: number | null;
            rating_happy: number | null;
            orders: number;
            revenue: string;
        };
        daily: { date: string; chats: number }[];
    };
    currency: string;
}
