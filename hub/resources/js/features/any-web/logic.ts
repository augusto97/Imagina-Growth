import type { Site, SiteCan, SitePlatform } from '@/api/types';
import type { WebGuide, WebLine, WebLineState } from './types';

/** El orden de la lista «con qué está hecha»: las de aquí primero y la que sirve para cualquiera al final. */
export const PLATFORMS: readonly SitePlatform[] = ['wordpress', 'woocommerce', 'shopify', 'tiendanube', 'wix', 'webflow', 'squarespace', 'other'];

/** Con estas conviene el plugin: hace más y se pone al día solo. */
export const isWordPress = (platform: SitePlatform): boolean => platform === 'wordpress' || platform === 'woocommerce';

/** Las que son una tienda («Tu tienda está en Shopify»). */
export const isShop = (platform: SitePlatform): boolean => platform === 'woocommerce' || platform === 'shopify' || platform === 'tiendanube';

/** Lo que va junto se dice en un solo renglón: las dos cosas salen de lo mismo (el plugin), así que nunca falta una sin la otra. */
const WITH: Partial<Record<SiteCan, SiteCan>> = { live_stock: 'orders', loyalty: 'coupons', restock: 'product_page' };

/** Los renglones de «Qué va a funcionar» o «Qué no»: claves de `abilities.can` en `any-web.json`. */
export const abilityLines = (cans: SiteCan[]): SiteCan[] => [...new Set(cans.map((can) => WITH[can] ?? can))];

/** Cómo está una web con la línea de código, con lo que ya trae la lista de webs. En su página lo dice `site.web.line`. */
export function lineState(site: Pick<Site, 'status' | 'health_status'>): WebLineState {
    const cause = site.health_status?.causes[0]?.key;
    if (site.status === 'disconnected' || cause === 'line_off') return 'off';
    if (cause === 'line_blocked') return 'blocked';
    if (cause === 'line_gone') return 'gone';
    return site.status === 'pending' || cause === 'line_missing' ? 'pending' : 'ok';
}

/** Los pasos que tocan: los de esa plataforma o los de Google Tag Manager. WooCommerce es un WordPress, y Tiendanube trae los dos en los suyos. */
export function guideFor(web: Pick<WebLine, 'guides' | 'via'>, platform: SitePlatform): WebGuide | undefined {
    const own = web.guides[platform === 'woocommerce' ? 'wordpress' : platform];
    return (web.via === 'tag_manager' && own?.tag_manager !== true ? web.guides.tag_manager : own) ?? web.guides.other;
}

/** Mandar el enlace con el mensaje escrito: WhatsApp deja elegir a quién. */
export const whatsappLink = (text: string, url: string): string => `https://wa.me/?text=${encodeURIComponent(`${text} ${url}`)}`;

export const mailLink = (subject: string, text: string, url: string): string => `mailto:?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(`${text}\n\n${url}`)}`;
