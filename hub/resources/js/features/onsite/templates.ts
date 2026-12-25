import type { OnsiteOptions, WidgetTemplate } from './types';
import { couponsWork, kindWorks } from './webs';

/* Galería de plantillas (WidgetTemplates en el hub): cuáles ver y en qué orden según el tipo de negocio. */

export type TemplateObjective = WidgetTemplate['objective'];

/**
 * Orden de la galería: lo que más rinde primero. Un negocio sin tienda empieza por el contacto, el chat con su agente y
 * WhatsApp. El chat de la web (`web_chat`, 0.21.0) va después del cupón por WhatsApp en una tienda; los de conversión en
 * la tienda (0.55.0, objetivo «Vender más»), después de recuperar a quien se va.
 */
const STORE_ORDER = [
    'whatsapp_coupon',
    'web_chat',
    'exit_coupon',
    'free_shipping_progress',
    'cart_suggest',
    'sticky_buy',
    'spin_wheel',
    'product_quiz',
    'popularity',
    'ships_today',
    'countdown_bar',
    'survey',
    'two_step',
    'newsletter',
    'wa_button',
    'shipping_bar',
];
const SERVICES_ORDER = ['contact_form', 'web_chat', 'wa_button', 'callback', 'exit_info'];

/**
 * Las plantillas que aplican: una tienda ve las suyas (con cupón, quiz y catálogo) y las de los dos; un negocio sin tienda,
 * las de servicios y las de los dos, nunca una con cupón. Con los dos tipos (o sin saberlo) se ven todas. Con `webs` (0.95.0), sin las que no
 * salen en ninguna de sus webs; y una tienda que no puede crear cupones ve también las de pedir que la llamen o le escriban.
 */
export function templatesFor(all: readonly WidgetTemplate[], audience: { store: boolean; services: boolean }, webs?: Pick<OnsiteOptions, 'sites' | 'needs' | 'coupons'>): WidgetTemplate[] {
    const coupons = audience.store && (!webs || couponsWork(webs));
    const services = audience.services || !coupons;
    const fits = (tpl: WidgetTemplate) => (tpl.audience === 'both' || (tpl.audience === 'store' && audience.store) || (tpl.audience === 'services' && services)) && (!webs || kindWorks(webs, tpl.kind));
    const order = audience.store && !audience.services ? STORE_ORDER : !audience.store && audience.services ? SERVICES_ORDER : [...SERVICES_ORDER, ...STORE_ORDER];
    const rank = (key: string) => {
        const i = order.indexOf(key);
        return i === -1 ? order.length : i;
    };
    return all
        .filter(fits)
        .filter((tpl) => coupons || !tpl.gives_coupon)
        .sort((a, b) => rank(a.key) - rank(b.key));
}
