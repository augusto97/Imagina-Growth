/* Contrato de widgets.json y de los endpoints públicos (docs/api-connector.md §8.3). */

export interface Field {
    key: string;
    type?: string;
    required?: boolean;
    label?: string;
    placeholder?: string;
    options?: { key: string; label: string }[];
}

export interface ConsentText {
    channel: string;
    label: string;
    version?: string;
}

/** Paso de un formulario de varios pasos (cada paso se envía con su `step`). */
export interface Step {
    title?: string;
    body?: string;
    fields?: Field[];
    consents?: ConsentText[];
    cta?: string;
    /** Botón para saltarse el paso (dos pasos: «No, gracias» en el del WhatsApp). */
    no?: string;
}

export interface Content {
    title?: string;
    body?: string;
    fields?: Field[];
    consents?: ConsentText[];
    cta?: string;
    success?: string;
    slices?: { key: string; label: string }[];
    steps?: Step[];
    /** bar sin campos: a dónde lleva el botón. */
    url?: string;
    /** teaser: texto de la pestaña. */
    teaser?: string;
    image?: string;
    /** Letra pequeña debajo del formulario (p. ej. el aviso de privacidad). */
    footer?: string;
    /** Popup, teaser, ruleta, dos pasos y bienvenida (0.30.0, W4): «No, gracias», que cierra y respeta la frecuencia. */
    decline?: string;
    /** «Recíbelo por WhatsApp» (0.30.0, W3): el número del negocio, el botón y el mensaje prellenado. */
    claim?: { number: string; label?: string; text?: string };
    /** Chat de la web (docs/diseno/chat-web.md §3.5): estado de la cabecera, saludo, caja de texto y apertura cuando duda. */
    subtitle?: string;
    greeting?: string;
    placeholder?: string;
    /** «Seguir por WhatsApp» en el inicio y en el menú del chat (con el número del canal de WhatsApp del negocio). */
    whatsapp?: boolean;
    proactive?: { enabled?: boolean; delay?: number; page_types?: string[]; text?: string };
    /** Chat de la web (0.26.0, chat-web.md §7): texto del botón con etiqueta y preguntas sugeridas del inicio. */
    launcher_text?: string;
    suggestions?: string[];
    /** Cuándo ofrecer «Déjanos tu WhatsApp o correo»: al pasar a una persona, después de la primera respuesta o solo en el menú. */
    contact?: 'handoff' | 'early' | 'off';
    /** «¿Cómo te atendimos?» al cerrar la conversación. */
    rating?: boolean;
    /** Sonido suave con cada respuesta (el visitante lo puede silenciar). */
    sound?: boolean;
    /**
     * Chat de la web (0.59.0): el nombre del agente en el chat (manda sobre el del agente con IA) y los textos de las
     * tarjetas de WhatsApp, del contacto y de la calificación; sin la llave, los de fábrica.
     */
    agent_name?: string;
    whatsapp_title?: string;
    whatsapp_body?: string;
    contact_title?: string;
    contact_body?: string;
    rating_title?: string;
    rating_body?: string;
    /**
     * Conversión en la tienda (0.55.0). `store_bar`: el modo, el texto (`{faltan}`, `{minimo}`, `{tiempo}`) y el de
     * «listo» (`{dia}`), el monto del envío gratis, la hora de corte y los días de despacho (1 = lunes … 7 = domingo).
     */
    mode?: 'free_shipping' | 'ships_today' | 'countdown';
    text?: string;
    done_text?: string;
    amount?: string | null;
    cutoff?: string;
    ship_days?: number[];
    /** `sticky_buy`: el precio junto al nombre. */
    show_price?: boolean;
    /** `cart_suggest`: cuántos productos (1 a 4). */
    limit?: number;
    /** `popularity`: qué cifra (unidades vendidas o vistas de la ficha) y desde cuánto se muestra (nunca menos de 3). */
    metric?: 'sold_30d' | 'sold_7d' | 'views_30d';
    min?: number;
}

export interface Design {
    layout?: 'center' | 'corner' | 'fullscreen' | null;
    position?: 'top' | 'bottom' | 'left' | 'right' | null;
    bg?: string;
    text?: string;
    accent?: string;
    accent_text?: string;
    image?: string | null;
    image_layout?: 'text_only' | 'image_top' | 'image_left';
    /** Solo el quiz: popup o incrustado. */
    display?: 'popup' | 'embedded' | null;
    /** 0.34.0 (W11): el estilo de diseño como variables CSS fijas del hub (`--r`, `--br`, `--ir`, `--sh`, `--bt`, `--tt`, `--fw`). */
    vars?: Record<string, string>;
    /** Chat de la web: el color de la marca. */
    color?: string;
    /** Chat de la web (0.26.0): tema del panel, forma del botón, foto del agente (https) y separación del borde en px. */
    mode?: 'light' | 'dark' | 'auto';
    /** `rounded` (0.59.0): cuadrado redondeado con el ícono. En el botón de WhatsApp, `icon` o `rounded` lo dejan sin texto. */
    launcher?: 'icon' | 'label' | 'rounded';
    avatar?: string | null;
    offset_bottom?: number;
    offset_side?: number;
    /**
     * A la medida (0.59.0, plugin 0.1.21, `LauncherStyle` en el hub): solo llega lo que cambia respecto a lo de fábrica.
     * `icon`: el trazo del ícono del chat; `launcher_image`: una imagen https en el botón; `animation`: llamar la
     * atención tres veces a los `delay` segundos; `appear` y `auto_open` (solo el chat, solo en el computador y una vez
     * por sesión): a los N segundos (`time`) o al bajar el N % de la página (`scroll`); `mobile_position`: el lado en el
     * celular; `badge: false`: sin el contador de no leídos; `header_always`: la cabecera de color también en la
     * conversación. Lo visual va en `vars` (`--bs`, `--br`, `--lb`, `--lf`, `--sh`, `--obm`, `--osm`, `--pw`, `--ph`,
     * `--pr`, `--ff`, `--hb`, `--hf`, `--vb`, `--vf`, `--ab`, `--af`, y en el de WhatsApp `--ob` y `--os`).
     */
    icon?: string;
    launcher_image?: string;
    animation?: { kind?: string; delay?: number };
    appear?: Rule;
    auto_open?: Rule;
    mobile_position?: 'left' | 'right';
    badge?: boolean;
    header_always?: boolean;
}

/** Cuándo aparece o se abre (0.59.0): a los `value` segundos o al bajar el `value` % de la página. */
export interface Rule {
    mode?: 'time' | 'scroll';
    value?: number;
}

export interface Variant {
    key: string;
    weight?: number;
    design?: Design;
    content?: Content;
}

export interface Targeting {
    /** `value`: segundos (time), porcentaje (scroll) o el selector CSS del elemento que lo abre (click). */
    trigger?: { type?: 'exit_intent' | 'time' | 'scroll' | 'immediate' | 'click'; value?: number | string | null };
    pages?: { include?: string[]; exclude?: string[] };
    page_types?: string[];
    devices?: string[];
    new_visitors?: boolean | null;
    utm?: Record<string, string>;
    referral?: boolean | null;
    countries?: string[];
    /** 0.55.0: ciudades del visitante (`visitor.json`), sin importar mayúsculas ni tildes. */
    cities?: string[];
    segments?: string[];
    cart_value_min?: string | null;
    hide_for_subscribers?: boolean;
    /** 0.78.0: da un cupón «solo para quien no ha comprado»; no se le muestra a un comprador (`visitor.json`). */
    no_buyers?: boolean;
    frequency?: { max_views?: number; cooldown_days?: number };
}

export interface Question {
    id: string;
    text: string;
    /** `image`: la foto de la opción (0.34.0, W12; https o subida al hub). */
    options: { key: string; label: string; next?: string | null; image?: string | null }[];
}

export interface WidgetCfg {
    id: string;
    kind: string;
    slot?: string | null;
    variants?: Variant[];
    targeting?: Targeting;
    content?: Content;
    design?: Design;
    quiz?: { questions: Question[] };
    /** Botón de WhatsApp; desde la 0.30.0 (W9) con su color ya legible, el horario para el saludo y el texto de la ficha. */
    /** `call`: «Llamar por WhatsApp» (0.36.0, plugin 0.1.13): el enlace `wa.me/call/…` y su texto, solo si el hub lo decide. */
    wa?: { number: string; text?: string; position?: 'left' | 'right'; bg?: string; fg?: string; hours?: WaHours | null; product?: string | null; call?: { url: string; label: string } | null };
    chat?: ChatCfg;
    /** Solo `store_bar` (0.55.0): la zona horaria del negocio, sus festivos `YYYY-MM-DD` y el fin del widget en UTC. */
    store?: { tz?: string; off?: string[]; ends?: string | null };
    [k: string]: unknown;
}

/**
 * El horario del negocio para el saludo del botón de WhatsApp (api-connector.md §8.3): zona horaria, días (1 = lunes …
 * 7 = domingo), inicio y fin en minutos, festivos `YYYY-MM-DD` y los textos (abierto; cerrado hoy, mañana u otro día).
 */
export interface WaHours {
    tz: string;
    days: number[];
    start: number;
    end: number;
    off: string[];
    open: string;
    closed: string[];
}

/** Lo que `widgets.json` agrega a un `web_chat` (docs/diseno/chat-web.md §3.5). */
export interface ChatCfg {
    agent_name?: string;
    whatsapp_number?: string | null;
    /** «Llamar por WhatsApp» en el menú del chat (0.36.0, plugin 0.1.13): el enlace `wa.me/call/…`, solo si el hub lo decide. */
    whatsapp_call?: string | null;
    privacy_url?: string | null;
    /** La página de peticiones, quejas y reclamos al pie (0.91.0, plugin 0.1.32), con el nombre que le puso el negocio: solo si el hub lo decide. */
    cases_url?: string | null;
    cases_label?: string | null;
    /** Texto legal vigente de cada canal: `{email: {label, version}, whatsapp: {…}}` (o la lista de siempre). */
    consent?: Record<string, { label?: string; version?: string } | null> | ConsentText[];
    /** 0.59.0: con «En línea según el horario», el horario del negocio (`open` es el subtítulo; `closed`, fuera de horario). */
    hours?: WaHours | null;
}

/** Comprobar quién es en el chat (0.90.0, api-connector.md §8.4): lo que la tarjeta tiene que mostrar ahora. */
export interface ChatCheck {
    /** `to`: su correo o su WhatsApp; `code`: el código; `locked`: venció y hay que hacerlo otra vez; `done`: ya lo comprobó. */
    step: 'to' | 'code' | 'locked' | 'done';
    /** Por dónde le puede llegar: `email`, `whatsapp`. */
    via?: string[];
    channel?: string | null;
    /** El correo o el WhatsApp, tapado. */
    to?: string | null;
    /** Los intentos que le quedan, y los segundos para que venza y para pedir otro. */
    left?: number;
    expires_in?: number;
    resend_in?: number;
    locked?: boolean;
    /** Lo que hay que decirle del código o del correo que escribió en el mensaje. */
    error?: string;
}

/** Lo que contestan `chat/check`, `chat/check/code` y `chat/check/end`. */
export interface CheckAnswer {
    message?: string;
    error?: string;
    check?: ChatCheck | null;
}

/** Lo que `igr-w-chat.js` le presta a la tarjeta (`igr-w-verify.js`), con lo que hay que mostrar en `k`. */
export interface ChatUi {
    k: ChatCheck | null;
    list: HTMLElement;
    /** El menú del chat: ahí va «Salir de este chat». */
    mu: HTMLElement;
    ta: HTMLElement;
    /** Una petición de la tarjeta (`chat/check…`): el chat pone su código, sigue con el nuevo si lo trae y se encarga del `401`. */
    ask(path: string, body: Record<string, unknown>): Promise<Res<CheckAnswer>>;
    /** Olvida este chat y empieza otro. */
    restart(): void;
    paint(): void;
    down(): void;
    uuid(): string;
}

/** Widget ya resuelto: variante elegida y contenido combinado. */
export interface Live {
    id: string;
    kind: string;
    variant: string | null;
    content: Content;
    design: Design;
    raw: WidgetCfg;
}

export interface Product {
    id: string;
    name: string;
    price?: string;
    regular_price?: string | null;
    sale_price?: string | null;
    /** Su precio se muestra con «+ IVA» (0.98.0). */
    plus_tax?: boolean;
    currency?: string;
    image?: string | null;
    url: string;
    rating_avg?: number | null;
    rating_count?: number | null;
    /** Simple y con stock (0.34.0, W8): «Agregar al carrito» desde la tarjeta. */
    quick_add?: boolean;
}

export interface Coupon {
    code: string;
    description?: string;
    expires_at?: string | null;
    /** Segundos que le quedan (0.30.0): con 48 h o menos, cuenta regresiva. */
    expires_in?: number | null;
}

export interface SubmitResult {
    ok?: boolean;
    message?: string;
    coupon?: Coupon;
    /** La tienda no alcanzó a crear el cupón (0.84.0): su ID, para preguntar por él, y por dónde le llega (`null`: por ningún lado). */
    pending?: { coupon: string; sent_by?: string | null };
    /** El widget da cupón y no se pudo crear (0.84.0): puede pedirlo otra vez. */
    retry?: boolean;
    /** Regalo del amigo referido cuando el widget también da su propio cupón. */
    referral_coupon?: Coupon;
    prize?: { key: string; label: string };
    products?: Product[];
    double_opt_in?: boolean;
    errors?: Record<string, string[] | string>;
    error?: { code?: string; message?: string } | string;
}

export interface Visitor {
    known?: boolean;
    returning?: boolean;
    subscribed?: Record<string, boolean>;
    country?: string | null;
    /** 0.55.0: solo si algún widget usa ciudades (en minúsculas y sin tildes). */
    city?: string | null;
    segments?: string[];
    /** 0.78.0: ya compró; solo si algún widget es para quien no ha comprado. */
    buyer?: boolean;
}

export interface Res<T> {
    status: number;
    data: T;
}

/** El color de la marca del negocio y su texto legible (4,5:1), ya calculados en el hub. */
export interface StoreTheme {
    accent?: string;
    accent_text?: string;
}

/** Lo que el runtime comparte con cada paquete de widgets. */
export interface Ctx {
    base: string;
    currency: string;
    pageType: string;
    aid(): string | null;
    token(): string | undefined;
    ref(): string | null;
    track(name: 'widget.shown' | 'widget.submitted' | 'widget.closed', w: Live): void;
    /**
     * Registra la vista, el cierre o el envío para la frecuencia. `claim` (0.84.0): abrió WhatsApp y falta que envíe el
     * mensaje; cuenta como un cierre. `again`: se quedó sin su cupón y le sale otra vez.
     */
    mark(w: Live, what: 'view' | 'close' | 'submit' | 'claim' | 'again'): void;
    get<T>(path: string, q?: Record<string, unknown>): Promise<Res<T>>;
    post<T>(path: string, body: Record<string, unknown>): Promise<Res<T>>;
    /** Otro paquete, cuando hace falta (0.90.0: el chat pide el de comprobar quién es). `undefined` si no se pudo bajar. */
    need(kind: string): Promise<Renderer | undefined>;
    /**
     * Botón flotante (0.84.0): los que caen en la misma esquina quedan uno encima del otro. `n` es su puesto (0 chat, 1
     * WhatsApp, 2 recompensas, 3 quiz, 4 recordatorio) y `top`, lo más alto de su grupo. Sus estilos suman `--igs`.
     */
    stack(n: number, el: HTMLElement, top?: HTMLElement): void;
    pageUrl(): string;
    widget(id: string): WidgetCfg | undefined;
    live(w: WidgetCfg): Live;
    consents: ConsentText[];
    /** El color de la tienda (`theme` de `widgets.json`, W2): solo si el negocio tiene color de marca. */
    theme?: StoreTheme;
    /** `widgets`: el comerciante dejó activa la atribución de WhatsApp (aunque no haya números locales). */
    waRef?: { enabled?: boolean; format?: string; widgets?: boolean };
    flush(): void;
}

/** Devuelve `false` si todavía no se ve (0.55.0): el runtime no cuenta la vista y el paquete la cuenta al aparecer. */
export type Renderer = (host: HTMLElement | null, w: Live | null, x: Ctx, slotCtx: Record<string, unknown>) => void | boolean;

/**
 * Avisos del navegador (0.57.0, plugin 0.1.20): `push` de `widgets.json` (solo con el push encendido en el hub y el
 * plugin ≥ 0.1.20) y la API que `igr-push.js` deja en `window.igrPush` para los otros paquetes («Avísame»).
 */
export interface PushCfg {
    /** Llave pública VAPID del sitio (base64url). */
    key?: string;
    /** Dónde preguntar: la tarjeta del carrito y del pago, y «Avísame en este navegador». */
    ask?: { cart?: boolean; watch?: boolean };
    prompt?: { title?: string; body?: string; accept?: string; dismiss?: string };
    /** URL de `POST /p/{clave}/push/subscribe`. */
    subscribe?: string;
}

export interface PushSub {
    id: string;
    token: string;
}

export interface IgrPush {
    /** ¿Se puede pedir el permiso aquí? Con `cart` o `watch`, además, que el hub pregunte ahí (`ask`). */
    available(source?: string): boolean;
    /** Pide el permiso (llamarla dentro del toque de la persona), suscribe y lo manda al hub; `null` si no se pudo. */
    subscribe(source: string, text?: string): Promise<PushSub | null>;
}
