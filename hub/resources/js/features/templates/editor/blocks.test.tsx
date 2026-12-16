import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import i18n from '@/lib/i18n';
import es from '@/locales/es-CO/templates.json';
import { BASE_THEME, type BlockContext, EMAIL_BLOCKS, blocksFor, themeOf } from './blocks';
import { DOC_DEFAULTS, type DocSnapshot, blockLook, mix } from './documentStyle';
import { VIDEO_BLOCK_ID, isMissingThumbnail, parseVideoLink, videoContent, youtubeThumbnails } from './video';
import { VideoLinkDialog } from './VideoLinkDialog';

/*
 * Bloques del correo (modulos.md M08, 0.63.0): los nuevos, que tomen el estilo del correo abierto, que se vean bien
 * en Outlook (tablas fantasma, sin float) y el bloque de video. Textos reales de es-CO.
 */

const t = (key: string, opts?: Record<string, unknown>): string => (opts ? i18n.t(key, opts) : i18n.t(key));
const ctx: BlockContext = { brand: '#4f46e5', onBrand: '#ffffff', origin: 'https://growth.test', t };
const block = (id: string) => {
    const found = EMAIL_BLOCKS.find((b) => b.id === id);
    if (!found) throw new Error(`Falta el bloque ${id}`);
    return found;
};

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('los bloques nuevos', () => {
    const fresh = ['igr-navbar', 'igr-announcement', 'igr-hero-image', 'igr-text-image', 'igr-gallery', VIDEO_BLOCK_ID, 'igr-buttons', 'igr-checklist', 'igr-steps', 'igr-stats', 'igr-table'];

    it('están para todos los negocios, con nombre y sin textos que falten', () => {
        const names = es.templates.blocks.items as Record<string, string>;
        const copy = es.templates.blockCopy as Record<string, unknown>;
        const forServices = blocksFor({ store: false, services: true }).map((b) => b.id);
        for (const id of fresh) {
            expect(forServices, id).toContain(id);
            expect(names[id], id).toBeTruthy();
        }
        // Cada texto que pide un bloque existe en es-CO (nada de «templates.blockCopy.x» en el correo).
        for (const b of EMAIL_BLOCKS) {
            const used: string[] = [];
            b.content({ ...ctx, t: (key: string) => (used.push(key), key) });
            for (const key of used) {
                const leaf = key.replace('templates.blockCopy.', '').split('.')[0] ?? '';
                expect(copy[leaf], `${b.id}: ${key}`).toBeDefined();
            }
            expect(names[b.id], b.id).toBeTruthy();
        }
    });

    it('la portada de fondo cubre la sección y el texto e imagen pone la imagen arriba en el celular', () => {
        const hero = block('igr-hero-image').content(ctx);
        expect(hero).toContain('background-size="cover"');
        expect(hero).toContain('placeholder-cover.png');
        expect(hero).toContain('background-color="#1e293b"');
        expect(block('igr-text-image').content(ctx)).toContain('direction="rtl"');
        expect(block('igr-gallery').content(ctx)).toMatch(/<mj-group>(<mj-column[^>]*><mj-image[^>]*><\/mj-image><\/mj-column>){3}<\/mj-group>/);
    });

    it('el menú usa mj-navbar sin hamburguesa y el aviso va del color de la marca', () => {
        const nav = block('igr-navbar').content(ctx);
        expect(nav).toContain('<mj-navbar align="center" hamburger="">');
        expect(nav.match(/<mj-navbar-link /g)).toHaveLength(3);
        const bar = block('igr-announcement').content(ctx);
        expect(bar).toContain('background-color="#4f46e5"');
        expect(bar).toContain('color="#ffffff"');
    });

    it('dos botones: el segundo de contorno; los pasos con su número en una celda (Outlook)', () => {
        const two = block('igr-buttons').content(ctx);
        expect(two.match(/<mj-button /g)).toHaveLength(2);
        expect(two).toContain('border="2px solid #4f46e5"');
        const steps = block('igr-steps').content(ctx);
        expect(steps).toMatch(/<td width="36" height="36"[^>]*>1<\/td>/);
        expect(block('igr-checklist').content(ctx).match(/✓/g)).toHaveLength(4);
        expect(block('igr-table').content(ctx).match(/<tr>/g)).toHaveLength(4);
    });
});

describe('Outlook', () => {
    it('las tarjetas de productos van en fila con una tabla fantasma alrededor del bucle', () => {
        const cards = block('igr-best-sellers').content(ctx);
        expect(cards).toContain('<!--[if mso]><table role="presentation"');
        expect(cards).toMatch(/\{% for p in recomendaciones\.mas_vendidos limit: 3 %\}<!--\[if mso\]><td width="33%"/);
        expect(cards).toContain('<!--[if mso]></td><![endif]-->{% endfor %}<!--[if mso]></tr></table><![endif]-->');
    });

    it('el carrito ya no usa float ni object-fit', () => {
        const cart = block('igr-cart').content(ctx);
        expect(cart).not.toMatch(/float:|object-fit/);
        expect(cart).toContain('{% for item in carrito.items limit: 6 %}<div><table role="presentation"');
    });
});

describe('los bloques toman el estilo del correo', () => {
    it('sin tema, los colores de siempre', () => {
        expect(themeOf({})).toEqual(BASE_THEME);
        expect(block('igr-text').content(ctx)).toContain(`color="${BASE_THEME.ink}"`);
    });

    it('con tema, el fondo, el texto, lo secundario y las esquinas del correo', () => {
        const dark: BlockContext = { ...ctx, theme: { ink: '#f9fafb', muted: '#9ca3af', paper: '#0b1120', line: '#374151', soft: '#1f2937', radius: 24 } };
        const text = block('igr-image-text').content(dark);
        expect(text).toContain('background-color="#0b1120"');
        expect(text).toContain('color="#f9fafb"');
        expect(text).toContain('color="#9ca3af"');
        expect(text).toContain('border-radius="24px"');
        expect(text).not.toContain(BASE_THEME.ink);
        expect(block('igr-coupon').content(dark)).toContain('background-color="#1f2937"');
    });

    const snapshot = (nodes: DocSnapshot['nodes'], defaults: DocSnapshot['defaults'] = {}): DocSnapshot => ({ body: {}, defaults, link: null, nodes });

    it('blockLook: los botones del correo o, si no tiene, la marca', () => {
        const withButton = snapshot([{ tag: 'mj-button', attrs: { 'background-color': '#dc2626' } }]);
        expect(blockLook(withButton, { ...DOC_DEFAULTS, button: '#dc2626' }, '#4f46e5')).toMatchObject({ brand: '#dc2626', onBrand: '#ffffff' });
        expect(blockLook(snapshot([]), DOC_DEFAULTS, '#fde68a')).toMatchObject({ brand: '#fde68a', onBrand: '#111827' });
        expect(blockLook(snapshot([]), DOC_DEFAULTS, 'no')).toMatchObject({ brand: DOC_DEFAULTS.button });
    });

    it('blockLook: bordes y tarjetas mezclados con el fondo del correo', () => {
        expect(blockLook(snapshot([]), DOC_DEFAULTS, '#4f46e5').theme).toEqual(BASE_THEME);
        const dark = blockLook(snapshot([]), { ...DOC_DEFAULTS, paper: '#000000', text: '#ffffff', radius: 0 }, '#4f46e5').theme;
        expect(dark).toMatchObject({ paper: '#000000', ink: '#ffffff', radius: 0, line: mix('#000000', '#ffffff', 0.14), soft: mix('#000000', '#ffffff', 0.04) });
        expect(mix('#000000', '#ffffff', 0.5)).toBe('#808080');
        expect(mix('nada', '#ffffff', 0.5)).toBe('nada');
    });
});

describe('el enlace del video', () => {
    it('YouTube en todas sus formas', () => {
        const watch = { provider: 'youtube', id: 'dQw4w9WgXcQ', href: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' };
        expect(parseVideoLink('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s')).toEqual(watch);
        expect(parseVideoLink('youtu.be/dQw4w9WgXcQ?si=abc')).toEqual(watch);
        expect(parseVideoLink('https://m.youtube.com/shorts/dQw4w9WgXcQ')).toEqual(watch);
        expect(parseVideoLink('https://www.youtube.com/embed/dQw4w9WgXcQ')).toEqual(watch);
        expect(parseVideoLink('https://www.youtube.com/live/dQw4w9WgXcQ')).toEqual(watch);
        // Un ID que no tiene 11 caracteres no es de YouTube: queda como enlace cualquiera.
        expect(parseVideoLink('https://www.youtube.com/watch?v=corto')).toMatchObject({ provider: 'other', id: null });
    });

    it('Vimeo y otros sitios; nada que no sea un enlace', () => {
        expect(parseVideoLink('https://vimeo.com/76979871')).toEqual({ provider: 'vimeo', id: '76979871', href: 'https://vimeo.com/76979871' });
        expect(parseVideoLink('http://midominio.co/video')).toEqual({ provider: 'other', id: null, href: 'https://midominio.co/video' });
        expect(parseVideoLink('')).toBeNull();
        expect(parseVideoLink('javascript:alert(1)')).toBeNull();
        expect(parseVideoLink('hola')).toBeNull();
    });

    it('las miniaturas de YouTube, de la más grande a la de respaldo', () => {
        expect(youtubeThumbnails('abc')).toEqual(['https://i.ytimg.com/vi/abc/maxresdefault.jpg', 'https://i.ytimg.com/vi/abc/hq720.jpg', 'https://i.ytimg.com/vi/abc/hqdefault.jpg']);
        expect(isMissingThumbnail(120)).toBe(true);
        expect(isMissingThumbnail(1280)).toBe(false);
    });

    it('el bloque: miniatura con enlace y botón al mismo video', () => {
        const html = videoContent(ctx, { href: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&x="1"', thumbnail: 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hq720.jpg', title: 'Mira {{ esto }} <b>' });
        expect(html).toContain('<mj-image src="https://i.ytimg.com/vi/dQw4w9WgXcQ/hq720.jpg" alt="Ver el video" href="https://www.youtube.com/watch?v=dQw4w9WgXcQ&amp;x=&quot;1&quot;"');
        expect(html.match(/href="https:\/\/www\.youtube\.com/g)).toHaveLength(2);
        expect(html).toContain('▶  Ver el video');
        // El título no puede volverse Liquid ni HTML.
        expect(html).toContain('Mira  esto  &lt;b&gt;');
        // Sin enlace: la imagen de muestra y la tienda.
        const sample = videoContent(ctx);
        expect(sample).toContain('placeholder-image.png');
        expect(sample).toContain('href="{{ tienda.url }}"');
        expect(sample.startsWith('<mj-section')).toBe(true);
    });
});

describe('VideoLinkDialog', () => {
    it('pone un video de YouTube con la primera miniatura que existe', async () => {
        // La grande no existe (YouTube da una gris de 120 px); la siguiente sí.
        vi.stubGlobal(
            'Image',
            class {
                naturalWidth = 0;
                onload: (() => void) | null = null;
                onerror: (() => void) | null = null;
                set src(value: string) {
                    this.naturalWidth = value.includes('maxresdefault') ? 120 : 1280;
                    queueMicrotask(() => this.onload?.());
                }
            },
        );
        const onPick = vi.fn();
        render(<VideoLinkDialog open onOpenChange={() => undefined} onPick={onPick} />);
        fireEvent.change(screen.getByLabelText('Enlace del video'), { target: { value: 'https://youtu.be/dQw4w9WgXcQ' } });
        await screen.findByText('Así se verá la miniatura en el correo.');
        fireEvent.change(screen.getByLabelText('Título encima del video (opcional)'), { target: { value: 'Cómo se usa' } });
        fireEvent.click(screen.getByRole('button', { name: 'Poner el video' }));
        expect(onPick).toHaveBeenCalledWith({ href: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', thumbnail: 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hq720.jpg', title: 'Cómo se usa' });
        vi.unstubAllGlobals();
    });

    it('otro sitio: avisa que hay que cambiar la imagen; un texto que no es enlace no se puede poner', () => {
        const onPick = vi.fn();
        render(<VideoLinkDialog open onOpenChange={() => undefined} onPick={onPick} />);
        const input = screen.getByLabelText('Enlace del video');
        fireEvent.change(input, { target: { value: 'no es un enlace' } });
        expect(screen.getByRole('button', { name: 'Poner el video' })).toBeDisabled();
        fireEvent.change(input, { target: { value: 'https://vimeo.com/76979871' } });
        expect(screen.getByText('De este sitio no podemos traer la miniatura')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Poner el video' }));
        expect(onPick).toHaveBeenCalledWith({ href: 'https://vimeo.com/76979871', thumbnail: null, title: null });
    });
});
