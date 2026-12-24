import type { BlockIcon } from './blockIcons';
import { CAROUSEL_BLOCK_ID, carouselContent } from './carousel';
import { VIDEO_BLOCK_ID, videoContent } from './video';
import type { Translate } from './liquid';
import type { MessageScope } from '../scope';

/*
 * Bloques del editor de correo (modulos.md M08). Cada uno inserta MJML ya diseñado; los de «Tu tienda» y «Tus
 * servicios» traen Liquid con los datos de cada contacto (carrito, cupón, cita…). Los bucles van dentro de <div>,
 * nunca entre etiquetas de tabla: el parser HTML del navegador sacaría el texto `{% for %}` fuera de la tabla.
 *
 * Los textos de muestra salen de i18n (`templates.blockCopy.*`) y los botones toman el color de la marca.
 */

export const INK = '#111827';
export const MUTED = '#6b7280';
export const LINE = '#e5e7eb';
export const SOFT = '#f9fafb';

export type BlockCategory = 'layout' | 'content' | 'store' | 'services' | 'sections';

/** Orden de las categorías en el panel. */
export const BLOCK_CATEGORIES: BlockCategory[] = ['layout', 'content', 'store', 'services', 'sections'];

/** El estilo del correo que toman los bloques al soltarlos (0.63.0): así un bloque nuevo no desentona. */
export interface BlockTheme {
    /** Texto principal y títulos. */
    ink: string;
    /** Texto secundario (notas, precios, el pie). */
    muted: string;
    /** Fondo de las secciones. */
    paper: string;
    /** Bordes y divisores. */
    line: string;
    /** Fondo suave de las tarjetas (cupón, puntos, cita). */
    soft: string;
    /** Esquinas de los botones en px. */
    radius: number;
}

export const BASE_THEME: BlockTheme = { ink: INK, muted: MUTED, paper: '#ffffff', line: LINE, soft: SOFT, radius: 8 };

export interface BlockContext {
    /** Color de los botones (#RRGGBB). */
    brand: string;
    /** Color del texto sobre `brand`. */
    onBrand: string;
    /** Origen del panel, para las imágenes de muestra (`https://…`). */
    origin: string;
    t: Translate;
    /** El estilo del correo abierto; sin esto, el de fábrica. */
    theme?: Partial<BlockTheme>;
}

/** El estilo con el que se arma un bloque. */
export function themeOf(ctx: Pick<BlockContext, 'theme'>): BlockTheme {
    return { ...BASE_THEME, ...ctx.theme };
}

export interface EmailBlock {
    id: string;
    category: BlockCategory;
    icon: BlockIcon;
    /** Solo para negocios con tienda o con servicios; sin esto, para todos. */
    audience?: 'store' | 'services';
    content: (ctx: BlockContext) => string;
}

/** Blanco u oscuro según el contraste con el color de fondo (WCAG). */
export function textOn(hex: string): string {
    const m = /^#?([0-9a-f]{6})$/i.exec(hex.trim());
    if (!m?.[1]) return '#ffffff';
    const n = parseInt(m[1], 16);
    const lin = (c: number) => {
        const s = c / 255;
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    };
    const lum = 0.2126 * lin((n >> 16) & 255) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255);
    const contrastWhite = 1.05 / (lum + 0.05);
    const contrastInk = (lum + 0.05) / (0.0184 + 0.05);
    return contrastWhite >= contrastInk ? '#ffffff' : INK;
}

const c = (ctx: BlockContext, key: string, opts?: Record<string, unknown>) => ctx.t(`templates.blockCopy.${key}`, opts);
const ink = (ctx: BlockContext) => themeOf(ctx).ink;
const muted = (ctx: BlockContext) => themeOf(ctx).muted;
const line = (ctx: BlockContext) => themeOf(ctx).line;
const soft = (ctx: BlockContext) => themeOf(ctx).soft;
const section = (ctx: BlockContext, body: string, padding = '12px 24px', bg?: string) =>
    `<mj-section padding="${padding}" background-color="${bg ?? themeOf(ctx).paper}">${body}</mj-section>`;
const button = (ctx: BlockContext, href: string, label: string, align = 'center') =>
    `<mj-button href="${href}" align="${align}" background-color="${ctx.brand}" color="${ctx.onBrand}" font-size="16px" font-weight="600" border-radius="${themeOf(ctx).radius}px" inner-padding="14px 28px">${label}</mj-button>`;
/** El botón de contorno (el segundo de dos). */
const outlineButton = (ctx: BlockContext, href: string, label: string, align = 'center') =>
    `<mj-button href="${href}" align="${align}" background-color="${themeOf(ctx).paper}" color="${ctx.brand}" border="2px solid ${ctx.brand}" font-size="16px" font-weight="600" border-radius="${themeOf(ctx).radius}px" inner-padding="12px 26px">${label}</mj-button>`;
const img = (ctx: BlockContext, name: 'hero' | 'image' | 'square' | 'cover') => `${ctx.origin}/images/email/placeholder-${name}.png`;

const LOGO = `{% if tienda.logo != "" %}<img src="{{ tienda.logo }}" alt="{{ tienda.nombre }}" height="40" style="height:40px;width:auto;border:0;display:inline-block">{% else %}{{ tienda.nombre }}{% endif %}`;

const LEGAL = (ctx: BlockContext) =>
    section(
        ctx,
        `<mj-column><mj-divider border-color="${line(ctx)}" border-width="1px" padding="0 0 16px"></mj-divider><mj-text align="center" font-size="12px" line-height="18px" color="${muted(ctx)}">${c(ctx, 'legalWhy')} {{ tienda.nombre }}.<br>{{ tienda.nombre }}{% if tienda.direccion != "" %} · {{ tienda.direccion }}{% endif %}{% if tienda.contacto != "" %} · {{ tienda.contacto }}{% endif %}<br><a href="{{ enlaces.preferencias }}" style="color:${muted(ctx)}">${c(ctx, 'legalPreferences')}</a> · <a href="{{ enlaces.baja }}" style="color:${muted(ctx)}">${c(ctx, 'legalUnsubscribe')}</a></mj-text></mj-column>`,
        '24px 24px 32px',
    );

/*
 * Outlook de escritorio no entiende `inline-block`: las tablas «fantasma» (`<!--[if mso]>`, que solo lee Outlook)
 * ponen las tarjetas en fila allí también. Van dentro de comentarios, así el `{% for %}` nunca queda entre etiquetas
 * de tabla para el parser del editor.
 */
const MSO_ROW = '<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><![endif]-->';
const MSO_CELL = (width: string) => `<!--[if mso]><td width="${width}" valign="top" style="padding:0 6px 16px"><![endif]-->`;
const MSO_CELL_END = '<!--[if mso]></td><![endif]-->';
const MSO_ROW_END = '<!--[if mso]></tr></table><![endif]-->';

const productCards = (ctx: BlockContext, list: string, title: string) =>
    section(
        ctx,
        `<mj-column><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">${title}</mj-text><mj-text align="center" font-size="14px" line-height="20px" color="${ink(ctx)}"><div>${MSO_ROW}{% for p in ${list} limit: 3 %}${MSO_CELL('33%')}<div style="display:inline-block;width:30%;min-width:150px;vertical-align:top;margin:0 1% 16px;text-align:center"><a href="{{ p.url }}" style="color:${ink(ctx)};text-decoration:none">{% if p.imagen and p.imagen != "" %}<img src="{{ p.imagen }}" alt="{{ p.nombre }}" width="160" style="width:100%;max-width:160px;height:auto;border:0;border-radius:8px;display:block;margin:0 auto 8px">{% endif %}<span style="font-weight:600">{{ p.nombre }}</span><br><span style="color:${muted(ctx)}">{{ p.precio | moneda }}</span></a></div>${MSO_CELL_END}{% endfor %}${MSO_ROW_END}</div></mj-text></mj-column>`,
    );

const coupon = (ctx: BlockContext) =>
    section(
        ctx,
        `<mj-column background-color="${soft(ctx)}" border="2px dashed ${ctx.brand}" border-radius="12px" padding="16px 0"><mj-text align="center" font-size="13px" letter-spacing="1px" color="${muted(ctx)}">${c(ctx, 'couponLabel').toUpperCase()}</mj-text><mj-text align="center" font-size="30px" font-weight="700" letter-spacing="3px" color="${ink(ctx)}">{{ cupon.codigo }}</mj-text><mj-text align="center" font-size="14px" color="${muted(ctx)}">{{ cupon.descuento }} ${c(ctx, 'couponOff')}{% if cupon.vence != "" %} · ${c(ctx, 'couponExpires')} {{ cupon.vence | fecha }}{% endif %}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'couponCta'))}</mj-column>`,
        '12px 24px',
    );

/** Las piezas de los bloques, para armar el correo de «Crear con IA» (`aiEmail.ts`) con el mismo diseño. */
export const blockParts = { section, button, img, logo: LOGO, legal: LEGAL, productCards, coupon, ink, muted, line, soft };

export const EMAIL_BLOCKS: EmailBlock[] = [
    /* ── Estructura ── */
    {
        id: 'igr-col-1',
        category: 'layout',
        icon: 'rectangleHorizontal',
        content: (ctx) => section(ctx, `<mj-column><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'col1')}</mj-text></mj-column>`),
    },
    {
        id: 'igr-col-2',
        category: 'layout',
        icon: 'columns2',
        content: (ctx) =>
            section(ctx, 
                `<mj-column padding="0 8px 0 0"><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'col2Left')}</mj-text></mj-column><mj-column padding="0 0 0 8px"><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'col2Right')}</mj-text></mj-column>`,
            ),
    },
    {
        id: 'igr-col-3',
        category: 'layout',
        icon: 'columns3',
        content: (ctx) =>
            section(ctx, 
                [1, 2, 3]
                    .map(
                        (n) =>
                            `<mj-column padding="0 6px"><mj-text align="center" font-size="16px" font-weight="700" color="${ink(ctx)}">${c(ctx, `col3Title${n}`)}</mj-text><mj-text align="center" font-size="14px" line-height="21px" color="${muted(ctx)}">${c(ctx, 'col3Text')}</mj-text></mj-column>`,
                    )
                    .join(''),
                '16px 18px',
            ),
    },
    {
        id: 'igr-divider',
        category: 'layout',
        icon: 'separatorHorizontal',
        content: (ctx) => section(ctx, `<mj-column><mj-divider border-color="${line(ctx)}" border-width="1px" padding="8px 0"></mj-divider></mj-column>`, '0 24px'),
    },
    {
        id: 'igr-spacer',
        category: 'layout',
        icon: 'unfoldVertical',
        content: (ctx) => section(ctx, `<mj-column><mj-spacer height="32px"></mj-spacer></mj-column>`, '0'),
    },

    /* ── Contenido ── */
    {
        id: 'igr-header',
        category: 'content',
        icon: 'panelTop',
        content: (ctx) => section(ctx, `<mj-column><mj-text align="center" font-size="20px" font-weight="700" color="${ink(ctx)}">${LOGO}</mj-text></mj-column>`, '24px 24px 8px'),
    },
    {
        id: 'igr-navbar',
        category: 'content',
        icon: 'menu',
        content: (ctx) =>
            section(
                ctx,
                `<mj-column><mj-text align="center" font-size="20px" font-weight="700" color="${ink(ctx)}" padding="0 0 4px">${LOGO}</mj-text><mj-navbar align="center" hamburger=""><mj-navbar-link href="{{ tienda.url }}" color="${ink(ctx)}" font-size="14px" font-weight="600" text-transform="none" padding="6px 12px">${c(ctx, 'navHome')}</mj-navbar-link><mj-navbar-link href="{{ tienda.url }}" color="${ink(ctx)}" font-size="14px" font-weight="600" text-transform="none" padding="6px 12px">${c(ctx, 'navNew')}</mj-navbar-link><mj-navbar-link href="{{ tienda.whatsapp_url | default: tienda.url }}" color="${ink(ctx)}" font-size="14px" font-weight="600" text-transform="none" padding="6px 12px">${c(ctx, 'navContact')}</mj-navbar-link></mj-navbar></mj-column>`,
                '20px 24px 8px',
            ),
    },
    {
        id: 'igr-announcement',
        category: 'content',
        icon: 'info',
        content: (ctx) =>
            section(ctx, `<mj-column><mj-text align="center" font-size="14px" line-height="20px" font-weight="600" color="${ctx.onBrand}">${c(ctx, 'announce')}</mj-text></mj-column>`, '6px 24px', ctx.brand),
    },
    {
        id: 'igr-hero',
        category: 'content',
        icon: 'layoutTemplate',
        content: (ctx) =>
            section(ctx, `<mj-column><mj-image src="${img(ctx, 'hero')}" alt="" padding="0" border-radius="0"></mj-image></mj-column>`, '0') +
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="28px" line-height="36px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'heroTitle')}</mj-text><mj-text align="center" font-size="16px" line-height="24px" color="${muted(ctx)}">${c(ctx, 'heroText')}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'heroCta'))}</mj-column>`,
                '24px 32px 16px',
            ),
    },
    {
        // Fondo con `background-size: cover`: MJML lo pinta con VML en Outlook de escritorio.
        id: 'igr-hero-image',
        category: 'content',
        icon: 'imageText',
        content: (ctx) =>
            `<mj-section background-url="${img(ctx, 'cover')}" background-size="cover" background-position="center center" background-repeat="no-repeat" background-color="#1e293b" padding="64px 32px">` +
            `<mj-column><mj-text align="center" font-size="30px" line-height="38px" font-weight="700" color="#ffffff">${c(ctx, 'heroImageTitle')}</mj-text><mj-text align="center" font-size="16px" line-height="24px" color="#ffffff">${c(ctx, 'heroImageText')}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'heroImageCta'))}</mj-column>` +
            `</mj-section>`,
    },
    {
        id: 'igr-title',
        category: 'content',
        icon: 'heading',
        content: (ctx) => section(ctx, `<mj-column><mj-text font-size="24px" line-height="32px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'title')}</mj-text></mj-column>`, '16px 24px 0'),
    },
    {
        id: 'igr-text',
        category: 'content',
        icon: 'letterText',
        content: (ctx) => section(ctx, `<mj-column><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'text')}</mj-text></mj-column>`),
    },
    {
        id: 'igr-image',
        category: 'content',
        icon: 'image',
        content: (ctx) => section(ctx, `<mj-column><mj-image src="${img(ctx, 'image')}" alt="" border-radius="12px" padding="0"></mj-image></mj-column>`),
    },
    {
        id: 'igr-image-text',
        category: 'content',
        icon: 'layoutPanelLeft',
        content: (ctx) =>
            section(ctx, 
                `<mj-column vertical-align="middle" padding="0 12px 0 0"><mj-image src="${img(ctx, 'square')}" alt="" border-radius="12px" padding="0"></mj-image></mj-column><mj-column vertical-align="middle" padding="0 0 0 12px"><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'imageTextTitle')}</mj-text><mj-text font-size="15px" line-height="23px" color="${muted(ctx)}">${c(ctx, 'imageTextText')}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'imageTextCta'), 'left')}</mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-text-image',
        category: 'content',
        icon: 'layoutPanelRight',
        // `direction="rtl"`: en el celular la imagen queda arriba y en la computadora, a la derecha.
        content: (ctx) =>
            `<mj-section direction="rtl" padding="16px 24px" background-color="${themeOf(ctx).paper}">` +
            `<mj-column vertical-align="middle" padding="0 0 0 12px"><mj-image src="${img(ctx, 'square')}" alt="" border-radius="12px" padding="0"></mj-image></mj-column>` +
            `<mj-column vertical-align="middle" padding="0 12px 0 0"><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'textImageTitle')}</mj-text><mj-text font-size="15px" line-height="23px" color="${muted(ctx)}">${c(ctx, 'textImageText')}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'textImageCta'), 'left')}</mj-column>` +
            `</mj-section>`,
    },
    {
        id: 'igr-gallery',
        category: 'content',
        icon: 'images',
        // `mj-group`: las tres fotos siguen en fila en el celular.
        content: (ctx) =>
            section(
                ctx,
                `<mj-group>${[1, 2, 3].map((n) => `<mj-column padding="0 4px"><mj-image src="${img(ctx, 'square')}" alt="${c(ctx, `galleryAlt${n}`)}" href="{{ tienda.url }}" border-radius="10px" padding="0"></mj-image></mj-column>`).join('')}</mj-group>`,
                '12px 20px',
            ),
    },
    {
        // Ningún correo reproduce video: la miniatura y el botón llevan al video (al soltarlo se pega el enlace).
        id: VIDEO_BLOCK_ID,
        category: 'content',
        icon: 'video',
        content: (ctx) => videoContent(ctx),
    },
    {
        id: 'igr-button',
        category: 'content',
        icon: 'mousePointerClick',
        content: (ctx) => section(ctx, `<mj-column>${button(ctx, '{{ tienda.url }}', c(ctx, 'button'))}</mj-column>`, '8px 24px 16px'),
    },
    {
        id: 'igr-buttons',
        category: 'content',
        icon: 'twoButtons',
        content: (ctx) =>
            section(
                ctx,
                `<mj-column padding="0 6px">${button(ctx, '{{ tienda.url }}', c(ctx, 'buttonsPrimary'))}</mj-column><mj-column padding="0 6px">${outlineButton(ctx, '{{ tienda.whatsapp_url | default: tienda.url }}', c(ctx, 'buttonsSecondary'))}</mj-column>`,
                '8px 24px 16px',
            ),
    },
    {
        id: 'igr-whatsapp',
        category: 'content',
        icon: 'messageCircle',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="16px">{% if tienda.whatsapp_url != "" %}<a href="{{ tienda.whatsapp_url }}" style="display:inline-block;background:#25D366;color:#0b3d2e;padding:12px 22px;border-radius:8px;font-weight:600;text-decoration:none">${c(ctx, 'whatsapp')}</a>{% endif %}</mj-text></mj-column>`,
                '8px 24px 16px',
            ),
    },
    {
        id: 'igr-social',
        category: 'content',
        icon: 'share2',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="14px" color="${muted(ctx)}">${c(ctx, 'social')}</mj-text><mj-social mode="horizontal" icon-size="28px" font-size="13px" padding="4px 0 8px"><mj-social-element name="facebook" href="https://www.facebook.com/"></mj-social-element><mj-social-element name="instagram" href="https://www.instagram.com/"></mj-social-element><mj-social-element name="youtube" href="https://www.youtube.com/"></mj-social-element><mj-social-element name="linkedin" href="https://www.linkedin.com/"></mj-social-element></mj-social></mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-testimonial',
        category: 'content',
        icon: 'quote',
        content: (ctx) =>
            section(ctx, 
                `<mj-column background-color="${soft(ctx)}" border-radius="12px" padding="20px 8px"><mj-text align="center" font-size="22px" color="#f59e0b">★★★★★</mj-text><mj-text align="center" font-size="17px" line-height="26px" font-style="italic" color="${ink(ctx)}">${c(ctx, 'testimonialText')}</mj-text><mj-text align="center" font-size="14px" font-weight="600" color="${muted(ctx)}">${c(ctx, 'testimonialAuthor')}</mj-text></mj-column>`,
                '12px 24px',
            ),
    },
    {
        id: 'igr-faq',
        category: 'content',
        icon: 'circleQuestionMark',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'faqTitle')}</mj-text>${[1, 2, 3]
                    .map(
                        (n) =>
                            `<mj-text font-size="15px" line-height="22px" color="${ink(ctx)}" padding="10px 0 0"><strong>${c(ctx, `faqQ${n}`)}</strong><br><span style="color:${muted(ctx)}">${c(ctx, `faqA${n}`)}</span></mj-text>`,
                    )
                    .join('')}</mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-checklist',
        category: 'content',
        icon: 'listChecks',
        content: (ctx) =>
            section(
                ctx,
                `<mj-column><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'checklistTitle')}</mj-text><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}" padding-top="0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">${[1, 2, 3, 4]
                    .map(
                        (n) =>
                            `<tr><td width="28" valign="top" style="padding:6px 0;color:${ctx.brand};font-weight:700;font-size:18px">✓</td><td valign="top" style="padding:6px 0">${c(ctx, `checklistItem${n}`)}</td></tr>`,
                    )
                    .join('')}</table></mj-text></mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-steps',
        category: 'content',
        icon: 'listOrdered',
        content: (ctx) =>
            section(ctx, `<mj-column><mj-text align="center" font-size="22px" line-height="30px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'stepsTitle')}</mj-text></mj-column>`, '20px 24px 0') +
            section(
                ctx,
                [1, 2, 3]
                    .map(
                        (n) =>
                            // Un círculo con una celda de tabla: Outlook lo pinta cuadrado y los demás, redondo.
                            `<mj-column padding="0 6px"><mj-text align="center" padding="8px 0"><table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td width="36" height="36" align="center" valign="middle" style="width:36px;height:36px;border-radius:18px;background-color:${ctx.brand};color:${ctx.onBrand};font-size:16px;font-weight:700">${n}</td></tr></table></mj-text><mj-text align="center" font-size="16px" font-weight="700" color="${ink(ctx)}">${c(ctx, `step${n}Title`)}</mj-text><mj-text align="center" font-size="14px" line-height="21px" color="${muted(ctx)}" padding-top="0">${c(ctx, `step${n}Text`)}</mj-text></mj-column>`,
                    )
                    .join(''),
                '8px 18px 20px',
            ),
    },
    {
        id: 'igr-stats',
        category: 'content',
        icon: 'trendingUp',
        content: (ctx) =>
            section(
                ctx,
                [1, 2, 3]
                    .map(
                        (n) =>
                            `<mj-column padding="0 6px"><mj-text align="center" font-size="32px" line-height="38px" font-weight="700" color="${ink(ctx)}" padding-bottom="2px">${c(ctx, `statNumber${n}`)}</mj-text><mj-text align="center" font-size="14px" line-height="20px" color="${muted(ctx)}" padding-top="0">${c(ctx, `statLabel${n}`)}</mj-text></mj-column>`,
                    )
                    .join(''),
                '20px 18px',
            ),
    },
    {
        id: 'igr-table',
        category: 'content',
        icon: 'table',
        content: (ctx) =>
            section(
                ctx,
                `<mj-column><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'tableTitle')}</mj-text><mj-text font-size="15px" line-height="22px" color="${ink(ctx)}" padding-top="0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse"><tr><td style="padding:8px 0;border-bottom:2px solid ${line(ctx)};font-size:13px;font-weight:600;color:${muted(ctx)}">${c(ctx, 'tableHead1')}</td><td align="right" style="padding:8px 0;border-bottom:2px solid ${line(ctx)};font-size:13px;font-weight:600;color:${muted(ctx)}">${c(ctx, 'tableHead2')}</td></tr>${[1, 2, 3]
                    .map(
                        (n) =>
                            `<tr><td style="padding:10px 0;border-bottom:1px solid ${line(ctx)}">${c(ctx, `tableRow${n}`)}</td><td align="right" style="padding:10px 0;border-bottom:1px solid ${line(ctx)};font-weight:600">${c(ctx, `tableValue${n}`)}</td></tr>`,
                    )
                    .join('')}</table></mj-text></mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-review',
        category: 'content',
        icon: 'star',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="22px" line-height="30px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'reviewTitle')}</mj-text><mj-text align="center" font-size="15px" line-height="22px" color="${muted(ctx)}">${c(ctx, 'reviewText')}</mj-text><mj-text align="center" font-size="36px" line-height="40px"><a href="{{ enlaces.resena }}5" style="text-decoration:none;color:#f59e0b">★★★★★</a></mj-text></mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-nps',
        category: 'content',
        icon: 'gauge',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="18px" line-height="26px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'npsTitle')}</mj-text><mj-text align="center" font-size="14px" color="${ink(ctx)}"><div>{% for n in (0..10) %}<a href="{{ enlaces.nps }}{{ n }}" style="display:inline-block;width:30px;line-height:30px;margin:2px;border:1px solid ${line(ctx)};border-radius:6px;color:${ink(ctx)};text-decoration:none;text-align:center">{{ n }}</a>{% endfor %}</div></mj-text><mj-text align="center" font-size="12px" color="${muted(ctx)}">${c(ctx, 'npsScale')}</mj-text></mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-signature',
        category: 'content',
        icon: 'penLine',
        content: (ctx) =>
            section(ctx, `<mj-column><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'signature')}<br><strong>${c(ctx, 'signatureTeam')} {{ tienda.nombre }}</strong></mj-text></mj-column>`, '8px 24px 16px'),
    },
    { id: 'igr-legal-footer', category: 'content', icon: 'scale', content: LEGAL },

    /* ── Tu tienda ── */
    {
        id: 'igr-product',
        category: 'store',
        icon: 'package',
        audience: 'store',
        content: (ctx) =>
            section(ctx, 
                `<mj-column border="1px solid ${line(ctx)}" border-radius="12px" padding="8px 0"><mj-image src="{{ producto.imagen }}" alt="{{ producto.nombre }}" href="{{ producto.url }}" padding="16px 16px 0" border-radius="8px"></mj-image><mj-text align="center" font-size="18px" font-weight="600" color="${ink(ctx)}">{{ producto.nombre }}</mj-text><mj-text align="center" font-size="16px" color="${ink(ctx)}">{% if producto.precio_anterior != "" and producto.precio_anterior != producto.precio %}<s style="color:${muted(ctx)}">{{ producto.precio_anterior | moneda }}</s>&nbsp; {% endif %}<strong>{{ producto.precio | moneda }}</strong></mj-text>${button(ctx, '{{ producto.url }}', c(ctx, 'product'))}</mj-column>`,
            ),
    },
    {
        id: 'igr-recommendations',
        category: 'store',
        icon: 'sparkles',
        audience: 'store',
        content: (ctx) => productCards(ctx, 'recomendaciones.para_ti', c(ctx, 'recoTitle')),
    },
    {
        id: 'igr-best-sellers',
        category: 'store',
        icon: 'layoutGrid',
        audience: 'store',
        content: (ctx) => productCards(ctx, 'recomendaciones.mas_vendidos', c(ctx, 'bestTitle')),
    },
    // Al soltarlo se elige de dónde salen los productos (EmailCanvas → CarouselSourceDialog); sin elegir, las novedades.
    { id: CAROUSEL_BLOCK_ID, category: 'store', icon: 'galleryHorizontal', audience: 'store', content: (ctx) => carouselContent(ctx) },
    {
        id: 'igr-cart',
        category: 'store',
        icon: 'shoppingCart',
        audience: 'store',
        // Una tabla por producto, dentro de su <div>: sin float ni object-fit, que Outlook no entiende.
        content: (ctx) =>
            section(
                ctx,
                `<mj-column border="1px solid ${line(ctx)}" border-radius="12px" padding="8px 12px"><mj-text font-size="18px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'cartTitle')}</mj-text><mj-text font-size="14px" line-height="20px" color="${ink(ctx)}"><div>{% for item in carrito.items limit: 6 %}<div><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-bottom:1px solid ${line(ctx)}"><tr><td width="68" valign="middle" style="padding:10px 12px 10px 0">{% if item.imagen and item.imagen != "" %}<img src="{{ item.imagen }}" alt="{{ item.nombre }}" width="56" style="width:56px;height:auto;border:0;border-radius:6px;display:block">{% endif %}</td><td valign="middle" style="padding:10px 0"><a href="{{ item.url }}" style="color:${ink(ctx)};font-weight:600;text-decoration:none">{{ item.nombre }}</a><br><span style="color:${muted(ctx)}">${c(ctx, 'cartQty')}: {{ item.cantidad }}</span></td><td align="right" valign="middle" style="padding:10px 0 10px 12px;font-weight:600;white-space:nowrap">{{ item.precio | moneda }}</td></tr></table></div>{% endfor %}</div><p style="margin:12px 0 4px;font-weight:600">${c(ctx, 'cartSubtotal')}: {{ carrito.subtotal | moneda }}</p></mj-text>${button(ctx, '{{ carrito.url_restaurar }}', c(ctx, 'cartCta'))}</mj-column>`,
            ),
    },
    { id: 'igr-coupon', category: 'store', icon: 'ticketPercent', audience: 'store', content: coupon },
    {
        id: 'igr-points',
        category: 'store',
        icon: 'award',
        audience: 'store',
        content: (ctx) =>
            section(ctx, 
                `<mj-column background-color="${soft(ctx)}" border-radius="12px" padding="12px 0"><mj-text align="center" font-size="13px" letter-spacing="1px" color="${muted(ctx)}">${c(ctx, 'pointsLabel').toUpperCase()}</mj-text><mj-text align="center" font-size="34px" font-weight="700" color="${ink(ctx)}">{{ contacto.puntos }} ${c(ctx, 'pointsUnit')}</mj-text><mj-text align="center" font-size="14px" color="${muted(ctx)}">{% if contacto.nivel != "" %}${c(ctx, 'pointsTier')} {{ contacto.nivel }}{% endif %}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'pointsCta'))}</mj-column>`,
            ),
    },
    {
        id: 'igr-order',
        category: 'store',
        icon: 'receipt',
        audience: 'store',
        content: (ctx) =>
            section(ctx, 
                `<mj-column border="1px solid ${line(ctx)}" border-radius="12px" padding="8px 12px"><mj-text font-size="18px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'orderTitle')} #{{ pedido.numero }}</mj-text><mj-text font-size="15px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'orderTotal')}: <strong>{{ pedido.total | moneda }}</strong>{% if pedido.metodo_pago != "" %}<br>${c(ctx, 'orderPayment')}: {{ pedido.metodo_pago }}{% endif %}</mj-text></mj-column>`,
            ),
    },

    /* ── Tus servicios ── */
    {
        id: 'igr-appointment',
        category: 'services',
        icon: 'calendarCheck',
        audience: 'services',
        content: (ctx) =>
            section(ctx, 
                `<mj-column background-color="${soft(ctx)}" border-radius="12px" padding="12px 8px"><mj-text font-size="13px" letter-spacing="1px" color="${muted(ctx)}">${c(ctx, 'apptTitle').toUpperCase()}</mj-text><mj-text font-size="20px" line-height="28px" font-weight="700" color="${ink(ctx)}">{{ cita.servicio }}</mj-text><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">{{ cita.fecha }} · {{ cita.hora }}{% if cita.lugar != "" %}<br><span style="color:${muted(ctx)}">{{ cita.lugar }}</span>{% endif %}</mj-text>${button(ctx, '{{ cita.enlace }}', c(ctx, 'apptCta'), 'left')}</mj-column>`,
            ),
    },
    {
        id: 'igr-book',
        category: 'services',
        icon: 'calendarPlus',
        audience: 'services',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="22px" line-height="30px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'bookTitle')}</mj-text><mj-text align="center" font-size="15px" line-height="22px" color="${muted(ctx)}">${c(ctx, 'bookText')}</mj-text>${button(ctx, '{{ enlaces.agendar | default: tienda.url }}', c(ctx, 'bookCta'))}</mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-quote',
        category: 'services',
        icon: 'calculator',
        audience: 'services',
        content: (ctx) =>
            section(ctx, 
                `<mj-column border="1px solid ${line(ctx)}" border-radius="12px" padding="12px 8px"><mj-text font-size="13px" letter-spacing="1px" color="${muted(ctx)}">${c(ctx, 'quoteTitle').toUpperCase()}</mj-text><mj-text font-size="18px" font-weight="600" color="${ink(ctx)}">{{ cotizacion.servicio | default: '${c(ctx, 'quoteFallback')}' }}</mj-text><mj-text font-size="15px" color="${ink(ctx)}">${c(ctx, 'quoteValue')}: <strong>{{ cotizacion.valor | moneda }}</strong></mj-text>${button(ctx, '{{ cotizacion.enlace | default: tienda.whatsapp_url | default: tienda.url }}', `{% if cotizacion.enlace %}${c(ctx, 'quoteSee')}{% else %}${c(ctx, 'quoteCta')}{% endif %}`, 'left')}</mj-column>`,
            ),
    },
    {
        id: 'igr-event',
        category: 'services',
        icon: 'calendarDays',
        audience: 'services',
        content: (ctx) =>
            section(ctx, 
                `<mj-column background-color="${soft(ctx)}" border-radius="12px" padding="12px 8px"><mj-text align="center" font-size="13px" letter-spacing="1px" color="${muted(ctx)}">${c(ctx, 'eventTitle').toUpperCase()}</mj-text><mj-text align="center" font-size="22px" line-height="30px" font-weight="700" color="${ink(ctx)}">{{ evento.nombre | default: '${c(ctx, 'eventFallback')}' }}</mj-text><mj-text align="center" font-size="16px" color="${ink(ctx)}">{% if evento.fecha and evento.fecha != "" %}{{ evento.fecha }}{% endif %}{% if evento.hora and evento.hora != "" %} · {{ evento.hora }}{% endif %}</mj-text>${button(ctx, '{{ evento.enlace }}', c(ctx, 'eventCta'))}</mj-column>`,
            ),
    },

    /* ── Secciones listas ── */
    {
        id: 'igr-sec-welcome',
        category: 'sections',
        icon: 'handHeart',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="28px" line-height="36px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'welcomeTitle')}</mj-text><mj-text align="center" font-size="16px" line-height="24px" color="${muted(ctx)}">${c(ctx, 'welcomeText')}</mj-text></mj-column>`,
                '28px 32px 8px',
            ) +
            section(ctx, 
                [1, 2, 3]
                    .map(
                        (n) =>
                            `<mj-column padding="0 6px"><mj-text align="center" font-size="15px" font-weight="700" color="${ink(ctx)}">${c(ctx, `welcomeBenefit${n}`)}</mj-text><mj-text align="center" font-size="14px" line-height="21px" color="${muted(ctx)}">${c(ctx, `welcomeBenefitText${n}`)}</mj-text></mj-column>`,
                    )
                    .join(''),
                '8px 18px',
            ) +
            section(ctx, `<mj-column>${button(ctx, '{{ tienda.url }}', c(ctx, 'welcomeCta'))}</mj-column>`, '8px 24px 24px'),
    },
    {
        id: 'igr-sec-news',
        category: 'sections',
        icon: 'newspaper',
        content: (ctx) =>
            section(ctx, `<mj-column><mj-image src="${img(ctx, 'image')}" alt="" border-radius="12px" padding="0"></mj-image></mj-column>`, '16px 24px 0') +
            section(ctx, 
                `<mj-column><mj-text font-size="13px" letter-spacing="1px" color="${ctx.brand}">${c(ctx, 'newsKicker').toUpperCase()}</mj-text><mj-text font-size="24px" line-height="32px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'newsTitle')}</mj-text><mj-text font-size="16px" line-height="24px" color="${muted(ctx)}">${c(ctx, 'newsText')}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'newsCta'), 'left')}</mj-column>`,
                '8px 24px 24px',
            ),
    },
    {
        id: 'igr-sec-promo',
        category: 'sections',
        icon: 'megaphone',
        audience: 'store',
        content: (ctx) =>
            section(ctx, 
                `<mj-column><mj-text align="center" font-size="13px" letter-spacing="1px" color="${ctx.brand}">${c(ctx, 'promoKicker').toUpperCase()}</mj-text><mj-text align="center" font-size="28px" line-height="36px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'promoTitle')}</mj-text><mj-text align="center" font-size="16px" line-height="24px" color="${muted(ctx)}">${c(ctx, 'promoText')}</mj-text></mj-column>`,
                '28px 32px 8px',
            ) + coupon(ctx),
    },
    {
        id: 'igr-sec-reminder',
        category: 'sections',
        icon: 'bell',
        content: (ctx) =>
            section(ctx, 
                `<mj-column background-color="${soft(ctx)}" border-radius="12px" padding="16px 12px"><mj-text font-size="22px" line-height="30px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'reminderTitle')}</mj-text><mj-text font-size="16px" line-height="24px" color="${ink(ctx)}">${c(ctx, 'reminderText')}</mj-text>${button(ctx, '{{ tienda.url }}', c(ctx, 'reminderCta'), 'left')}</mj-column>`,
                '16px 24px',
            ),
    },
    {
        id: 'igr-sec-social-proof',
        category: 'sections',
        icon: 'trophy',
        content: (ctx) =>
            section(ctx, `<mj-column><mj-text align="center" font-size="24px" line-height="32px" font-weight="700" color="${ink(ctx)}">${c(ctx, 'proofTitle')}</mj-text></mj-column>`, '24px 24px 0') +
            section(ctx, 
                [1, 2]
                    .map(
                        (n) =>
                            `<mj-column padding="0 6px"><mj-text align="center" font-size="18px" color="#f59e0b">★★★★★</mj-text><mj-text align="center" font-size="15px" line-height="23px" font-style="italic" color="${ink(ctx)}">${c(ctx, `proofQuote${n}`)}</mj-text><mj-text align="center" font-size="13px" font-weight="600" color="${muted(ctx)}">${c(ctx, `proofAuthor${n}`)}</mj-text></mj-column>`,
                    )
                    .join(''),
                '8px 18px',
            ) +
            section(ctx, `<mj-column>${button(ctx, '{{ tienda.url }}', c(ctx, 'proofCta'))}</mj-column>`, '8px 24px 24px'),
    },
];

/** Los bloques con datos que solo hay en automatizaciones (0.84.0): el producto visto, el carrito, el pedido, la cita, la cotización y el evento. */
export const AUTOMATION_BLOCKS = ['igr-product', 'igr-cart', 'igr-order', 'igr-appointment', 'igr-quote', 'igr-event'];

/** Los de tienda que salen de sus pedidos o de sus cupones: a quien vende en el chat (0.95.0) le quedarían vacíos. */
const ORDER_BLOCKS = ['igr-cart', 'igr-coupon', 'igr-points', 'igr-order', 'igr-sec-promo'];

/**
 * Los bloques que ve un negocio: sin tienda no hay carrito, cupón, puntos ni pedidos; sin servicios, ni citas ni cotizaciones. En una
 * campaña no van los de automatizaciones: a todas las personas les saldrían vacíos. `products`: vende productos en una web que no manda los pedidos.
 */
export function blocksFor(business: { store: boolean; services: boolean; products?: boolean | undefined }, scope: MessageScope = 'library'): EmailBlock[] {
    const store = (b: EmailBlock) => business.store || (business.products === true && !ORDER_BLOCKS.includes(b.id));
    return EMAIL_BLOCKS.filter((b) => (b.audience === 'store' ? store(b) : b.audience === 'services' ? business.services : true)).filter(
        (b) => scope !== 'campaign' || !AUTOMATION_BLOCKS.includes(b.id),
    );
}
