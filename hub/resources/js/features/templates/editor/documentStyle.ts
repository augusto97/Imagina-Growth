/*
 * «Estilo del correo» (0.63.0, modulos.md M08): lo que se cambia de todo el correo a la vez —el ancho, el fondo de
 * afuera y el del correo, la letra, los colores del texto, de los enlaces y de los botones, y la forma de los botones—.
 *
 * Los bloques traen sus colores escritos en cada elemento (es lo que hace que se vean igual en Gmail y en Outlook, que
 * no heredan estilos), así que cambiar «el color del texto» no basta con cambiar el valor por defecto de MJML
 * (`<mj-attributes>`): también se cambia en cada texto que tenía el color de antes. Lo que se pintó a propósito de otro
 * color (una tarjeta gris, un aviso rojo) no se toca.
 *
 * Todo es puro y con pruebas: `readDocStyle` lee el estilo de una foto del correo y `planDocStyle` dice qué cambiar.
 * `EmailCanvas` saca la foto de GrapesJS y aplica el plan.
 */

import { BASE_THEME, type BlockTheme } from './blocks';

/** Un elemento del correo: su etiqueta MJML (`mj-text`, `mj-section`…) y sus atributos. */
export interface DocNode {
    tag: string;
    attrs: Record<string, string>;
}

/** Lo que se lee del correo para saber su estilo. */
export interface DocSnapshot {
    /** Atributos de `<mj-body>`. */
    body: Record<string, string>;
    /** Los valores por defecto de `<mj-attributes>`, por etiqueta (`mj-all`, `mj-text`, `mj-section`, `mj-button`). */
    defaults: Record<string, Record<string, string>>;
    /** El color de los enlaces de `<mj-style>` (null si no hay). */
    link: string | null;
    /** Todos los elementos del cuerpo, en orden. */
    nodes: DocNode[];
}

export interface DocStyle {
    /** Ancho del correo en px. */
    width: number;
    /** Fondo de afuera (lo que rodea al correo). */
    backdrop: string;
    /** Fondo del correo (el de sus secciones). */
    paper: string;
    /** La letra: una de `EMAIL_FONTS` o el valor tal cual si no es ninguna. */
    font: string;
    /** Color del texto principal y de los títulos. */
    text: string;
    /** Color del texto secundario (notas, precios, el pie). */
    muted: string;
    /** Color de los enlaces dentro del texto. */
    link: string;
    /** Color de los botones. */
    button: string;
    /** Esquinas de los botones en px (0 = rectos). */
    radius: number;
}

export interface DocEdits {
    body: Record<string, string>;
    defaults: Record<string, Record<string, string>>;
    /** null = no cambia; un color = el `<mj-style>` de los enlaces. */
    link: string | null;
    /** La letra web que hay que cargar (o null para quitar la que había); undefined = no cambia. */
    webFont?: EmailFont | null;
    nodes: { index: number; attrs: Record<string, string> }[];
}

export interface EmailFont {
    key: string;
    label: string;
    stack: string;
    /** Letra de Google Fonts: se ve en Apple Mail, iOS y Outlook de Mac; en Gmail y Outlook de Windows sale la siguiente de la lista. */
    href?: string;
}

const google = (family: string) => `https://fonts.googleapis.com/css2?family=${family.replace(/ /g, '+')}:wght@400;600;700&display=swap`;

/** Letras para el correo: las del sistema se ven igual en todos lados; las de Google, con una de respaldo. */
export const EMAIL_FONTS: readonly EmailFont[] = [
    { key: 'inter', label: 'Inter', stack: 'Inter, Helvetica, Arial, sans-serif', href: google('Inter') },
    { key: 'arial', label: 'Arial', stack: 'Arial, Helvetica, sans-serif' },
    { key: 'helvetica', label: 'Helvetica', stack: "'Helvetica Neue', Helvetica, Arial, sans-serif" },
    { key: 'verdana', label: 'Verdana', stack: 'Verdana, Geneva, sans-serif' },
    { key: 'trebuchet', label: 'Trebuchet', stack: "'Trebuchet MS', Tahoma, sans-serif" },
    { key: 'georgia', label: 'Georgia', stack: "Georgia, 'Times New Roman', serif" },
    { key: 'poppins', label: 'Poppins', stack: 'Poppins, Helvetica, Arial, sans-serif', href: google('Poppins') },
    { key: 'montserrat', label: 'Montserrat', stack: 'Montserrat, Helvetica, Arial, sans-serif', href: google('Montserrat') },
    { key: 'lato', label: 'Lato', stack: 'Lato, Helvetica, Arial, sans-serif', href: google('Lato') },
    { key: 'open-sans', label: 'Open Sans', stack: "'Open Sans', Helvetica, Arial, sans-serif", href: google('Open Sans') },
    { key: 'roboto', label: 'Roboto', stack: 'Roboto, Helvetica, Arial, sans-serif', href: google('Roboto') },
    { key: 'playfair', label: 'Playfair Display', stack: "'Playfair Display', Georgia, serif", href: google('Playfair Display') },
    { key: 'merriweather', label: 'Merriweather', stack: "Merriweather, Georgia, serif", href: google('Merriweather') },
];

export const WIDTH_MIN = 480;
export const WIDTH_MAX = 800;
export const WIDTH_PRESETS = [560, 600, 640, 700] as const;
export const RADIUS_MAX = 30;

/** Lo de fábrica: lo que traen los bloques y el correo en blanco (`content.ts`, `blocks.ts`). */
export const DOC_DEFAULTS: DocStyle = {
    width: 600,
    backdrop: '#f3f4f6',
    paper: '#ffffff',
    font: 'inter',
    text: '#111827',
    muted: '#6b7280',
    link: '#2563eb',
    button: '#111827',
    radius: 8,
};

const TEXT_TAGS = new Set(['mj-text', 'mj-table', 'mj-navbar-link', 'mj-accordion-title', 'mj-accordion-text']);
const PAPER_TAGS = new Set(['mj-section', 'mj-wrapper']);

/** `#ABC`, `#aabbcc`, `rgb(…)` → `#aabbcc` en minúsculas; lo que no se entiende, tal cual en minúsculas. */
export function normalizeColor(value: string | undefined | null): string {
    const v = (value ?? '').trim().toLowerCase();
    const short = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/.exec(v);
    if (short) return `#${short[1]}${short[1]}${short[2]}${short[2]}${short[3]}${short[3]}`;
    const rgb = /^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*([\d.]+)\s*)?\)$/.exec(v);
    if (rgb) {
        if (rgb[4] !== undefined && Number(rgb[4]) === 0) return 'transparent';
        return `#${[rgb[1], rgb[2], rgb[3]].map((n) => Math.min(255, Number(n)).toString(16).padStart(2, '0')).join('')}`;
    }
    return v;
}

export function isHexColor(value: string): boolean {
    return /^#[0-9a-f]{6}$/i.test(value.trim());
}

function sameColor(a: string | undefined, b: string | undefined): boolean {
    const x = normalizeColor(a);
    return x !== '' && x === normalizeColor(b);
}

/** Los colores de esos elementos de más usado a menos (sin vacíos ni transparentes). */
function ranked(nodes: DocNode[], tags: Set<string>, attr: string): string[] {
    const count = new Map<string, number>();
    for (const node of nodes) {
        if (!tags.has(node.tag)) continue;
        const color = normalizeColor(node.attrs[attr]);
        if (!isHexColor(color)) continue;
        count.set(color, (count.get(color) ?? 0) + 1);
    }
    return [...count.entries()].sort((a, b) => b[1] - a[1]).map(([color]) => color);
}

function px(value: string | undefined): number | null {
    const m = /^\s*(\d+(?:\.\d+)?)\s*(px)?\s*$/.exec(value ?? '');
    return m?.[1] ? Math.round(Number(m[1])) : null;
}

/** La letra de una lista de fuentes: la de `EMAIL_FONTS` que empieza igual, o el valor tal cual. */
export function fontKeyOf(stack: string | undefined): string {
    const first = (stack ?? '').split(',')[0]?.trim().replace(/^['"]|['"]$/g, '').toLowerCase() ?? '';
    if (first === '') return DOC_DEFAULTS.font;
    const found = EMAIL_FONTS.find((f) => f.stack.split(',')[0]?.trim().replace(/^['"]|['"]$/g, '').toLowerCase() === first);
    return found ? found.key : (stack ?? '').trim();
}

export function fontOf(key: string): EmailFont | undefined {
    return EMAIL_FONTS.find((f) => f.key === key);
}

/** La lista de fuentes de una letra (la de `EMAIL_FONTS` o el valor tal cual). */
export function fontStack(key: string): string {
    return fontOf(key)?.stack ?? key;
}

/** El estilo que tiene el correo hoy. */
export function readDocStyle(doc: DocSnapshot): DocStyle {
    const texts = ranked(doc.nodes, TEXT_TAGS, 'color');
    const defaultText = normalizeColor(doc.defaults['mj-text']?.color);
    const text = texts[0] ?? (isHexColor(defaultText) ? defaultText : DOC_DEFAULTS.text);
    const muted = texts.find((c) => c !== text) ?? DOC_DEFAULTS.muted;
    const papers = ranked(doc.nodes, PAPER_TAGS, 'background-color');
    const defaultPaper = normalizeColor(doc.defaults['mj-section']?.['background-color']);
    const buttons = ranked(doc.nodes, new Set(['mj-button']), 'background-color');
    const defaultButton = normalizeColor(doc.defaults['mj-button']?.['background-color']);
    const radii = doc.nodes.filter((n) => n.tag === 'mj-button').map((n) => px(n.attrs['border-radius']));
    const radius = radii.find((r) => r !== null) ?? px(doc.defaults['mj-button']?.['border-radius']) ?? DOC_DEFAULTS.radius;
    const backdrop = normalizeColor(doc.body['background-color']);
    const link = normalizeColor(doc.link);
    return {
        width: clampWidth(px(doc.body.width) ?? DOC_DEFAULTS.width),
        backdrop: isHexColor(backdrop) ? backdrop : '#ffffff',
        paper: papers[0] ?? (isHexColor(defaultPaper) ? defaultPaper : DOC_DEFAULTS.paper),
        font: fontKeyOf(doc.defaults['mj-all']?.['font-family'] ?? doc.defaults['mj-text']?.['font-family']),
        text,
        muted,
        link: isHexColor(link) ? link : DOC_DEFAULTS.link,
        button: buttons[0] ?? (isHexColor(defaultButton) ? defaultButton : DOC_DEFAULTS.button),
        radius: Math.max(0, Math.min(RADIUS_MAX, radius)),
    };
}

export function clampWidth(width: number): number {
    if (!Number.isFinite(width)) return DOC_DEFAULTS.width;
    return Math.max(WIDTH_MIN, Math.min(WIDTH_MAX, Math.round(width)));
}

/** Blanco u oscuro según el contraste con el fondo (WCAG), para el texto de los botones. */
export function readableOn(hex: string, dark = '#111827'): string {
    const m = /^#?([0-9a-f]{6})$/i.exec(normalizeColor(hex));
    if (!m?.[1]) return '#ffffff';
    const n = parseInt(m[1], 16);
    const lin = (c: number) => {
        const s = c / 255;
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    };
    const lum = 0.2126 * lin((n >> 16) & 255) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255);
    return 1.05 / (lum + 0.05) >= (lum + 0.05) / (0.0184 + 0.05) ? '#ffffff' : dark;
}

/**
 * Qué cambiar para pasar de `from` a `to`. Solo lo que cambió; en los elementos, solo los que tenían el valor de
 * antes (así lo pintado a propósito de otro color se queda como está).
 */
export function planDocStyle(doc: DocSnapshot, from: DocStyle, to: DocStyle): DocEdits {
    const edits: DocEdits = { body: {}, defaults: {}, link: null, nodes: [] };
    const byIndex = new Map<number, Record<string, string>>();
    const touch = (index: number, attrs: Record<string, string>) => byIndex.set(index, { ...(byIndex.get(index) ?? {}), ...attrs });
    const setDefault = (tag: string, attrs: Record<string, string>) => {
        edits.defaults[tag] = { ...(edits.defaults[tag] ?? {}), ...attrs };
    };

    const width = clampWidth(to.width);
    if (width !== clampWidth(from.width)) edits.body.width = `${width}px`;
    if (!sameColor(from.backdrop, to.backdrop)) edits.body['background-color'] = normalizeColor(to.backdrop);

    if (!sameColor(from.paper, to.paper)) {
        const paper = normalizeColor(to.paper);
        setDefault('mj-section', { 'background-color': paper });
        doc.nodes.forEach((node, i) => {
            if (PAPER_TAGS.has(node.tag) && sameColor(node.attrs['background-color'], from.paper)) touch(i, { 'background-color': paper });
        });
    }

    if (to.font !== from.font) {
        const stack = fontStack(to.font);
        const before = fontStack(from.font);
        setDefault('mj-all', { 'font-family': stack });
        doc.nodes.forEach((node, i) => {
            const own = node.attrs['font-family'];
            if (own !== undefined && own !== '' && fontKeyOf(own) === fontKeyOf(before)) touch(i, { 'font-family': stack });
        });
        edits.webFont = fontOf(to.font)?.href ? (fontOf(to.font) ?? null) : null;
    }

    if (!sameColor(from.text, to.text)) {
        const text = normalizeColor(to.text);
        setDefault('mj-text', { color: text });
        doc.nodes.forEach((node, i) => {
            if (TEXT_TAGS.has(node.tag) && sameColor(node.attrs.color, from.text)) touch(i, { color: text });
        });
    }
    if (!sameColor(from.muted, to.muted) && !sameColor(from.muted, from.text)) {
        const muted = normalizeColor(to.muted);
        doc.nodes.forEach((node, i) => {
            if (TEXT_TAGS.has(node.tag) && sameColor(node.attrs.color, from.muted)) touch(i, { color: muted });
        });
    }

    if (!sameColor(from.link, to.link)) edits.link = normalizeColor(to.link);

    const buttonChanged = !sameColor(from.button, to.button);
    const radius = Math.max(0, Math.min(RADIUS_MAX, Math.round(to.radius)));
    const radiusChanged = radius !== Math.round(from.radius);
    if (buttonChanged || radiusChanged) {
        const button = normalizeColor(to.button);
        setDefault('mj-button', {
            ...(buttonChanged ? { 'background-color': button, color: readableOn(button) } : {}),
            ...(radiusChanged ? { 'border-radius': `${radius}px` } : {}),
        });
        doc.nodes.forEach((node, i) => {
            if (node.tag !== 'mj-button') return;
            const attrs: Record<string, string> = {};
            if (buttonChanged && sameColor(node.attrs['background-color'], from.button)) {
                attrs['background-color'] = button;
                attrs.color = readableOn(button);
            } else if (buttonChanged && sameColor(node.attrs.color, from.button)) {
                // El botón de contorno («Dos botones»): el texto y el borde van del color de los botones.
                attrs.color = button;
                const border = node.attrs.border;
                if (border !== undefined) attrs.border = border.replace(/#[0-9a-fA-F]{3,6}\b/, button);
            }
            if (radiusChanged) attrs['border-radius'] = `${radius}px`;
            if (Object.keys(attrs).length > 0) touch(i, attrs);
        });
    }

    edits.nodes = [...byIndex.entries()].sort((a, b) => a[0] - b[0]).map(([index, attrs]) => ({ index, attrs }));
    return edits;
}

/** ¿El plan cambia algo? */
export function hasEdits(edits: DocEdits): boolean {
    return Object.keys(edits.body).length > 0 || Object.keys(edits.defaults).length > 0 || edits.link !== null || edits.webFont !== undefined || edits.nodes.length > 0;
}

/** El `<mj-style>` de los enlaces que pone el editor (se reconoce por esta forma exacta). */
export const LINK_STYLE_RE = /^\s*a\s*\{\s*color\s*:\s*(#[0-9a-fA-F]{3,6})\s*;?\s*\}\s*$/;

export function linkStyle(color: string): string {
    return `a{color:${normalizeColor(color)}}`;
}

export function linkColorOf(css: string): string | null {
    const m = LINK_STYLE_RE.exec(css);
    return m?.[1] ? normalizeColor(m[1]) : null;
}

/** Lo que toman los bloques nuevos del correo abierto: el color de los botones y el tema (0.63.0). */
export interface BlockLook {
    brand: string;
    onBrand: string;
    theme: BlockTheme;
}

/**
 * El estilo con el que se arman los bloques que se sueltan: así uno nuevo no desentona con el resto del correo. Si
 * el correo todavía no tiene botones, los botones nuevos van del color de la marca.
 */
export function blockLook(doc: DocSnapshot, style: DocStyle, brand: string): BlockLook {
    const hasButtons = doc.nodes.some((n) => n.tag === 'mj-button') || isHexColor(normalizeColor(doc.defaults['mj-button']?.['background-color']));
    const button = hasButtons ? style.button : isHexColor(normalizeColor(brand)) ? normalizeColor(brand) : style.button;
    const plain = style.paper === BASE_THEME.paper && style.text === BASE_THEME.ink;
    return {
        brand: button,
        onBrand: readableOn(button),
        theme: {
            ink: style.text,
            muted: style.muted,
            paper: style.paper,
            line: plain ? BASE_THEME.line : mix(style.paper, style.text, 0.14),
            soft: plain ? BASE_THEME.soft : mix(style.paper, style.text, 0.04),
            radius: style.radius,
        },
    };
}

/** Mezcla dos colores #rrggbb (`t` = cuánto del segundo). */
export function mix(a: string, b: string, t: number): string {
    const pa = /^#([0-9a-f]{6})$/i.exec(normalizeColor(a))?.[1];
    const pb = /^#([0-9a-f]{6})$/i.exec(normalizeColor(b))?.[1];
    if (!pa || !pb) return normalizeColor(a);
    const na = parseInt(pa, 16);
    const nb = parseInt(pb, 16);
    const channel = (shift: number) => Math.round(((na >> shift) & 255) * (1 - t) + ((nb >> shift) & 255) * t);
    return `#${[16, 8, 0].map((s) => channel(s).toString(16).padStart(2, '0')).join('')}`;
}
