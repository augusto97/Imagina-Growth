import type { OnsiteOptions, WidgetDesign, WidgetKind, WidgetStyle } from './types';

/*
 * Galería y editor (0.34.0, revisión de módulos W11): los estilos de diseño, la imagen subida desde el editor y la
 * miniatura de cada plantilla. Lógica pura con pruebas (`design.test.tsx`); las piezas están en `editors/DesignStyle.tsx`
 * y `TemplateThumb.tsx`.
 */

export const STYLES: WidgetStyle[] = ['classic', 'rounded', 'square', 'bold'];

/** Los tipos que usan el estilo y los que llevan imagen, si el hub aún no los dice (los mismos de `WidgetSchema`). */
const STYLE_KINDS: WidgetKind[] = ['popup', 'two_step', 'referral_welcome', 'spin_wheel', 'quiz', 'embedded_form'];
const IMAGE_KINDS: WidgetKind[] = ['popup', 'two_step', 'referral_welcome', 'embedded_form'];

export function usesStyle(kind: WidgetKind, options?: OnsiteOptions): boolean {
    return (options?.design_styles?.kinds ?? STYLE_KINDS).includes(kind);
}

export function usesImage(kind: WidgetKind, options?: OnsiteOptions): boolean {
    return (options?.design_styles?.image_kinds ?? IMAGE_KINDS).includes(kind);
}

export function styleOf(design: Pick<WidgetDesign, 'style'>): WidgetStyle {
    return design.style && STYLES.includes(design.style) ? design.style : 'classic';
}

/** El diseño con el estilo elegido; el clásico no se guarda (es el de siempre). */
export function withStyle(design: WidgetDesign, style: WidgetStyle): WidgetDesign {
    const next = { ...design };
    if (style === 'classic') delete next.style;
    else next.style = style;
    return next;
}

/**
 * La forma de cada estilo para su muestra en el selector: radio del cuadro y del botón (px; 999 = píldora), una franja
 * arriba y el texto del botón en mayúsculas. Son los mismos valores de `WidgetSchema::styleVars` en el hub.
 */
export const STYLE_SHAPES: Record<WidgetStyle, { box: number; button: number; band: boolean; upper: boolean; shadow: boolean }> = {
    classic: { box: 14, button: 8, band: false, upper: false, shadow: true },
    rounded: { box: 24, button: 999, band: false, upper: false, shadow: true },
    square: { box: 0, button: 0, band: false, upper: false, shadow: false },
    bold: { box: 6, button: 6, band: true, upper: true, shadow: true },
};

/** Los sitios que todavía muestran la forma clásica (un plugin anterior al que trae los estilos), solo si se eligió otro. */
export function styleOldSites(options: OnsiteOptions | undefined, siteId: string | null, style: WidgetStyle): { plugin: string; sites: { id: string; name: string; plugin_version: string | null }[] } | null {
    const info = options?.design_styles;
    if (!info || style === 'classic') return null;
    const sites = info.old_sites.filter((s) => siteId === null || s.id === siteId);
    return sites.length > 0 ? { plugin: info.plugin, sites } : null;
}

/** Lo que se puede subir: JPG, PNG o WebP de hasta 5 MB (el hub vuelve a revisar y la reduce). Devuelve el motivo o null. */
export const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

export function imageProblem(file: Pick<File, 'type' | 'size'>): 'type' | 'size' | null {
    if (!IMAGE_TYPES.includes(file.type)) return 'type';
    if (file.size > IMAGE_MAX_BYTES) return 'size';
    return null;
}
