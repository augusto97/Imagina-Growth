import type { WidgetDesign, WidgetKind } from './types';

/**
 * Dónde aparece en la tienda (0.34.0, revisión de módulos W12): el código para poner un widget dentro de una página.
 * El formulario incrustado solo se ve donde está su código; el quiz, también si se muestra «Incrustado en la página»
 * (como popup se abre solo y el código es opcional). El plugin trae además el bloque y el widget de Elementor con el
 * mismo ID. Los demás tipos se muestran solos según la segmentación.
 */
export interface EmbedPlace {
    code: string;
    /** El bloque del editor de WordPress y el widget de Elementor que hacen lo mismo. */
    block: 'form' | 'quiz';
    /** true: sin el código no se ve en ninguna parte. */
    required: boolean;
}

export function embedPlace(kind: WidgetKind, widgetId: string, design?: Pick<WidgetDesign, 'display'> | null): EmbedPlace | null {
    if (!/^wg_[A-Za-z0-9]+$/.test(widgetId)) return null;
    if (kind === 'embedded_form') return { code: `[igr_form id="${widgetId}"]`, block: 'form', required: true };
    if (kind === 'quiz') return { code: `[igr_quiz id="${widgetId}"]`, block: 'quiz', required: design?.display === 'embedded' };
    return null;
}

/**
 * Lo mismo en una web sin nuestro plugin (0.95.0): una etiqueta que la línea de código llena al cargar la página. El JSON lleva comillas dobles: el atributo va
 * con sencillas.
 */
export function slotHtml(slot: 'form' | 'quiz' | 'quote', id: string): string {
    return `<div data-igr-slot="${slot}" data-igr-ctx='{"${slot === 'quote' ? 'calculatorId' : 'widgetId'}":"${id}"}'></div>`;
}

/**
 * Los códigos de los banners: «Arriba de la página» sale solo en los temas que llaman a `wp_body_open` y «Mi cuenta»
 * en la pestaña de Recompensas; con el código se ponen en cualquier otra página (o arriba en un tema que no lo llama).
 */
export const BANNER_SHORTCODES = [
    { key: 'account', code: '[igr_banner]' },
    { key: 'top', code: '[igr_banner placement="top"]' },
] as const;

/** Los tipos de página que solo existen en una tienda (WooCommerce): un negocio de servicios no los ve (0.61.0). */
export const STORE_PAGE_TYPES: readonly string[] = ['product', 'category', 'cart', 'thankyou', 'account'];

/**
 * Los tipos de página que se ofrecen en «Dónde aparece»: sin tienda, sin los de la tienda (salvo uno que ya estuviera
 * marcado, para poder desmarcarlo); los sugeridos al carrito nunca van en el carrito.
 */
export function pageTypesFor(types: readonly string[], kind: WidgetKind, store: boolean, selected: readonly string[] = []): string[] {
    return types.filter((p) => (kind !== 'cart_suggest' || p !== 'cart') && (store || !STORE_PAGE_TYPES.includes(p) || selected.includes(p)));
}

/** Dónde se ve cada tipo en la página, para la miniatura de la lista (0.61.0). */
export type WidgetShape = 'modal' | 'inline' | 'top' | 'bottom' | 'tab' | 'bubble' | 'drawer' | 'badge';

export const KIND_SHAPE: Record<WidgetKind, WidgetShape> = {
    popup: 'modal',
    spin_wheel: 'modal',
    quiz: 'modal',
    referral_welcome: 'modal',
    two_step: 'modal',
    embedded_form: 'inline',
    bar: 'top',
    store_bar: 'top',
    sticky_buy: 'bottom',
    teaser: 'tab',
    wa_widget: 'bubble',
    web_chat: 'bubble',
    cart_suggest: 'drawer',
    popularity: 'badge',
};

/** Dónde se revisa si tu web está conectada: el sitio, si es uno solo; si no, Conexiones (0.84.0). */
export function reviewSitePath(workspaceId: string, sites: readonly { id: string }[]): string {
    return `/w/${workspaceId}/${sites.length === 1 && sites[0] ? `sitios/${sites[0].id}` : 'conexiones'}`;
}
