/**
 * Cartel para imprimir con el QR (0.33.0, revisión de módulos K15): una hoja lista para el mostrador, la vitrina o un
 * volante, con el título, una línea de ayuda, el QR grande y el nombre del negocio. Se imprime desde un iframe oculto
 * con su propio documento (nada del panel se cuela en la hoja) y el texto entra con `textContent`, nunca como HTML.
 * Lógica pura con pruebas en `poster.test.tsx`.
 */

export type PaperSize = 'letter' | 'half' | 'a4';

/** Carta es el tamaño de Colombia, México y Venezuela; media carta para un volante; A4 por si la imprenta lo pide. */
export const PAPERS: Record<PaperSize, { width: number; height: number; page: string }> = {
    letter: { width: 215.9, height: 279.4, page: 'letter' },
    half: { width: 139.7, height: 215.9, page: '139.7mm 215.9mm' },
    a4: { width: 210, height: 297, page: 'A4' },
};

export const PAPER_ORDER: readonly PaperSize[] = ['letter', 'half', 'a4'];

export const TITLE_MAX = 60;
export const HINT_MAX = 120;
/** Un enlace más largo que esto no cabe legible debajo del QR (p. ej. un `wa.me` con el mensaje). */
export const URL_MAX = 60;

export interface PosterInput {
    title: string;
    hint: string;
    business: string;
    url: string;
    showUrl: boolean;
    paper: PaperSize;
    qrSrc: string;
    logoUrl?: string | null;
    color?: string | null;
}

export interface Poster extends Omit<PosterInput, 'url' | 'logoUrl' | 'color'> {
    /** El enlace como se lee en papel (sin `https://` ni la barra final), o null si no va. */
    url: string | null;
    logoUrl: string | null;
    color: string | null;
    /** Lado del QR en milímetros: grande, pero con aire para el texto. */
    qrMm: number;
}

/** Una línea limpia y recortada (sin saltos ni espacios de más). */
export function cleanLine(value: string, max: number): string {
    return value.replace(/\s+/g, ' ').trim().slice(0, max).trim();
}

/** El enlace como se lee en papel. */
export function displayUrl(url: string): string {
    return url.trim().replace(/^https?:\/\//i, '').replace(/\/$/, '');
}

/** ¿El enlace cabe legible debajo del QR? Si no, el cartel no lo ofrece. */
export function urlFits(url: string): boolean {
    const shown = displayUrl(url);
    return shown !== '' && shown.length <= URL_MAX;
}

/** Lado del QR: el 62 % del lado corto de la hoja, en milímetros enteros. */
export function qrSizeMm(paper: PaperSize): number {
    const { width, height } = PAPERS[paper];
    return Math.round(Math.min(width, height) * 0.62);
}

function hex(value: string | null | undefined): string | null {
    const v = (value ?? '').trim();
    return /^#[0-9a-f]{6}$/i.test(v) ? v.toUpperCase() : null;
}

function safeImage(value: string | null | undefined): string | null {
    const v = (value ?? '').trim();
    return /^https?:\/\//i.test(v) || v.startsWith('/') ? v : null;
}

/** El cartel listo para dibujar: textos recortados, el enlace solo si cabe y lo pidieron, color y logo validados. */
export function posterFrom(input: PosterInput, fallbackTitle: string): Poster {
    return {
        title: cleanLine(input.title, TITLE_MAX) || fallbackTitle,
        hint: cleanLine(input.hint, HINT_MAX),
        business: cleanLine(input.business, TITLE_MAX),
        url: input.showUrl && urlFits(input.url) ? displayUrl(input.url) : null,
        showUrl: input.showUrl,
        paper: input.paper,
        qrSrc: input.qrSrc,
        logoUrl: safeImage(input.logoUrl),
        color: hex(input.color),
        qrMm: qrSizeMm(input.paper),
    };
}

/** Estilos de la hoja: una sola página, centrada, sin márgenes del navegador. */
export function posterCss(poster: Poster): string {
    const paper = PAPERS[poster.paper];
    const accent = poster.color ?? '#0F172A';
    const big = poster.paper === 'half' ? 15 : 22;
    return [
        `@page { size: ${paper.page}; margin: 0; }`,
        '* { box-sizing: border-box; }',
        'html, body { margin: 0; padding: 0; background: #fff; color: #0F172A; }',
        "body { font-family: Inter, 'Helvetica Neue', Arial, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }",
        `.sheet { width: ${paper.width}mm; height: ${paper.height}mm; padding: 14mm 12mm; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 7mm; text-align: center; border-top: 5mm solid ${accent}; overflow: hidden; }`,
        '.logo { max-height: 18mm; max-width: 60mm; object-fit: contain; }',
        `.title { margin: 0; font-size: ${big}mm; line-height: 1.08; font-weight: 700; letter-spacing: -0.02em; max-width: 100%; overflow-wrap: anywhere; }`,
        `.hint { margin: 0; font-size: ${big * 0.3}mm; line-height: 1.35; color: #334155; max-width: 85%; }`,
        `.qr { width: ${poster.qrMm}mm; height: ${poster.qrMm}mm; }`,
        `.url { margin: 0; font-size: ${big * 0.24}mm; color: #334155; font-weight: 600; }`,
        `.business { margin: 0; font-size: ${big * 0.3}mm; font-weight: 600; color: ${accent}; }`,
    ].join('\n');
}

/**
 * Dibuja el cartel en un documento (el del iframe al imprimir; uno de jsdom en las pruebas). Devuelve las imágenes
 * para esperar a que carguen antes de imprimir.
 */
export function drawPoster(doc: Document, poster: Poster, labels: { qrAlt: string }): HTMLImageElement[] {
    const style = doc.createElement('style');
    style.textContent = posterCss(poster);
    doc.head.replaceChildren(style);
    doc.title = poster.title;

    const sheet = doc.createElement('main');
    sheet.className = 'sheet';
    const images: HTMLImageElement[] = [];
    const text = (tag: string, className: string, value: string) => {
        const el = doc.createElement(tag);
        el.className = className;
        el.textContent = value;
        sheet.append(el);
    };
    if (poster.logoUrl) {
        const logo = doc.createElement('img');
        logo.className = 'logo';
        logo.alt = '';
        logo.src = poster.logoUrl;
        sheet.append(logo);
        images.push(logo);
    }
    text('h1', 'title', poster.title);
    if (poster.hint !== '') {
        text('p', 'hint', poster.hint);
    }
    const qr = doc.createElement('img');
    qr.className = 'qr';
    qr.alt = labels.qrAlt;
    qr.src = poster.qrSrc;
    sheet.append(qr);
    images.push(qr);
    if (poster.url) {
        text('p', 'url', poster.url);
    }
    if (poster.business !== '') {
        text('p', 'business', poster.business);
    }
    doc.body.replaceChildren(sheet);
    return images;
}

/** Espera a que cada imagen cargue o falle, con un tope para no dejar a la persona esperando. */
export function imagesReady(images: HTMLImageElement[], timeoutMs = 5000): Promise<void> {
    const one = (img: HTMLImageElement) =>
        img.complete && img.naturalWidth > 0
            ? Promise.resolve()
            : new Promise<void>((resolve) => {
                  img.addEventListener('load', () => resolve(), { once: true });
                  img.addEventListener('error', () => resolve(), { once: true });
              });
    return Promise.race([Promise.all(images.map(one)).then(() => undefined), new Promise<void>((resolve) => setTimeout(resolve, timeoutMs))]);
}

/** Una ruta del panel como URL completa (el documento del iframe no tiene la base del panel en todos los navegadores). */
export function absoluteUrl(src: string, base: string = window.location.href): string {
    try {
        return new URL(src, base).href;
    } catch {
        return src;
    }
}

/**
 * Imprime el cartel: un iframe oculto con su propio documento, espera las imágenes, abre el diálogo de impresión del
 * navegador y quita el iframe al terminar (o al minuto, si el navegador no avisa).
 */
export async function printPoster(poster: Poster, labels: { qrAlt: string }): Promise<void> {
    const frame = document.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.tabIndex = -1;
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
    // Un documento propio (`srcdoc`) que no se reemplaza al cargar, como puede pasar con el `about:blank` inicial.
    const loaded = new Promise<void>((resolve) => {
        frame.addEventListener('load', () => resolve(), { once: true });
        setTimeout(resolve, 3000);
    });
    frame.srcdoc = '<!doctype html><html lang="es"><head><meta charset="utf-8"></head><body></body></html>';
    document.body.append(frame);
    await loaded;
    const win = frame.contentWindow;
    const doc = frame.contentDocument;
    if (!win || !doc) {
        frame.remove();
        throw new Error('poster_frame');
    }
    const images = drawPoster(doc, { ...poster, qrSrc: absoluteUrl(poster.qrSrc), logoUrl: poster.logoUrl ? absoluteUrl(poster.logoUrl) : null }, labels);
    await imagesReady(images);
    const cleanup = () => frame.remove();
    win.addEventListener('afterprint', cleanup, { once: true });
    setTimeout(cleanup, 60_000);
    win.focus();
    win.print();
}

/**
 * Un QR de ejemplo para la pantalla vacía (0.61.0): la forma de un QR (los tres cuadros de las esquinas y módulos al
 * azar, siempre los mismos), en SVG como `data:`. No lleva a ninguna parte: va marcado «Ejemplo».
 */
export function sampleQrSvg(size = 25): string {
    let seed = 20261216;
    const rand = () => {
        seed = (seed * 1103515245 + 12345) % 2147483648;
        return seed / 2147483648;
    };
    const finder = (x: number, y: number) => x < 7 && y < 7;
    const inFinder = (x: number, y: number) => finder(x, y) || finder(size - 1 - x, y) || finder(x, size - 1 - y);
    const finderOn = (x: number, y: number) => {
        const fx = x >= size - 7 ? size - 1 - x : x;
        const fy = y >= size - 7 ? size - 1 - y : y;
        const d = Math.max(Math.abs(fx - 3), Math.abs(fy - 3));
        return d !== 2;
    };
    let rects = '';
    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            const on = inFinder(x, y) ? finderOn(x, y) : !(x === 7 || y === 7 || x === size - 8 || y === size - 8) && rand() < 0.48;
            if (on) rects += `<rect x="${x + 2}" y="${y + 2}" width="1" height="1"/>`;
        }
    }
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${size + 4} ${size + 4}" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><g fill="#0f172a">${rects}</g></svg>`;
    return `data:image/svg+xml;utf8,${encodeURIComponent(svg)}`;
}
