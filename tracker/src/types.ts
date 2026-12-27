/** Contrato de los datos en la página (docs/api-connector.md §7). */

export interface Consent {
    analytics: boolean;
    marketing: boolean;
    source: string;
}

/**
 * Cómo guarda su respuesta un aviso de cookies (0.84.0): su nombre y tres patrones que se buscan en las cookies ya legibles
 * (respondió, aceptó analítica y aceptó marketing).
 */
export type BannerRow = [source: string, seen: string, analytics: string, marketing: string];

export interface Config {
    siteId: string;
    siteKey: string;
    endpoint: string;
    platform?: 'woocommerce' | 'wordpress' | 'web';
    /** 0.95.0, solo sin nuestro plugin: con qué está hecha la web (`shopify`, `wix`, `other`…). */
    web?: string;
    /** `auto` solo llega a una web sin nuestro plugin: ahí se decide en el navegador. */
    consentMode?: 'strict' | 'informed' | 'auto';
    consent?: Consent;
    /** El aviso que reconoció el plugin y no está en `consent.ts` (0.84.0). */
    consentCookies?: BannerRow[];
    cookieDomain?: string;
    pingUrl?: string;
    waRef?: { enabled?: boolean; format?: string; numbers?: string[] };
    widgetsUrl?: string;
    widgetsJs?: string;
    /** Mi cuenta y el token del programa de puntos (0.30.0, W6); sin él no hay botón de recompensas. */
    account?: Record<string, unknown>;
    pixelsJs?: string;
    pixels?: { meta?: string; tiktok?: string; google?: string };
    /** Los textos del aviso propio (`banner.ts`). */
    banner?: Record<string, string>;
    currency?: string;
}

export interface PageData {
    type?: string;
    objectId?: string | number | null;
    objectType?: string | null;
    name?: string;
    search?: { query?: string; results?: number | null; engine?: string };
    product?: {
        id: string | number;
        variationId?: string | number | null;
        sku?: string | null;
        name?: string;
        price?: string;
        currency?: string;
        categories?: Array<string | number>;
        inStock?: boolean;
    };
}

export interface OrderData {
    eventId?: string;
    orderId?: string;
    value?: string;
    currency?: string;
    /** El pedido ya está pagado: solo entonces el píxel dispara la compra. */
    paid?: boolean;
    token?: string;
}

/** Un toque de marketing (formato `touch` de `_defs.json`, con `at` en ms en la cookie). */
export interface Touch {
    utm?: Record<string, string>;
    click_ids?: Record<string, string>;
    referrer?: string;
    landing?: string;
    /** v4: `?ref=` de un enlace de referido o de afiliado. */
    referral_code?: string;
    at?: number;
}

export type Props = Record<string, unknown>;

export interface Envelope {
    schema_version: 16 | 28;
    event_id: string;
    event: string;
    occurred_at: string;
    source: { type: 'browser'; platform: string; site_id: string; sdk: string };
    identity: Record<string, string>;
    context: Record<string, unknown>;
    properties: Props;
}
