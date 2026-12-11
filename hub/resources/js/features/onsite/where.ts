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
 * Los códigos de los banners: «Arriba de la página» sale solo en los temas que llaman a `wp_body_open` y «Mi cuenta»
 * en la pestaña de Recompensas; con el código se ponen en cualquier otra página (o arriba en un tema que no lo llama).
 */
export const BANNER_SHORTCODES = [
    { key: 'account', code: '[igr_banner]' },
    { key: 'top', code: '[igr_banner placement="top"]' },
] as const;
