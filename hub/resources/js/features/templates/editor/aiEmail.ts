import type { TemplateCategory } from '../api';
import { BLANK_EMAIL_MJML } from '../content';
import { type BlockContext, blockParts as P, themeOf } from './blocks';
import { carouselList, escapeText } from './carousel';

/*
 * «Crear con IA» del editor de correo (0.63.0, modulos.md M08). El hub (`POST copilot/content/email`,
 * `ContentWriter::email`) solo escribe los textos, por secciones y sin HTML; aquí se arma el MJML con las mismas piezas de
 * los bloques (`blockParts`) y el estilo del correo abierto. Así el correo de la IA es como uno armado a mano: tablas de
 * MJML que se ven bien en Gmail y Outlook, botones que Outlook pinta y el pie legal de siempre.
 *
 * Arriba va el logo del negocio; abajo el pie legal con la baja (marketing) o el del negocio sin la baja (un correo que
 * solo informa). Los botones nunca llevan una dirección escrita por la IA: van a la tienda, a WhatsApp o a agendar.
 */

export type AiEmailKind = 'promo' | 'news' | 'welcome' | 'reminder' | 'thanks' | 'other';

/** Los tipos de correo en el orden en que se ofrecen (`ContentWriter::EMAIL_KINDS`). */
export const AI_EMAIL_KINDS: AiEmailKind[] = ['promo', 'news', 'welcome', 'reminder', 'thanks', 'other'];

export type AiEmailLink = 'store' | 'whatsapp' | 'book';
export type AiProductSource = 'para_ti' | 'mas_vendidos' | 'novedades' | 'en_oferta';
export type AiEmailCategory = 'marketing' | 'utility';

export interface AiButton {
    label: string;
    link: AiEmailLink;
}

export type AiEmailSection =
    | { type: 'hero'; title: string; text: string; button: AiButton | null }
    | { type: 'text'; title: string | null; text: string }
    | { type: 'features'; title: string | null; items: { title: string; text: string }[] }
    | { type: 'image_text'; title: string; text: string; button: AiButton | null }
    | { type: 'button'; button: AiButton }
    | { type: 'faq'; title: string | null; items: { q: string; a: string }[] }
    | { type: 'products'; title: string; source: AiProductSource }
    | { type: 'coupon'; title: string; text: string }
    | { type: 'book'; title: string; text: string; button: AiButton | null }
    | { type: 'whatsapp'; text: string; label: string }
    | { type: 'signature'; text: string };

/** Lo que responde el hub. */
export interface AiEmail {
    id: string;
    subject: string;
    preheader: string;
    sections: AiEmailSection[];
    /** Lo que se pidió y la IA no escribió para no inventar, en una frase; null si no dejó nada. */
    left_out: string | null;
}

/** El pedido que se manda al hub. */
export interface AiEmailBrief {
    goal: string;
    offer: string | null;
    audience: string | null;
    kind: AiEmailKind;
    category: AiEmailCategory;
}

/** Los largos del formulario (los de `CopilotController::brief`). */
export const AI_BRIEF_MAX = { goal: 500, offer: 300, audience: 300 } as const;
export const AI_GOAL_MIN = 3;

/** A dónde va cada botón: nunca una dirección escrita por la IA. */
export const AI_LINKS: Record<AiEmailLink, string> = {
    store: '{{ tienda.url }}',
    whatsapp: '{{ tienda.whatsapp_url | default: tienda.url }}',
    book: '{{ enlaces.agendar | default: tienda.url }}',
};

/** La categoría para la IA: un correo transaccional o de utilidad solo informa. */
export function aiCategory(category: TemplateCategory): AiEmailCategory {
    return category === 'marketing' ? 'marketing' : 'utility';
}

/** El pedido listo para enviar, o null si falta el objetivo. */
export function aiBriefBody(form: { goal: string; offer: string; audience: string; kind: AiEmailKind }, category: TemplateCategory): AiEmailBrief | null {
    const goal = form.goal.trim();
    if (goal.length < AI_GOAL_MIN) return null;
    const optional = (v: string) => (v.trim() === '' ? null : v.trim());
    return { goal, offer: optional(form.offer), audience: optional(form.audience), kind: form.kind, category: aiCategory(category) };
}

const NAME_RE = /\{\{\s*contacto\.nombre\s*\}\}/;
const MARK = '\u{E000}';
const IF_NAME = '{% if contacto.nombre != "" %}';
const END_IF = '{% endif %}';

/**
 * Un texto de la IA listo para el correo: escapado, con sus saltos de línea y con el nombre solo si la persona lo tiene.
 * Sin nombre, «Hola {{ contacto.nombre }}, …» queda «Hola, …» y «{{ contacto.nombre }}, mira…» queda «mira…», en lugar
 * de «Hola , …». Con `plain` (el asunto y el preencabezado) no se escapa ni hay saltos de línea.
 */
export function aiText(value: string, plain = false): string {
    const parts = value.trim().split(new RegExp(NAME_RE.source, 'g'));
    let out = parts.map((p) => (plain ? p.replace(/[{}]/g, '').replace(/\s*\n\s*/g, ' ') : escapeText(p))).join(MARK);
    // Al empezar un párrafo (o después de ¡ ¿ « ( "): el nombre y su coma van dentro del «si».
    out = out.replace(new RegExp(`(^|\\n|[¡¿«("])(\\s*)${MARK}(,?\\s*)`, 'gu'), `$1$2${IF_NAME}${MARK}$3${END_IF}`);
    // En medio: el espacio (y la coma de antes) van con el nombre.
    out = out.replace(new RegExp(`(,?\\s+)${MARK}`, 'gu'), `${IF_NAME}$1${MARK}${END_IF}`);
    out = out.split(MARK).join('{{ contacto.nombre }}');
    if (plain) return out.trim();
    return out
        .trim()
        .replace(/\n\s*\n/g, '<br><br>')
        .replace(/\n/g, '<br>');
}

function title(ctx: BlockContext, text: string, size: number, align: 'left' | 'center' = 'left'): string {
    return `<mj-text align="${align}" font-size="${String(size)}px" line-height="${String(size + 8)}px" font-weight="700" color="${P.ink(ctx)}">${aiText(text)}</mj-text>`;
}

function paragraph(ctx: BlockContext, text: string, { align = 'left', muted = false, size = 16 }: { align?: 'left' | 'center'; muted?: boolean; size?: number } = {}): string {
    const color = muted ? P.muted(ctx) : P.ink(ctx);
    return `<mj-text align="${align}" font-size="${String(size)}px" line-height="${String(Math.round(size * 1.5))}px" color="${color}">${aiText(text)}</mj-text>`;
}

function cta(ctx: BlockContext, b: AiButton | null, align: 'left' | 'center' = 'center'): string {
    return b && b.label.trim() !== '' ? P.button(ctx, AI_LINKS[b.link], aiText(b.label), align) : '';
}

/** El MJML de una sección: una o dos `<mj-section>` con el diseño de su bloque. */
export function aiSectionMjml(s: AiEmailSection, ctx: BlockContext): string {
    switch (s.type) {
        case 'hero':
            return P.section(
                ctx,
                `<mj-column>${s.title.trim() !== '' ? title(ctx, s.title, 28, 'center') : ''}${s.text.trim() !== '' ? paragraph(ctx, s.text, { align: 'center', muted: true }) : ''}${cta(ctx, s.button)}</mj-column>`,
                '28px 32px 16px',
            );
        case 'text':
            return P.section(ctx, `<mj-column>${s.title ? title(ctx, s.title, 22) : ''}${paragraph(ctx, s.text)}</mj-column>`);
        case 'features': {
            const heading = s.title ? P.section(ctx, `<mj-column>${title(ctx, s.title, 22, 'center')}</mj-column>`, '16px 24px 0') : '';
            const items = s.items
                .map(
                    (item) =>
                        `<mj-column padding="0 6px"><mj-text align="center" font-size="20px" line-height="24px" font-weight="700" color="${ctx.brand}" padding="8px 0 0">✓</mj-text>` +
                        (item.title.trim() !== '' ? `<mj-text align="center" font-size="16px" line-height="22px" font-weight="700" color="${P.ink(ctx)}">${aiText(item.title)}</mj-text>` : '') +
                        `<mj-text align="center" font-size="14px" line-height="21px" color="${P.muted(ctx)}">${aiText(item.text)}</mj-text></mj-column>`,
                )
                .join('');
            return heading + P.section(ctx, items, '8px 18px');
        }
        case 'image_text':
            return P.section(
                ctx,
                `<mj-column vertical-align="middle" padding="0 12px 0 0"><mj-image src="${P.img(ctx, 'square')}" alt="" border-radius="12px" padding="0"></mj-image></mj-column>` +
                    `<mj-column vertical-align="middle" padding="0 0 0 12px">${s.title.trim() !== '' ? title(ctx, s.title, 20) : ''}${paragraph(ctx, s.text, { muted: true, size: 15 })}${cta(ctx, s.button, 'left')}</mj-column>`,
                '16px 24px',
            );
        case 'button':
            return P.section(ctx, `<mj-column>${cta(ctx, s.button)}</mj-column>`, '8px 24px 16px');
        case 'faq':
            return P.section(
                ctx,
                `<mj-column>${s.title ? title(ctx, s.title, 20) : ''}${s.items
                    .map(
                        (item) =>
                            `<mj-text font-size="15px" line-height="22px" color="${P.ink(ctx)}" padding="10px 0 0"><strong>${aiText(item.q)}</strong><br><span style="color:${P.muted(ctx)}">${aiText(item.a)}</span></mj-text>`,
                    )
                    .join('')}</mj-column>`,
                '16px 24px',
            );
        case 'products': {
            const heading = s.title.trim() !== '' ? s.title.trim() : ctx.t(`templates.blockCopy.carouselTitle.${s.source}`);
            return P.productCards(ctx, carouselList({ source: s.source }) ?? 'catalogo.novedades', escapeText(heading));
        }
        case 'coupon':
            return (
                P.section(
                    ctx,
                    `<mj-column>${s.title.trim() !== '' ? title(ctx, s.title, 24, 'center') : ''}${s.text.trim() !== '' ? paragraph(ctx, s.text, { align: 'center', muted: true }) : ''}</mj-column>`,
                    '24px 32px 4px',
                ) + P.coupon(ctx)
            );
        case 'book':
            // Este botón siempre lleva a agendar: es para lo que está la sección.
            return P.section(
                ctx,
                `<mj-column>${s.title.trim() !== '' ? title(ctx, s.title, 22, 'center') : ''}${s.text.trim() !== '' ? paragraph(ctx, s.text, { align: 'center', muted: true, size: 15 }) : ''}` +
                    `${cta(ctx, { label: s.button?.label ?? ctx.t('templates.blockCopy.bookCta'), link: 'book' })}</mj-column>`,
                '16px 24px',
            );
        case 'whatsapp':
            // Un `mj-button` (no un enlace con relleno, que Outlook no pinta) con el verde de WhatsApp.
            return P.section(
                ctx,
                `<mj-column>${paragraph(ctx, s.text, { align: 'center' })}<mj-button href="${AI_LINKS.whatsapp}" align="center" background-color="#25D366" color="#0b3d2e" font-size="16px" font-weight="600" border-radius="${String(themeOf(ctx).radius)}px" inner-padding="14px 28px">${aiText(s.label)}</mj-button></mj-column>`,
                '8px 24px 16px',
            );
        case 'signature':
            return P.section(ctx, `<mj-column>${paragraph(ctx, s.text)}</mj-column>`, '8px 24px 16px');
    }
}

/** El pie de un correo que solo informa: el negocio y cómo contactarlo, sin la baja (no es marketing). */
function infoFooter(ctx: BlockContext): string {
    return P.section(
        ctx,
        `<mj-column><mj-divider border-color="${P.line(ctx)}" border-width="1px" padding="0 0 16px"></mj-divider><mj-text align="center" font-size="12px" line-height="18px" color="${P.muted(ctx)}">{{ tienda.nombre }}{% if tienda.direccion != "" %} · {{ tienda.direccion }}{% endif %}{% if tienda.contacto != "" %} · {{ tienda.contacto }}{% endif %}</mj-text></mj-column>`,
        '24px 24px 32px',
    );
}

/** Todo lo que va dentro de `<mj-body>`: el logo, las secciones de la IA y el pie. */
export function aiEmailBody(sections: AiEmailSection[], ctx: BlockContext, category: AiEmailCategory): string {
    const header = P.section(ctx, `<mj-column><mj-text align="center" font-size="20px" font-weight="700" color="${P.ink(ctx)}">${P.logo}</mj-text></mj-column>`, '24px 24px 8px');
    const footer = category === 'marketing' ? P.legal(ctx) : infoFooter(ctx);
    return header + sections.map((s) => aiSectionMjml(s, ctx)).join('') + footer;
}

/**
 * El correo completo con otro contenido: la cabecera (`<mj-head>`) y los atributos del cuerpo (fondo, ancho) del correo
 * abierto se quedan, así el estilo del correo no cambia. Sin `<mj-body>`, el del correo en blanco.
 */
export function withBodyContent(mjml: string, inner: string): string {
    const open = /<mj-body\b[^>]*>/i.exec(mjml);
    const close = open ? mjml.toLowerCase().lastIndexOf('</mj-body>') : -1;
    if (!open || close < open.index) return mjml === BLANK_EMAIL_MJML ? `<mjml><mj-body>${inner}</mj-body></mjml>` : withBodyContent(BLANK_EMAIL_MJML, inner);
    const start = open.index + open[0].length;
    return `${mjml.slice(0, start)}${inner}${mjml.slice(close)}`;
}

/** El asunto y el preencabezado para los campos del editor, con el nombre solo si lo hay. */
export function aiSubjectLine(r: Pick<AiEmail, 'subject' | 'preheader'>): { subject: string; preheader: string } {
    return { subject: aiText(r.subject, true), preheader: aiText(r.preheader, true) };
}
