import { derivePalette, FACTORY_PRIMARY, HEX_COLOR, type BrandPalette, type BrandRadius } from '@/lib/brandPalette';
import type { BrandAssetKind, BrandingValues, PlatformBranding } from './brand-api';

/*
 * Plataforma → Marca: la lógica pura de la pestaña (con pruebas en brand.test.tsx). Los tokens salen de
 * `lib/brandPalette.ts`, el mismo cálculo que el hub usa para el HTML: lo que se ve en la vista previa es lo que se guarda.
 */

/** Los límites del hub (`BrandAssets::MAX_BYTES`): 1 MB para los logos y el ícono, 256 KB para el favicon. */
export const MAX_BYTES: Record<BrandAssetKind, number> = { logo_light: 1024 * 1024, logo_dark: 1024 * 1024, icon: 1024 * 1024, favicon: 256 * 1024 };

/** Los tipos que acepta cada archivo (el hub revisa el contenido, no solo el nombre). */
export const ACCEPT: Record<BrandAssetKind, string> = {
    logo_light: 'image/png,image/webp,image/svg+xml,.png,.webp,.svg',
    logo_dark: 'image/png,image/webp,image/svg+xml,.png,.webp,.svg',
    icon: 'image/png,image/webp,image/svg+xml,.png,.webp,.svg',
    favicon: 'image/png,image/webp,image/svg+xml,image/x-icon,image/vnd.microsoft.icon,.png,.webp,.svg,.ico',
};

const EXTENSIONS: Record<BrandAssetKind, readonly string[]> = {
    logo_light: ['png', 'webp', 'svg'],
    logo_dark: ['png', 'webp', 'svg'],
    icon: ['png', 'webp', 'svg'],
    favicon: ['png', 'webp', 'svg', 'ico'],
};

/** Colores para empezar: se ven bien en claro y en oscuro (el de fábrica primero). */
export const SUGGESTED_COLORS = ['#6051D9', '#2563EB', '#0E7C86', '#15803D', '#C2410C', '#BE185D', '#1F2937'] as const;

export const RADIUS_OPTIONS: readonly BrandRadius[] = ['sharp', 'soft', 'round'];
export const THEME_OPTIONS = ['light', 'dark', 'system'] as const;

/** Lo editable de la marca guardada. */
export function draftFrom(branding: PlatformBranding): BrandingValues {
    return {
        name: branding.name,
        primary_color: branding.primary_color,
        accent_color: branding.accent_color,
        radius: branding.radius,
        default_theme: branding.default_theme,
    };
}

/** Lo que se manda al hub: el nombre sin espacios de más (vacío o el de fábrica: null) y los colores en mayúscula. */
export function cleanDraft(draft: BrandingValues, factoryName: string): BrandingValues {
    const name = (draft.name ?? '').trim().replace(/\s+/g, ' ');
    return {
        ...draft,
        name: name === '' || name === factoryName ? null : name,
        primary_color: normalizeHex(draft.primary_color),
        accent_color: normalizeHex(draft.accent_color),
    };
}

export function sameDraft(a: BrandingValues, b: BrandingValues): boolean {
    return a.name === b.name && a.primary_color === b.primary_color && a.accent_color === b.accent_color && a.radius === b.radius && a.default_theme === b.default_theme;
}

/** `#abc123`, `abc123` o `#ABC` (se expande) → `#ABC123`; lo que no es un color, null. */
export function normalizeHex(value: string | null | undefined): string | null {
    let v = (value ?? '').trim();
    if (v === '') return null;
    if (!v.startsWith('#')) v = `#${v}`;
    if (/^#[0-9a-f]{3}$/i.test(v)) v = `#${v[1]}${v[1]}${v[2]}${v[2]}${v[3]}${v[3]}`;
    return HEX_COLOR.test(v) ? v.toUpperCase() : null;
}

/** Si lo escrito en un campo de color todavía no es un color (para marcarlo sin borrar lo que se escribe). */
export function invalidHex(value: string | null | undefined): boolean {
    return (value ?? '').trim() !== '' && normalizeHex(value) === null;
}

/** La paleta de la vista previa: null con los colores de fábrica (manda app.css), igual que `PlatformBrand::palette`. */
export function previewPalette(draft: BrandingValues): BrandPalette | null {
    const primary = normalizeHex(draft.primary_color);
    const accent = normalizeHex(draft.accent_color);
    if (primary === null && accent === null) return null;
    return derivePalette(primary ?? FACTORY_PRIMARY, accent);
}

export interface ColorAdjustment {
    chosen: string;
    shown: string;
}

/** Los colores que hubo que oscurecer o aclarar para que se lean (AA), con el que quedó. */
export function adjustments(draft: BrandingValues, palette: BrandPalette | null): { primary: ColorAdjustment | null; accent: ColorAdjustment | null } {
    const primary = normalizeHex(draft.primary_color);
    const accent = normalizeHex(draft.accent_color);
    return {
        primary: palette && primary && palette.adjusted.primary ? { chosen: primary, shown: palette.swatches.primary } : null,
        accent: palette && accent && palette.adjusted.accent && palette.swatches.accent ? { chosen: accent, shown: palette.swatches.accent } : null,
    };
}

/** El nombre que se ve: el escrito o el de fábrica. */
export function displayName(draft: BrandingValues, factoryName: string): string {
    const name = (draft.name ?? '').trim();
    return name === '' ? factoryName : name;
}

export type FileProblem = 'type' | 'size' | 'empty';

/** Lo que se puede revisar antes de subir (el hub revisa además el contenido, el tamaño en píxeles y el SVG). */
export function fileProblem(kind: BrandAssetKind, file: Pick<File, 'name' | 'size'>): FileProblem | null {
    if (file.size === 0) return 'empty';
    const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
    if (!EXTENSIONS[kind].includes(ext)) return 'type';
    if (file.size > MAX_BYTES[kind]) return 'size';
    return null;
}

/** «1 MB», «256 KB». */
export function sizeLabel(bytes: number): string {
    return bytes >= 1024 * 1024 ? `${Math.round(bytes / (1024 * 1024))} MB` : `${Math.round(bytes / 1024)} KB`;
}
