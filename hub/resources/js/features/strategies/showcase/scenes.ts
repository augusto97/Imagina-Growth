import type { NavAudience, NavGroup } from '@/components/layout/nav';
import type { StrategyGoal, StrategyKey, StrategySummary } from '../types';

/*
 * Qué se ve en la vista previa de cada estrategia y de cada herramienta de Estrategias (0.26.1, pedido de clientes: «que
 * se vea antes qué módulo voy a activar»). Lógica pura, con pruebas en showcase.test.tsx: aquí solo se decide la escena
 * (una maqueta de `Scenes.tsx`), su variante de tienda o de servicios y dónde lo ve la persona (el pie). Los textos de
 * las maquetas están en `strategies.showcase`.
 */

/** El lienzo de las maquetas: se dibujan a 320 × 144 y `Showcase` las escala al ancho disponible. */
export const CANVAS_W = 320;
export const CANVAS_H = 144;

/** Las maquetas (`Scenes.tsx`). `message` es la historia «pasa esto → le llega este WhatsApp». */
export type SceneKind =
    | 'popup'
    | 'wheel'
    | 'waButton'
    | 'quiz'
    | 'webChat'
    | 'message'
    | 'backInStock'
    | 'rewards'
    | 'referral'
    | 'reviews'
    | 'nps'
    | 'mapReviews'
    | 'aiChat'
    | 'afterHours'
    | 'inbox'
    | 'adsSignal'
    | 'audience'
    | 'qualify'
    | 'quote'
    | 'flow'
    | 'campaign'
    | 'calendar'
    | 'templates'
    | 'landing'
    | 'qr'
    | 'leadAd'
    | 'recommend'
    | 'banner';

/** Tienda o servicios: a un negocio sin tienda nunca se le muestran carritos, pedidos ni precios de productos. */
export type ShowcaseVariant = 'store' | 'services';

/** Dónde lo ve la persona (el pie de la vista previa). */
export type ShowcasePlace = 'web' | 'whatsapp' | 'chats' | 'team' | 'ads' | 'panel';

/** Lo que va pegado al mensaje en una historia (`message`). `cart`, `pay` y `product` son solo de tienda. */
export type StoryCard = 'cart' | 'pay' | 'product' | 'coupon' | 'stars' | 'buttons' | 'event' | 'property' | 'doc' | 'none';

export const STORE_ONLY_CARDS: readonly StoryCard[] = ['cart', 'pay', 'product'];

export interface SceneSpec {
    scene: SceneKind;
    place: ShowcasePlace;
    /** Solo en `message`: la historia (clave de `strategies.showcase.stories`) y lo que lleva pegado. */
    story?: string;
    card?: StoryCard;
    /** Cuántos botones de respuesta lleva (`card: 'buttons'`), de 1 a 3. */
    buttons?: number;
    /** El mensaje lo escribe la IA (insignia con chispa). */
    ai?: boolean;
    /** La historia para un negocio de servicios, si cambia (estrategias que sirven a los dos). */
    servicesStory?: string;
    /** El descuento con el que viene (el de la biblioteca del hub), cuando la escena muestra un cupón. */
    percent?: number;
    /** La historia sin el cupón, si se puede quitar (0.84.0). */
    plainStory?: string;
}

/** El descuento de las escenas que no dicen otro. */
export const SAMPLE_PERCENT = 10;

/** Un mensaje que sale solo: la historia con su tarjeta. */
function story(key: string, card: StoryCard, extra: Partial<SceneSpec> = {}): SceneSpec {
    return { scene: 'message', place: 'whatsapp', story: key, card, ...extra };
}

/** La escena de cada estrategia. `Record` completo: una estrategia nueva sin vista previa no compila. */
export const STRATEGY_SCENES: Record<StrategyKey, SceneSpec> = {
    abandoned_cart: story('abandoned_cart', 'cart'),
    abandoned_checkout: story('abandoned_checkout', 'cart'),
    payment_pending: story('payment_pending', 'pay'),
    cod_confirm: story('cod_confirm', 'buttons', { buttons: 2 }),
    browse_abandonment: story('browse_abandonment', 'product'),
    second_purchase: story('second_purchase', 'product'),
    replenishment: story('replenishment', 'product'),
    winback: story('winback', 'coupon', { percent: 15, plainStory: 'winback_plain' }),
    ai_reactivate: story('ai_reactivate', 'none', { ai: true, servicesStory: 'ai_reactivate_services' }),
    back_in_stock: { scene: 'backInStock', place: 'web' },
    periodic_service: story('periodic_service', 'buttons', { buttons: 2 }),
    services_reactivation: story('services_reactivation', 'buttons', { buttons: 1 }),
    cross_sell: story('cross_sell', 'product'),
    loyalty_points: { scene: 'rewards', place: 'web' },
    birthday: story('birthday', 'coupon'),
    referrals: { scene: 'referral', place: 'web' },
    first_purchase_anniversary: story('first_purchase_anniversary', 'coupon'),
    new_client_welcome: story('new_client_welcome', 'buttons', { buttons: 2 }),
    welcome_popup: { scene: 'popup', place: 'web' },
    whatsapp_button: { scene: 'waButton', place: 'web' },
    product_quiz: { scene: 'quiz', place: 'web' },
    review_request: story('review_request', 'stars'),
    nps: { scene: 'nps', place: 'whatsapp' },
    google_reviews: { scene: 'mapReviews', place: 'whatsapp' },
    post_service: story('post_service', 'stars'),
    delivery_check: story('delivery_check', 'buttons', { buttons: 2 }),
    ai_sales_agent: { scene: 'aiChat', place: 'chats' },
    inbox_assignment: { scene: 'inbox', place: 'team' },
    after_hours: { scene: 'afterHours', place: 'chats' },
    web_chat: { scene: 'webChat', place: 'web' },
    ads_conversions: { scene: 'adsSignal', place: 'ads' },
    ads_audiences: { scene: 'audience', place: 'ads' },
    service_lead: story('service_lead', 'buttons', { buttons: 2 }),
    lead_nurture: story('lead_nurture', 'doc'),
    quote_followup: story('quote_followup', 'doc'),
    chat_qualification: { scene: 'qualify', place: 'chats' },
    appointment_reminders: story('appointment_reminders', 'buttons', { buttons: 2 }),
    appointment_confirmation: story('appointment_confirmation', 'event'),
    no_show_recovery: story('no_show_recovery', 'buttons', { buttons: 1 }),
    event_registration: story('event_registration', 'event'),
    enrollment_followup: story('enrollment_followup', 'buttons', { buttons: 1 }),
    property_interest: story('property_interest', 'property'),
    lost_lead_revival: story('lost_lead_revival', 'none', { ai: true }),
    renewal: story('renewal', 'buttons', { buttons: 1 }),
    quote_calculator: { scene: 'quote', place: 'web' },
};

/** La escena de cada herramienta de Estrategias (claves de `NavItem` con `group`). */
export const TOOL_SCENES: Record<string, SceneSpec> = {
    flows: { scene: 'flow', place: 'panel' },
    campaigns: { scene: 'campaign', place: 'whatsapp' },
    calendar: { scene: 'calendar', place: 'panel' },
    templates: { scene: 'templates', place: 'whatsapp' },
    onsite: { scene: 'wheel', place: 'web' },
    capturePages: { scene: 'landing', place: 'web' },
    whatsappLinks: { scene: 'qr', place: 'whatsapp' },
    leadAds: { scene: 'leadAd', place: 'ads' },
    quotes: { scene: 'quote', place: 'web' },
    recommendations: { scene: 'recommend', place: 'web' },
    watches: { scene: 'backInStock', place: 'web' },
    banners: { scene: 'banner', place: 'web' },
    loyalty: { scene: 'rewards', place: 'web' },
    referrals: { scene: 'referral', place: 'web' },
    reviews: { scene: 'reviews', place: 'web' },
};

/** Si mañana aparece una herramienta sin escena propia: la de su grupo (nunca un hueco). */
const GROUP_SCENES: Record<NavGroup, SceneSpec> = {
    messages: { scene: 'flow', place: 'panel' },
    capture: { scene: 'popup', place: 'web' },
    sell: { scene: 'recommend', place: 'web' },
    loyalty: { scene: 'rewards', place: 'web' },
};

/** Si mañana aparece una estrategia sin escena propia: la de su objetivo (nunca un hueco). */
const GOAL_SCENES: Record<StrategyGoal, SceneSpec> = {
    recover_sales: { scene: 'flow', place: 'panel' },
    sell_again: { scene: 'flow', place: 'panel' },
    loyalty: { scene: 'rewards', place: 'web' },
    capture: { scene: 'popup', place: 'web' },
    reputation: { scene: 'reviews', place: 'web' },
    attention: { scene: 'aiChat', place: 'chats' },
    ads: { scene: 'adsSignal', place: 'ads' },
    services: { scene: 'flow', place: 'panel' },
};

/** La escena de una estrategia; la clave viene del hub y puede ser una que esta versión de la SPA aún no conoce. */
export function strategyScene(key: string, goal?: StrategyGoal | null): SceneSpec {
    const scenes: Partial<Record<string, SceneSpec>> = STRATEGY_SCENES;
    return scenes[key] ?? (goal ? GOAL_SCENES[goal] : { scene: 'flow', place: 'panel' });
}

export function toolScene(key: string, group?: NavGroup | null): SceneSpec {
    const scenes: Partial<Record<string, SceneSpec>> = TOOL_SCENES;
    return scenes[key] ?? (group ? GROUP_SCENES[group] : { scene: 'flow', place: 'panel' });
}

/**
 * Tienda o servicios para una estrategia: la de tienda (carritos, pedidos) siempre se ve como tienda; la de servicios,
 * como servicios; la que sirve a los dos, según el negocio (sin tienda → servicios).
 */
export function strategyVariant(strategy: Pick<StrategySummary, 'business_types'>, business: { store: boolean }): ShowcaseVariant {
    const types = strategy.business_types;
    if (!types.includes('services')) return 'store';
    if (!types.includes('store')) return 'services';
    return business.store ? 'store' : 'services';
}

/** La clave de la historia (`strategies.showcase.stories.<clave>`) en esa variante. */
export function storyFor(spec: SceneSpec, variant: ShowcaseVariant, percent: number | null = spec.percent ?? SAMPLE_PERCENT): string | null {
    if (!spec.story) return null;
    if (percent === 0 && spec.plainStory) return spec.plainStory;
    return variant === 'services' && spec.servicesStory ? spec.servicesStory : spec.story;
}

/** Tienda o servicios para una herramienta: la de un solo tipo, ese; la de los dos, según el negocio. */
export function toolVariant(item: { audience?: NavAudience }, business: { store: boolean }): ShowcaseVariant {
    if (item.audience === 'store') return 'store';
    if (item.audience === 'services') return 'services';
    return business.store ? 'store' : 'services';
}

/** La tarjeta de la historia en esa variante: en servicios, lo de tienda (carrito, pago, producto) no se pinta; sin descuento, el cupón tampoco. */
export function cardFor(spec: SceneSpec, variant: ShowcaseVariant, percent: number | null = spec.percent ?? SAMPLE_PERCENT): StoryCard {
    const card = spec.card ?? 'none';
    if (card === 'coupon' && percent === 0) return 'none';
    return variant === 'services' && STORE_ONLY_CARDS.includes(card) ? 'none' : card;
}

/** Los montos de ejemplo de las maquetas en la moneda del negocio (pesos colombianos, mexicanos o dólares). */
export function sampleAmount(cop: number, currency: string): number {
    if (currency === 'MXN') return Math.max(1, Math.round(cop / 200 / 10) * 10);
    if (currency === 'USD') return Math.max(1, Math.round(cop / 4000));
    return cop;
}
