import { chatAvatar, chatShade } from './model';
import type { OnsiteOptions, WidgetContent, WidgetDesign, WidgetKind } from './types';

/*
 * El chat de la web y el botón de WhatsApp a la medida (0.59.0, docs/diseno/chat-web.md §8, plugin 0.1.21): lo mismo
 * que `LauncherStyle` del hub (valores de fábrica, rangos y lo que publica `widgets.json`), para el editor y la vista
 * previa. Los valores de fábrica son lo que se veía antes: un widget guardado antes no cambia.
 */

export type LauncherShape = 'icon' | 'rounded' | 'label';
export type LauncherShadow = 'none' | 'soft' | 'medium' | 'strong';
export type LauncherAnimation = 'none' | 'pulse' | 'bounce' | 'shake';
export type LauncherFont = 'site' | 'system' | 'rounded' | 'geometric' | 'serif';
export type LauncherHeader = 'gradient' | 'solid' | 'plain';
export type AppearMode = 'load' | 'time' | 'scroll';
export type AutoOpenMode = 'off' | 'time' | 'scroll';
export type LauncherIcon = keyof typeof LAUNCHER_ICONS;

export const LAUNCHER_SHAPES: LauncherShape[] = ['icon', 'rounded', 'label'];
export const LAUNCHER_SHADOWS: LauncherShadow[] = ['none', 'soft', 'medium', 'strong'];
export const LAUNCHER_ANIMATIONS: LauncherAnimation[] = ['none', 'pulse', 'bounce', 'shake'];
export const LAUNCHER_FONTS: LauncherFont[] = ['site', 'system', 'rounded', 'geometric', 'serif'];
export const LAUNCHER_HEADERS: LauncherHeader[] = ['gradient', 'solid', 'plain'];

/** Los rangos de `LauncherStyle` (px, segundos o porcentaje). */
export const RANGE = {
    size: { min: 44, max: 76 },
    offset: { min: 8, max: 160, default: 20 },
    delay: { min: 0, max: 120, default: 5 },
    seconds: { min: 0, max: 600, default: 5 },
    percent: { min: 1, max: 100, default: 30 },
    width: { min: 320, max: 480, default: 384 },
    height: { min: 440, max: 760, default: 640 },
    radius: { min: 0, max: 28, default: 20 },
} as const;

/** Las sombras como las pinta el navegador; `medium` es la de siempre de cada botón. */
export const SHADOW_CSS: Record<LauncherShadow, string | null> = {
    none: 'none',
    soft: '0 4px 12px rgba(0,0,0,.14)',
    medium: null,
    strong: '0 16px 40px rgba(0,0,0,.32),0 4px 12px rgba(0,0,0,.18)',
};

/** Las fuentes de `LauncherStyle::FONTS` (la del sitio es la de siempre); el hub las manda también en las opciones. */
export const FONT_STACKS: Record<LauncherFont, string | null> = {
    site: null,
    system: 'system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif',
    rounded: 'ui-rounded,"SF Pro Rounded",Nunito,Quicksand,"Varela Round",system-ui,sans-serif',
    geometric: 'Poppins,Montserrat,"Avenir Next",Avenir,"Century Gothic",system-ui,sans-serif',
    serif: 'ui-serif,Georgia,Cambria,"Times New Roman",serif',
};

/** Los íconos del botón del chat (`LauncherStyle::ICONS`, trazos de 24×24); `chat` es el de siempre. */
export const LAUNCHER_ICONS = {
    chat: 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z',
    bubble: 'M12 3C6.5 3 2 6.6 2 11c0 2.4 1.3 4.6 3.4 6.1-.2 1.3-.8 2.6-1.9 3.6 2 0 3.9-.7 5.3-1.8.98.25 2.06.4 3.2.4 5.5 0 10-3.6 10-8.3S17.5 3 12 3z',
    dots: 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm4 6.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm4 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm4 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z',
    lines: 'M20 2H4a2 2 0 0 0-2 2v18l4-4h14a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2zM6 9h12v2H6zm8 5H6v-2h8zm4-6H6V6h12z',
    forum: 'M21 6h-2v9H6v2c0 .55.45 1 1 1h11l4 4V7c0-.55-.45-1-1-1zm-4 6V3c0-.55-.45-1-1-1H3c-.55 0-1 .45-1 1v14l4-4h10c.55 0 1-.45 1-1z',
    help: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 17h-2v-2h2zm2.07-7.75-.9.92C13.45 12.9 13 13.5 13 15h-2v-.5c0-1.1.45-2.1 1.17-2.83l1.24-1.26c.37-.36.59-.86.59-1.41a2 2 0 0 0-4 0H8a4 4 0 0 1 8 0c0 .88-.36 1.68-.93 2.25z',
    headset: 'M12 1a9 9 0 0 0-9 9v7a3 3 0 0 0 3 3h3v-8H5v-2a7 7 0 0 1 14 0v2h-4v8h4v1h-7v2h6a3 3 0 0 0 3-3V10a9 9 0 0 0-9-9z',
    sparkle: 'M19 9l1.25-2.75L23 5l-2.75-1.25L19 1l-1.25 2.75L15 5l2.75 1.25zm-7.5.5L9 4 6.5 9.5 1 12l5.5 2.5L9 20l2.5-5.5L17 12zM19 15l-1.25 2.75L15 19l2.75 1.25L19 23l1.25-2.75L23 19l-2.75-1.25z',
} as const;

const HEX = /^#[0-9a-f]{6}$/i;

/** Un color `#RRGGBB` en mayúsculas, o null si no lo es (como `LauncherStyle::hex`). */
export function hex(value: unknown): string | null {
    return typeof value === 'string' && HEX.test(value) ? value.toUpperCase() : null;
}

/** Un número dentro del rango (redondeado); vacío o no numérico, el de respaldo. */
export function clamp(value: unknown, range: { min: number; max: number }, fallback: number): number {
    const n = typeof value === 'string' && value.trim() === '' ? NaN : Number(value);
    return Number.isFinite(n) ? Math.min(range.max, Math.max(range.min, Math.round(n))) : fallback;
}

/** El botón y la ventana con los valores de fábrica de cada tipo (`LauncherStyle::defaults`). */
export interface LauncherSettings {
    shape: LauncherShape;
    size: number;
    bg: string | null;
    fg: string | null;
    shadow: LauncherShadow;
    animation: LauncherAnimation;
    animationDelay: number;
    offsetBottom: number;
    offsetSide: number;
    mobilePosition: 'left' | 'right' | null;
    mobileOffsetBottom: number | null;
    mobileOffsetSide: number | null;
    appear: AppearMode;
    appearAfter: number;
    // Solo el chat.
    icon: LauncherIcon;
    image: string | null;
    badge: boolean;
    width: number;
    height: number;
    radius: number;
    font: LauncherFont;
    header: LauncherHeader;
    headerColor: string | null;
    headerColor2: string | null;
    headerAlways: boolean;
    visitorBubble: string | null;
    agentBubble: string | null;
    autoOpen: AutoOpenMode;
    autoOpenAfter: number;
}

const pick = <T extends string>(value: unknown, allowed: readonly T[], fallback: T): T => (allowed.includes(value as T) ? (value as T) : fallback);
const optionalOffset = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : clamp(v, RANGE.offset, RANGE.offset.default));

/** Lo guardado (puede no traer las llaves nuevas) con lo de fábrica de cada tipo. */
export function launcherSettings(kind: WidgetKind, d: WidgetDesign): LauncherSettings {
    const chat = kind === 'web_chat';
    const appear = pick<AppearMode>(d.appear, ['load', 'time', 'scroll'], 'load');
    const autoOpen = pick<AutoOpenMode>(d.auto_open, ['off', 'time', 'scroll'], 'off');
    const after = (mode: string, v: unknown, seconds: number): number => (mode === 'scroll' ? clamp(v, RANGE.percent, RANGE.percent.default) : clamp(v, RANGE.seconds, seconds));
    return {
        shape: pick(d.launcher, LAUNCHER_SHAPES, chat ? 'icon' : 'label'),
        size: clamp(d.launcher_size, RANGE.size, chat ? 60 : 56),
        bg: hex(d.launcher_bg),
        fg: hex(d.launcher_fg),
        shadow: pick(d.launcher_shadow, LAUNCHER_SHADOWS, 'medium'),
        animation: pick(d.launcher_animation, LAUNCHER_ANIMATIONS, 'none'),
        animationDelay: clamp(d.launcher_animation_delay, RANGE.delay, RANGE.delay.default),
        offsetBottom: clamp(d.offset_bottom, RANGE.offset, RANGE.offset.default),
        offsetSide: clamp(d.offset_side, RANGE.offset, RANGE.offset.default),
        mobilePosition: d.mobile_position === 'left' || d.mobile_position === 'right' ? d.mobile_position : null,
        mobileOffsetBottom: optionalOffset(d.mobile_offset_bottom),
        mobileOffsetSide: optionalOffset(d.mobile_offset_side),
        appear,
        appearAfter: after(appear, d.appear_after, RANGE.seconds.default),
        icon: pick(d.launcher_icon, Object.keys(LAUNCHER_ICONS) as LauncherIcon[], 'chat'),
        image: chatAvatar(d.launcher_image_url),
        badge: d.launcher_badge ?? true,
        width: clamp(d.panel_width, RANGE.width, RANGE.width.default),
        height: clamp(d.panel_height, RANGE.height, RANGE.height.default),
        radius: clamp(d.panel_radius, RANGE.radius, RANGE.radius.default),
        font: pick(d.font, LAUNCHER_FONTS, 'site'),
        header: pick(d.header, LAUNCHER_HEADERS, 'gradient'),
        headerColor: hex(d.header_color),
        headerColor2: hex(d.header_color2),
        headerAlways: d.header_always ?? false,
        visitorBubble: hex(d.visitor_bubble),
        agentBubble: hex(d.agent_bubble),
        autoOpen,
        autoOpenAfter: after(autoOpen, d.auto_open_after, RANGE.seconds.default * 2),
    };
}

/** Luminancia relativa WCAG de un `#RRGGBB`. */
function luminance(color: string): number {
    const ch = (i: number) => {
        const c = parseInt(color.slice(i, i + 2), 16) / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * ch(1) + 0.7152 * ch(3) + 0.0722 * ch(5);
}

function ratio(a: string, b: string): number {
    const [x, y] = [luminance(a), luminance(b)];
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

/** El texto que se lee sobre `bg` (4,5:1), como `ReadableColor::on` del hub: el pedido, gris oscuro, blanco o negro. */
export function readableText(bg: string, prefer: string): string {
    for (const c of [prefer, '#111827', '#FFFFFF']) if (ratio(bg, c) >= 4.5) return c;
    return '#000000';
}

/**
 * Las variables CSS que publica el hub para el chat (`LauncherStyle::publish`): solo las que cambian respecto a lo de
 * fábrica. La vista previa las usa igual que el navegador.
 */
export function chatVars(s: LauncherSettings, brand: string): Record<string, string> {
    const v: Record<string, string> = {};
    if (s.size !== 60) v['--bs'] = `${s.size}px`;
    if (s.shape === 'rounded') v['--br'] = `${Math.round(s.size * 0.3)}px`;
    if (s.bg) v['--lb'] = s.bg;
    if (s.bg || s.fg) v['--lf'] = s.fg ?? readableText(s.bg ?? brand, '#FFFFFF');
    const sh = SHADOW_CSS[s.shadow];
    if (sh) v['--sh'] = sh;
    if (s.mobileOffsetBottom !== null) v['--obm'] = `${s.mobileOffsetBottom}px`;
    if (s.mobileOffsetSide !== null) v['--osm'] = `${s.mobileOffsetSide}px`;
    if (s.width !== RANGE.width.default) v['--pw'] = `${s.width}px`;
    if (s.height !== RANGE.height.default) v['--ph'] = `${s.height}px`;
    if (s.radius !== RANGE.radius.default) v['--pr'] = `${s.radius}px`;
    const font = FONT_STACKS[s.font];
    if (font) v['--ff'] = font;
    Object.assign(v, headerVars(s, brand));
    if (s.visitorBubble) {
        v['--vb'] = s.visitorBubble;
        v['--vf'] = readableText(s.visitorBubble, '#FFFFFF');
    }
    if (s.agentBubble) {
        v['--ab'] = s.agentBubble;
        v['--af'] = readableText(s.agentBubble, '#111827');
    }
    return v;
}

/** La cabecera: la de siempre (sin variables), el degradado con otro color, un color plano o la del panel. */
export function headerVars(s: Pick<LauncherSettings, 'header' | 'headerColor' | 'headerColor2'>, brand: string): Record<string, string> {
    if (s.header === 'plain') return { '--hb': 'var(--bg)', '--hf': 'var(--tx)' };
    const base = hex(brand) ?? '#4F46E5';
    if (s.header === 'solid') {
        const c = s.headerColor ?? base;
        return { '--hb': c, '--hf': readableText(c, '#FFFFFF') };
    }
    if (!s.headerColor && !s.headerColor2) return {};
    const first = s.headerColor ?? base;
    const text = readableText(first, '#FFFFFF');
    return { '--hb': `linear-gradient(150deg,${first},${s.headerColor2 ?? chatShade(first, text === '#FFFFFF' ? -0.25 : 0.25).toUpperCase()})`, '--hf': text };
}

/** ¿El widget usa algo que solo pinta el plugin 0.1.21? (para avisar a los sitios con uno anterior). */
export function usesNewLauncher(kind: WidgetKind, design: WidgetDesign, content?: WidgetContent): boolean {
    const s = launcherSettings(kind, design);
    const base = launcherSettings(kind, {} as WidgetDesign);
    const keys: (keyof LauncherSettings)[] =
        kind === 'web_chat'
            ? ['size', 'bg', 'fg', 'shadow', 'animation', 'mobilePosition', 'mobileOffsetBottom', 'mobileOffsetSide', 'appear', 'icon', 'image', 'badge', 'width', 'height', 'radius', 'font', 'header', 'headerColor', 'headerColor2', 'headerAlways', 'visitorBubble', 'agentBubble', 'autoOpen']
            : ['shape', 'size', 'shadow', 'animation', 'offsetBottom', 'offsetSide', 'mobilePosition', 'mobileOffsetBottom', 'mobileOffsetSide', 'appear'];
    // El chat con texto ya lo pintaba un plugin anterior (el redondeado no: sale redondo); el de WhatsApp, solo con texto.
    if (keys.some((k) => s[k] !== base[k]) || (kind === 'web_chat' && s.shape === 'rounded')) return true;
    const texts = ['agent_name', 'whatsapp_title', 'whatsapp_body', 'contact_title', 'contact_body', 'rating_title', 'rating_body'] as const;
    if (kind === 'web_chat') return Boolean(content && (content.status_hours || texts.some((k) => (content[k] ?? '').trim() !== '')));
    return false;
}

/** El estado fuera de horario: el mensaje escrito (o «Te respondemos {cuando}») con cuándo vuelven a atender. */
export function chatOfflineText(content: Pick<WidgetContent, 'offline_text'>, when: string): string {
    return (content.offline_text?.trim() || 'Te respondemos {cuando}').split('{cuando}').join(when);
}

/** Los sitios (o el del widget) que todavía no aplican el diseño a la medida. */
export function launcherOldSites(kind: WidgetKind, options: OnsiteOptions | undefined, siteId: string | null): { id: string; name: string; plugin_version: string | null }[] {
    const list = kind === 'web_chat' ? options?.web_chat?.old_style_sites : options?.wa_button?.old_style_sites;
    return (list ?? []).filter((s) => siteId === null || s.id === siteId);
}

/** El trazo del ícono (de las opciones del hub si llegaron; si no, el de aquí). */
export function iconPath(icon: LauncherIcon, options: OnsiteOptions | undefined): string {
    return options?.web_chat?.icon_paths?.[icon] ?? LAUNCHER_ICONS[icon];
}

/** Los dispositivos donde sale: los dos (lista vacía), solo computador o solo celular (la tableta va con el computador). */
export type DeviceChoice = 'all' | 'desktop' | 'mobile';
export function deviceChoice(devices: string[] | undefined): DeviceChoice {
    const d = devices ?? [];
    if (d.length === 0 || (d.includes('mobile') && d.includes('desktop'))) return 'all';
    return d.includes('mobile') ? 'mobile' : 'desktop';
}
export function devicesFor(choice: DeviceChoice): string[] {
    return choice === 'all' ? [] : choice === 'mobile' ? ['mobile'] : ['desktop', 'tablet'];
}

/** Las partes del editor del chat y el momento de la vista previa que muestra cada una. */
export type ChatSection = 'look' | 'button' | 'window' | 'texts' | 'behavior' | 'who';
export const CHAT_SECTIONS: ChatSection[] = ['look', 'button', 'window', 'texts', 'behavior', 'who'];
export const SECTION_STATE: Record<ChatSection, 'chat_home' | 'chat_closed' | 'chat_conversation' | 'chat_check'> = {
    look: 'chat_home',
    button: 'chat_closed',
    window: 'chat_conversation',
    texts: 'chat_home',
    behavior: 'chat_closed',
    who: 'chat_check',
};
