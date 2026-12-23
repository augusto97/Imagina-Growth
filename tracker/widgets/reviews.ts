/*
 * Reseñas (igr-w-reviews.js, M15): lista con resumen, carrusel, galería de fotos y
 * la insignia de estrellas (las insignias de una página van en una sola petición).
 * Imágenes con carga diferida; los enlaces del hub solo si son http(s).
 *
 * «Reseñas que venden» (0.34.0, W10; plugin 0.1.12): «Lo que dicen los clientes» (el
 * resumen con IA que el hub ya escribió, `ai_summary`), los filtros «Con fotos» y por
 * estrellas en la lista (se vuelve a pedir la primera página con `with_media` o
 * `rating`) y «Escribir reseña» (`write_url`, el formulario del hub en otra pestaña).
 */
import { STARS_CSS, collapse, h, loc, register, safeUrl, shadow, stars, uid } from './lib/dom';
import type { Ctx } from './lib/types';

interface Media {
    url: string;
    type?: 'image' | 'video';
    thumb?: string | null;
}
interface Review {
    id: string;
    rating: number;
    title?: string | null;
    body?: string | null;
    author?: string | null;
    verified?: boolean;
    media?: Media[];
    created_at?: string;
    reply?: string | { body?: string } | null;
}
interface Page {
    summary?: { avg?: number; count?: number; distribution?: Record<string, number>; with_media?: number };
    reviews?: Review[];
    next_page?: number | null;
    ai_summary?: { text?: string; positives?: string[]; negatives?: string[]; count?: number } | null;
    write_url?: string | null;
}
interface Filter {
    rating: number | null;
    media: boolean;
}

const CSS =
    STARS_CSS +
    '.sum{display:flex;flex-wrap:wrap;gap:16px 32px;align-items:center;margin:0 0 16px}.big{font-size:32px;font-weight:700;line-height:1}' +
    '.ds{display:grid;gap:2px;font-size:13px}.dr{display:grid;grid-template-columns:32px 160px auto;gap:8px;align-items:center;padding:2px 6px;border:0;border-radius:6px;background:none;color:inherit;text-align:left}' +
    '.dr[aria-pressed=true],.fl [aria-pressed=true]{background:#f3f4f6;font-weight:600}.bar{height:8px;border-radius:4px;background:#e5e7eb;overflow:hidden}.bar i{display:block;height:100%;background:#b45309}' +
    '.ai{margin:0 0 16px;padding:14px;border-radius:12px;background:#f9fafb;border:1px solid #e5e7eb}.ai p{font-size:14px}.fl{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 8px}.fl button{padding:6px 12px;font-size:13px}.wr{margin:0 0 16px}' +
    '.rl{list-style:none;margin:0;padding:0}.rv{border-top:1px solid #e5e7eb;padding:14px 0}.rv h3{margin:6px 0 4px}.mt{font-size:13px;color:#4b5563}.vf{color:#047857;font-weight:600}' +
    '.md{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0}.md a,.md button{display:block;width:72px;height:72px;padding:0;border:0;border-radius:8px;overflow:hidden;background:#f3f4f6}.md img{width:100%;height:100%;object-fit:cover}' +
    '.vd{display:flex;align-items:center;justify-content:center;width:100%;height:100%;color:#111827;font-size:13px;text-decoration:none}' +
    '.rp{margin:8px 0 0;padding:8px 12px;border-left:3px solid #9ca3af;background:#f9fafb;font-size:14px}' +
    '.cr{display:flex;gap:12px;overflow-x:auto;scroll-snap-type:x mandatory;list-style:none;margin:0;padding:0 0 8px}.cr>li{flex:0 0 min(300px,85%);scroll-snap-align:start;border:1px solid #e5e7eb;border-radius:12px;padding:14px}' +
    '.nv{display:flex;gap:8px;justify-content:flex-end;margin-top:8px}.gl{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:8px;list-style:none;margin:0;padding:0}' +
    '.gl button{display:block;width:100%;aspect-ratio:1;padding:0;border:0;border-radius:8px;overflow:hidden;background:#f3f4f6}.gl img{width:100%;height:100%;object-fit:cover}' +
    '.lb{position:fixed;inset:0;z-index:2147483000;background:rgba(0,0,0,.8);display:flex;align-items:center;justify-content:center;padding:16px}' +
    '.lb>div{background:#fff;border-radius:12px;max-width:640px;width:100%;max-height:90vh;overflow:auto;padding:16px;position:relative}.lb img,.lb video{width:100%;height:auto;border-radius:8px}' +
    '.x{position:absolute;top:6px;right:6px;background:transparent;border:0;color:#111827;font-size:24px;padding:4px 10px}.bd{display:inline-flex;gap:6px;align-items:center;font-size:14px}';

function date(iso?: string): string {
    const d = iso ? new Date(iso) : null;
    return d && !isNaN(d.getTime()) ? d.toLocaleDateString(loc(), { day: 'numeric', month: 'short', year: 'numeric' }) : '';
}

function replyText(r: Review['reply']): string {
    return typeof r === 'string' ? r : r && typeof r === 'object' ? String(r.body ?? '') : '';
}

function mediaThumbs(r: Review, open?: (m: Media) => void): HTMLElement | null {
    const ms = (r.media ?? []).filter((m) => safeUrl(m.url)).slice(0, 6);
    if (!ms.length) return null;
    return h(
        'div',
        { class: 'md' },
        ...ms.map((m, i) => {
            const thumb = safeUrl(m.thumb) ?? (m.type === 'video' ? null : safeUrl(m.url));
            const inner = thumb ? h('img', { src: thumb, alt: (m.type === 'video' ? 'Video ' : 'Foto ') + (i + 1) + ' de la reseña', loading: 'lazy', decoding: 'async', width: 72, height: 72 }) : h('span', { class: 'vd' }, '▶ Video');
            if (open) {
                const b = h('button', { type: 'button', 'aria-label': 'Ver ' + (m.type === 'video' ? 'video' : 'foto') + ' ' + (i + 1) }, inner);
                b.addEventListener('click', () => open(m));
                return b;
            }
            return h('a', { href: safeUrl(m.url), target: '_blank', rel: 'noopener' }, inner);
        }),
    );
}

export function reviewItem(r: Review, tag: 'li' | 'div' = 'li', open?: (m: Media) => void): HTMLElement {
    const reply = replyText(r.reply);
    return h(
        tag,
        { class: 'rv' },
        stars(Number(r.rating) || 0),
        r.title ? h('h3', null, r.title) : null,
        h('p', { class: 'mt' }, (r.author || 'Cliente') + (r.created_at ? ' · ' + date(r.created_at) : ''), r.verified ? h('span', { class: 'vf' }, ' · ✓ Compra verificada') : null),
        r.body ? h('p', null, r.body) : null,
        mediaThumbs(r, open),
        reply ? h('p', { class: 'rp' }, h('strong', null, 'Respuesta de la tienda: '), reply) : null,
    );
}

function lightbox(root: ShadowRoot, m: Media, r?: Review): void {
    const prev = root.activeElement as HTMLElement | null;
    const close = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
    const url = safeUrl(m.url) ?? '';
    const media = m.type === 'video' ? h('video', { src: url, controls: true, preload: 'metadata', playsinline: true }) : h('img', { src: url, alt: 'Foto de la reseña' });
    // El cursor no sale del visor: al pasar del final vuelve a la X, y antes de la X va al video, con sus controles (0.84.0).
    const edge = (to: HTMLElement): HTMLElement => {
        const s = h('span', { tabindex: '0' });
        s.addEventListener('focus', () => to.focus());
        return s;
    };
    const box = h('div', { role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Reseña con foto', tabindex: '-1' }, edge(m.type === 'video' ? media : close), close, media, r ? reviewItem(r, 'div') : null, edge(close));
    const lb = h('div', { class: 'lb' }, box);
    const done = (): void => {
        lb.remove();
        prev?.focus();
    };
    close.addEventListener('click', done);
    lb.addEventListener('click', (e) => e.target === lb && done());
    lb.addEventListener('keydown', (e) => e.key === 'Escape' && done());
    root.append(lb);
    close.focus();
}

function summary(s: NonNullable<Page['summary']>, f?: Filter, pick?: (n: number) => void): HTMLElement {
    const count = Number(s.count) || 0;
    const dist = s.distribution ?? {};
    const rows: Node[] = [];
    for (let n = 5; n >= 1; n--) {
        const c = Number(dist[String(n)]) || 0;
        const cells = [h('span', null, n + ' ★'), h('span', { class: 'bar', 'aria-hidden': 'true' }, h('i', { style: 'width:' + (count ? Math.round((c / count) * 100) : 0) + '%' })), h('span', null, String(c))];
        if (pick && c) {
            const b = h('button', { type: 'button', class: 'dr', 'data-r': n, 'aria-pressed': f?.rating === n ? 'true' : 'false', 'aria-label': 'Ver solo las de ' + n + ' estrellas (' + c + ')' }, ...cells);
            b.addEventListener('click', () => pick(n));
            rows.push(b);
        } else rows.push(h('div', { class: 'dr' }, ...cells));
    }
    return h('div', { class: 'sum' }, h('div', null, h('p', { class: 'big' }, (Number(s.avg) || 0).toFixed(1).replace('.', ',')), stars(Number(s.avg) || 0, count)), h('div', { class: 'ds', role: 'group', 'aria-label': 'Reseñas por estrellas' }, ...rows));
}

/** «Lo que dicen los clientes»: solo lo que el hub ya escribió con IA desde las reseñas publicadas. */
function aiSummary(a: Page['ai_summary']): HTMLElement | null {
    const text = a && typeof a.text === 'string' ? a.text : '';
    if (!a || !text) return null;
    const pts = (l: unknown, label: string): HTMLElement | null => {
        const v = Array.isArray(l) ? l.filter((t): t is string => typeof t === 'string' && t !== '').slice(0, 3) : [];
        return v.length ? h('p', null, h('strong', null, label), v.join(' · ')) : null;
    };
    return h('div', { class: 'ai' }, h('h3', null, 'Lo que dicen los clientes'), h('p', null, text), pts(a.positives, 'Lo que más gusta: '), pts(a.negatives, 'A tener en cuenta: '), h('p', { class: 'mt' }, 'Resumen hecho con IA a partir de ' + (Number(a.count) || 0) + ' reseñas'));
}

/** «Escribir reseña»: el formulario del hub con la marca de la tienda, en otra pestaña. */
function writeLink(url: unknown): HTMLElement | null {
    const href = safeUrl(url);
    return href ? h('p', { class: 'wr' }, h('a', { href, target: '_blank', rel: 'noopener' }, 'Escribir reseña')) : null;
}

/** Insignias: todas las de la página en una petición. */
const pending: { id: string; host: HTMLElement }[] = [];
let timer: ReturnType<typeof setTimeout> | 0 = 0;
function badge(host: HTMLElement, x: Ctx, pid: string | null): void {
    const paint = (avg: number, count: number): void => {
        if (!count) return collapse(host);
        shadow(host, CSS).append(h('span', { class: 'bd' }, stars(avg, count)));
    };
    if (!pid) {
        void x.get<Page>('reviews', { page: 1, per_page: 1 }).then((r) => paint(Number(r.data.summary?.avg) || 0, Number(r.data.summary?.count) || 0));
        return;
    }
    pending.push({ id: pid, host });
    if (timer) return;
    timer = setTimeout(() => {
        const batch = pending.splice(0, pending.length);
        timer = 0;
        const ids = Array.from(new Set(batch.map((b) => b.id))).slice(0, 100);
        void x.get<Record<string, { avg?: number; count?: number }>>('reviews/badges', { product_ids: ids.join(',') }).then((r) => {
            for (const b of batch) {
                const v = r.status === 200 ? r.data[b.id] : undefined;
                if (v) {
                    shadow(b.host, CSS).append(h('span', { class: 'bd' }, stars(Number(v.avg) || 0, Number(v.count) || 0)));
                    if (!Number(v.count)) collapse(b.host);
                } else collapse(b.host);
            }
        });
    }, 0);
}

export function reviews(host: HTMLElement | null, x: Ctx, ctx: Record<string, unknown>): void {
    if (!host) return;
    const pid = ctx['productId'] != null && ctx['productId'] !== '' ? String(ctx['productId']) : null;
    const layout = ['carousel', 'gallery', 'list', 'badge'].indexOf(String(ctx['layout'])) >= 0 ? String(ctx['layout']) : 'list';
    if (layout === 'badge') return badge(host, x, pid);
    const per = layout === 'gallery' ? 12 : layout === 'carousel' ? 10 : Math.min(20, Math.max(1, Number(ctx['perPage']) || 5));
    const f: Filter = { rating: null, media: false };
    const q = (page: number): Record<string, unknown> => ({
        product_id: pid ?? undefined,
        page,
        per_page: per,
        with_media: layout === 'gallery' || f.media ? 1 : 0,
        rating: f.rating ?? undefined,
        sort: ctx['sort'] === 'rating' ? 'rating' : 'recent',
    });
    void x.get<Page>('reviews', q(1)).then((r) => {
        // Sin respuesta del hub no se sabe si tiene reseñas: el espacio se recoge (0.84.0).
        if (r.status !== 200) return collapse(host);
        const list = Array.isArray(r.data.reviews) ? r.data.reviews : [];
        const root = shadow(host, CSS);
        const id = uid('v');
        const sec = h('section', { 'aria-labelledby': id }, h('h2', { id }, ctx['title'] ? String(ctx['title']) : layout === 'gallery' ? 'Fotos de nuestros clientes' : 'Opiniones de clientes'));
        const write = layout === 'gallery' ? null : writeLink(r.data.write_url);
        if (!list.length) {
            if (layout !== 'list') return collapse(host);
            sec.append(h('p', null, pid ? 'Este producto aún no tiene reseñas.' : 'Aún no hay reseñas.'));
            if (write) sec.append(write);
            root.append(sec);
            return;
        }
        if (layout === 'gallery') {
            const items: HTMLElement[] = [];
            for (const rv of list) {
                for (const m of rv.media ?? []) {
                    const thumb = safeUrl(m.thumb) ?? (m.type !== 'video' ? safeUrl(m.url) : null);
                    if (!safeUrl(m.url) || !thumb) continue;
                    const b = h('button', { type: 'button', 'aria-label': 'Ver la reseña de ' + (rv.author || 'un cliente') }, h('img', { src: thumb, alt: '', loading: 'lazy', decoding: 'async' }));
                    b.addEventListener('click', () => lightbox(root, m, rv));
                    items.push(h('li', null, b));
                }
            }
            if (!items.length) return collapse(host);
            sec.append(h('ul', { class: 'gl' }, ...items.slice(0, 24)));
        } else if (layout === 'carousel') {
            const track = h('ul', { class: 'cr', tabindex: '0', 'aria-label': 'Reseñas' }, ...list.map((rv) => reviewItem(rv)));
            const move = (dir: number): void => track.scrollBy({ left: dir * (track.clientWidth * 0.8), behavior: 'smooth' });
            const prev = h('button', { type: 'button', class: 's', 'aria-label': 'Reseñas anteriores' }, '‹');
            const next = h('button', { type: 'button', class: 's', 'aria-label': 'Más reseñas' }, '›');
            prev.addEventListener('click', () => move(-1));
            next.addEventListener('click', () => move(1));
            sec.setAttribute('aria-roledescription', 'carrusel');
            if (r.data.summary) sec.append(summary(r.data.summary));
            sec.append(...[aiSummary(r.data.ai_summary), write, track, h('div', { class: 'nv' }, prev, next)].filter((n): n is HTMLElement => !!n));
        } else {
            const s0 = r.data.summary;
            const top = h('div');
            const ul = h('ul', { class: 'rl', 'aria-live': 'polite' });
            const foot = h('div');
            const open = (rv: Review) => (m: Media) => lightbox(root, m, rv);
            /** Pinta la lista (y «Ver más») de una página; al filtrar se vuelve a pedir la primera. */
            const fill = (p: Page, clear: boolean): void => {
                if (clear) ul.replaceChildren();
                const rs = Array.isArray(p.reviews) ? p.reviews : [];
                for (const rv of rs) ul.append(reviewItem(rv, 'li', open(rv)));
                if (clear && !rs.length) ul.append(h('li', { class: 'rv' }, 'No hay reseñas con este filtro.'));
                let next = p.next_page ?? null;
                foot.replaceChildren();
                if (!next) return;
                const more = h('button', { type: 'button', class: 's' }, 'Ver más reseñas');
                more.addEventListener('click', () => {
                    if (!next) return;
                    more.disabled = true;
                    void x.get<Page>('reviews', q(next)).then((pg) => {
                        more.disabled = false;
                        for (const rv of pg.data.reviews ?? []) ul.append(reviewItem(rv, 'li', open(rv)));
                        next = pg.status === 200 ? pg.data.next_page ?? null : null;
                        if (!next) more.remove();
                    });
                });
                foot.append(more);
            };
            const chip = (label: string, key: string, act: () => void): HTMLElement => {
                const b = h('button', { type: 'button', class: 's', 'data-r': key, 'aria-pressed': key === '0' ? 'true' : 'false' }, label);
                b.addEventListener('click', act);
                return b;
            };
            const media = Number(s0?.with_media) || 0;
            /** Marca el filtro activo sin volver a pintar (así el foco se queda en el botón). */
            const sync = (): void =>
                top.querySelectorAll('[data-r]').forEach((b) => {
                    const k = b.getAttribute('data-r');
                    b.setAttribute('aria-pressed', String(k === 'm' ? f.media : k === '0' ? !f.rating && !f.media : Number(k) === f.rating));
                });
            const apply = (rating: number | null, withMedia: boolean): void => {
                f.rating = rating;
                f.media = withMedia;
                sync();
                void x.get<Page>('reviews', q(1)).then((p) => fill(p.status === 200 ? p.data : {}, true));
            };
            const fl = h('div', { class: 'fl', role: 'group', 'aria-label': 'Filtrar reseñas' }, chip('Todas', '0', () => apply(null, false)), media ? chip('Con fotos (' + media + ')', 'm', () => apply(f.rating, !f.media)) : null);
            top.append(...[s0 ? summary(s0, f, (n) => apply(f.rating === n ? null : n, f.media)) : null, aiSummary(r.data.ai_summary), write, fl].filter((n): n is HTMLElement => !!n));
            fill(r.data, false);
            sec.append(top, ul, foot);
        }
        root.append(sec);
    });
}

register({ reviews: (host, _w, x, ctx) => reviews(host, x, ctx) });
