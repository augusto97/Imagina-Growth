import { type BlockContext, themeOf } from './blocks';
import { escapeText } from './carousel';

/*
 * El bloque de video del correo (modulos.md M08, 0.63.0). Ningún programa de correo (Gmail, Outlook, Apple Mail…)
 * reproduce un video dentro del mensaje: lo que funciona en todos es una miniatura con enlace y un botón que llevan
 * al video. Al soltar el bloque se pega el enlace (`VideoLinkDialog`); de YouTube sale sola la miniatura.
 */

export const VIDEO_BLOCK_ID = 'igr-video';

export type VideoProvider = 'youtube' | 'vimeo' | 'other';

export interface VideoLink {
    provider: VideoProvider;
    /** A dónde llevan la miniatura y el botón. */
    href: string;
    /** El ID de YouTube (11 caracteres) o de Vimeo. */
    id: string | null;
}

const YOUTUBE_ID = /^[A-Za-z0-9_-]{11}$/;
const YOUTUBE_HOSTS = new Set(['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com']);

/** Lee un enlace de video (solo https o http). null si no es un enlace. */
export function parseVideoLink(raw: string): VideoLink | null {
    const text = raw.trim();
    if (text === '') return null;
    let url: URL;
    try {
        url = new URL(/^[a-z][a-z0-9+.-]*:/i.test(text) ? text : `https://${text}`);
    } catch {
        return null;
    }
    if (url.protocol !== 'https:' && url.protocol !== 'http:') return null;
    const host = url.hostname.toLowerCase();
    if (!host.includes('.')) return null;

    const youtube = youtubeId(url, host);
    if (youtube) return { provider: 'youtube', id: youtube, href: `https://www.youtube.com/watch?v=${youtube}` };

    if (host === 'vimeo.com' || host === 'www.vimeo.com' || host === 'player.vimeo.com') {
        const id = /\/(\d{5,})(?:\/|$)/.exec(url.pathname)?.[1] ?? null;
        if (id) return { provider: 'vimeo', id, href: `https://vimeo.com/${id}` };
    }
    url.protocol = 'https:';
    return { provider: 'other', id: null, href: url.toString() };
}

function youtubeId(url: URL, host: string): string | null {
    let candidate: string | null = null;
    if (host === 'youtu.be') candidate = url.pathname.split('/')[1] ?? null;
    else if (YOUTUBE_HOSTS.has(host)) {
        const parts = url.pathname.split('/').filter(Boolean);
        if (parts[0] === 'watch') candidate = url.searchParams.get('v');
        else if (['shorts', 'embed', 'live', 'v'].includes(parts[0] ?? '')) candidate = parts[1] ?? null;
    }
    return candidate && YOUTUBE_ID.test(candidate) ? candidate : null;
}

/**
 * Las miniaturas de YouTube en orden de preferencia: la grande (1280 × 720) no existe en todos los videos y la de
 * respaldo (480 × 360) trae franjas negras; el diálogo prueba cuál carga.
 */
export function youtubeThumbnails(id: string): string[] {
    return ['maxresdefault', 'hq720', 'hqdefault'].map((name) => `https://i.ytimg.com/vi/${id}/${name}.jpg`);
}

/** La miniatura de un enlace de YouTube que no existe: una imagen gris de 120 × 90. */
export function isMissingThumbnail(naturalWidth: number): boolean {
    return naturalWidth <= 120;
}

/** El MJML del bloque. Sin enlace, la imagen de muestra lleva a la tienda. */
export function videoContent(ctx: BlockContext, link?: { href: string; thumbnail: string | null; title?: string | null } | null): string {
    const theme = themeOf(ctx);
    const href = link ? escapeAttr(link.href) : '{{ tienda.url }}';
    const thumbnail = link?.thumbnail ? escapeAttr(link.thumbnail) : `${ctx.origin}/images/email/placeholder-image.png`;
    const alt = escapeAttr(escapeText(ctx.t('templates.blockCopy.videoAlt')));
    const title = link?.title?.trim() ? escapeText(link.title.trim()) : null;
    return (
        `<mj-section padding="12px 24px" background-color="${theme.paper}"><mj-column>` +
        (title ? `<mj-text font-size="20px" line-height="28px" font-weight="700" color="${theme.ink}">${title}</mj-text>` : '') +
        `<mj-image src="${thumbnail}" alt="${alt}" href="${href}" border-radius="12px" padding="0"></mj-image>` +
        `<mj-button href="${href}" align="center" background-color="${ctx.brand}" color="${ctx.onBrand}" font-size="15px" font-weight="600" border-radius="${theme.radius}px" inner-padding="12px 24px" padding="14px 0 0">${escapeText(ctx.t('templates.blockCopy.videoCta'))}</mj-button>` +
        `</mj-column></mj-section>`
    );
}

/** Para un atributo: sin comillas ni etiquetas (el enlace ya pasó por `URL`). */
function escapeAttr(value: string): string {
    return value.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}
