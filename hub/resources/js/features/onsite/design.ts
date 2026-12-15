import { chatTextColor } from './model';
import type { OnsiteOptions, WidgetDesign, WidgetKind, WidgetLook, WidgetStyle, WidgetTheme } from './types';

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

/** El diseño con el estilo elegido; el clásico no se guarda (es el de siempre). Elegir un estilo quita los ajustes de forma. */
export function withStyle(design: WidgetDesign, style: WidgetStyle): WidgetDesign {
    const next = { ...design };
    if (style === 'classic') delete next.style;
    else next.style = style;
    if (next.look) {
        const look = Object.fromEntries(Object.entries(next.look).filter(([k]) => !(SHAPE_KEYS as readonly string[]).includes(k))) as WidgetLook;
        if (Object.keys(look).length > 0) next.look = look;
        else delete next.look;
    }
    return next;
}

/*
 * Ajustes finos (0.59.0): afinan la forma del estilo (esquinas, botón, sombra, franja y mayúsculas) y suman el tamaño del
 * cuadro, qué tanto se oscurece la página, la letra y el título centrado. Se guarda solo lo que cambia frente al estilo
 * elegido; el hub los vuelve variables CSS (`WidgetSchema::lookVars`).
 */
export const SHAPE_KEYS = ['corners', 'button', 'shadow', 'stripe', 'caps'] as const;
/** Los que necesitan el plugin 0.1.21 (si el hub aún no lo dice: los mismos de `WidgetSchema::LOOK_NEW`). */
export const LOOK_NEW: (keyof WidgetLook)[] = ['width', 'backdrop', 'font', 'align'];
export const CORNERS = { min: 0, max: 32 };

/** Lo que vale cada ajuste con un estilo y sin cambios (la sombra `normal` es la de siempre: no se guarda). */
export interface LookValues {
    corners: number;
    button: NonNullable<WidgetLook['button']>;
    shadow: NonNullable<WidgetLook['shadow']> | 'normal';
    stripe: boolean;
    caps: boolean;
    width: NonNullable<WidgetLook['width']>;
    backdrop: NonNullable<WidgetLook['backdrop']>;
    font: NonNullable<WidgetLook['font']>;
    align: NonNullable<WidgetLook['align']>;
}

export function lookBase(style: WidgetStyle): LookValues {
    const shape = STYLE_SHAPES[style];
    return {
        corners: shape.box,
        button: shape.button >= 999 ? 'pill' : shape.button === 0 ? 'square' : 'match',
        shadow: shape.shadow ? 'normal' : 'none',
        stripe: shape.band,
        caps: shape.upper,
        width: 'normal',
        backdrop: 'normal',
        font: 'site',
        align: 'start',
    };
}

/** Lo que se ve: el estilo con los ajustes guardados encima. */
export function lookOf(design: Pick<WidgetDesign, 'style' | 'look'>): LookValues {
    const base = lookBase(styleOf(design));
    const look = design.look ?? {};
    return {
        corners: typeof look.corners === 'number' ? Math.max(CORNERS.min, Math.min(CORNERS.max, Math.round(look.corners))) : base.corners,
        button: look.button ?? base.button,
        shadow: look.shadow ?? base.shadow,
        stripe: look.stripe ?? base.stripe,
        caps: look.caps ?? base.caps,
        width: look.width ?? base.width,
        backdrop: look.backdrop ?? base.backdrop,
        font: look.font ?? base.font,
        align: look.align ?? base.align,
    };
}

/** El diseño con un ajuste cambiado; lo que vuelve a ser igual al estilo se quita (no se guarda). */
export function withLook<K extends keyof LookValues>(design: WidgetDesign, key: K, value: LookValues[K]): WidgetDesign {
    const base = lookBase(styleOf(design));
    const same = value === base[key] || (key === 'shadow' && value === 'normal');
    const look = Object.fromEntries([...Object.entries(design.look ?? {}).filter(([k]) => k !== key), ...(same ? [] : [[key, value]])]) as WidgetLook;
    const next = { ...design };
    if (Object.keys(look).length > 0) next.look = look;
    else delete next.look;
    return next;
}

/** ¿Algún ajuste cambiado necesita el plugin 0.1.21? Devuelve la versión y los sitios con uno anterior, o null. */
export function lookOldSites(options: OnsiteOptions | undefined, siteId: string | null, design: Pick<WidgetDesign, 'look'>): { plugin: string; sites: { id: string; name: string; plugin_version: string | null }[] } | null {
    const info = options?.design_styles;
    const keys = info?.look_new ?? LOOK_NEW;
    if (!info?.look_plugin || !design.look || !keys.some((k) => design.look?.[k] !== undefined)) return null;
    const sites = (info.look_old_sites ?? []).filter((s) => siteId === null || s.id === siteId);
    return sites.length > 0 ? { plugin: info.look_plugin, sites } : null;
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

/** Dónde puede ir cada tipo en la pestaña Diseño (el botón de WhatsApp y el chat tienen su propio editor). */
const POSITIONS: Partial<Record<WidgetKind, string[]>> = {
    popup: ['center', 'corner', 'fullscreen'],
    two_step: ['center', 'corner', 'fullscreen'],
    spin_wheel: ['center', 'corner', 'fullscreen'],
    referral_welcome: ['center', 'corner', 'fullscreen'],
    quiz: ['center', 'corner', 'fullscreen'],
    bar: ['top', 'bottom'],
    teaser: ['left', 'right'],
    store_bar: ['top', 'bottom'],
};

export function designPositions(kind: WidgetKind): string[] {
    return POSITIONS[kind] ?? [];
}

/** Los que eligen distribución e imagen (los mismos de `WidgetSchema::IMAGE_KINDS`). */
export function hasLayout(kind: WidgetKind): boolean {
    return IMAGE_KINDS.includes(kind);
}

/** ¿Oscurece la página detrás? Solo los diálogos en el centro o a pantalla completa (no en la esquina ni incrustados). */
export function hasBackdrop(kind: WidgetKind, design: Pick<WidgetDesign, 'position' | 'display'>): boolean {
    if (!['popup', 'two_step', 'spin_wheel', 'referral_welcome', 'quiz'].includes(kind)) return false;
    if (kind === 'quiz' && design.display === 'embedded') return false;
    return (design.position ?? 'center') !== 'corner';
}

/** Los colores con el de tu marca en el botón y su texto legible (4,5:1); el fondo y el texto no cambian. */
export function brandTheme(theme: WidgetTheme, brand: string): WidgetTheme {
    if (!/^#[0-9a-f]{6}$/i.test(brand)) return theme;
    const accent = brand.toUpperCase();
    return { ...theme, accent, accent_text: chatTextColor(accent) === '#ffffff' ? '#FFFFFF' : '#111827' };
}
