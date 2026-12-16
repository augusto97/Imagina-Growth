import type { Banner, BannerAudience, BannerInput, BannerStats, BannerStyle } from './api';
import { renderBannerText, usesPrivateVariables } from './api';

/*
 * Banners personalizados (M16), rediseño de la 0.61.0: los puntos de partida de la galería, el formulario del editor y
 * lo que se ve en la vista previa (con o sin sesión). Lógica pura con pruebas en `banners.test.tsx`.
 */

/** El formulario del editor: todo lo que se guarda, con los opcionales ya resueltos. */
export interface BannerForm {
    name: string;
    placement: Banner['placement'];
    audience: BannerAudience;
    segment_id: string | null;
    min_points: number | null;
    text: string;
    text_public: string;
    cta: string;
    url: string;
    style: BannerStyle;
    priority: number;
    status: Banner['status'];
    site_id: string | null;
}

/** Un punto de partida de la galería: a quién, dónde y con qué estilo. Los textos van en `onsiteCommerce.banners.starters.<key>`. */
export interface BannerStarter {
    key: 'points_top' | 'pending_cart' | 'win_back' | 'account_rewards';
    audience: BannerAudience;
    placement: Banner['placement'];
    style: BannerStyle;
    min_points: number | null;
    /** El texto sin sesión: los que saludan por el nombre no se muestran sin sesión. */
    public: boolean;
    /** A dónde lleva el botón dentro del sitio, o null si el hub pone el enlace (el del carrito lo restaura). */
    path: string | null;
}

export const BANNER_STARTERS: readonly BannerStarter[] = [
    { key: 'points_top', audience: 'points', placement: 'top', style: 'brand', min_points: 100, public: true, path: '/mi-cuenta/recompensas/' },
    { key: 'pending_cart', audience: 'pending_cart', placement: 'top', style: 'warning', min_points: null, public: true, path: null },
    { key: 'win_back', audience: 'at_risk', placement: 'top', style: 'info', min_points: null, public: false, path: '/' },
    { key: 'account_rewards', audience: 'points', placement: 'account', style: 'success', min_points: null, public: false, path: '/mi-cuenta/recompensas/' },
];

/** Los textos de un punto de partida, ya traducidos. */
export interface StarterTexts {
    name: string;
    text: string;
    textPublic: string;
    cta: string;
}

/** La dirección de una página del sitio: la del sitio sin la barra final más la ruta. Vacía sin sitio. */
export function siteLink(siteUrl: string | null | undefined, path: string): string {
    const base = (siteUrl ?? '').trim().replace(/\/+$/, '');
    return /^https?:\/\//i.test(base) ? base + path : '';
}

/** El formulario vacío o el de un banner que ya existe. */
export function formFrom(banner: Banner | null): BannerForm {
    return {
        name: banner?.name ?? '',
        placement: banner?.placement ?? 'top',
        audience: banner?.audience ?? 'points',
        segment_id: banner?.segment?.id ?? null,
        min_points: banner?.min_points ?? null,
        text: banner?.text ?? '',
        text_public: banner?.text_public ?? '',
        cta: banner?.cta ?? '',
        url: banner?.url ?? '',
        style: banner?.style ?? 'brand',
        priority: banner?.priority ?? 100,
        status: banner?.status ?? 'active',
        site_id: banner?.site_id ?? null,
    };
}

/**
 * El formulario de un punto de partida: nace activo, con los textos de la galería (sin texto público si saluda por el
 * nombre) y el enlace del botón en el sitio, si lo hay (sin enlace, la tienda no muestra el botón).
 */
export function formFromStarter(starter: BannerStarter, texts: StarterTexts, siteUrl: string | null): BannerForm {
    return {
        ...formFrom(null),
        name: texts.name,
        placement: starter.placement,
        audience: starter.audience,
        min_points: starter.min_points,
        text: texts.text,
        text_public: starter.public ? texts.textPublic : '',
        cta: texts.cta,
        url: starter.path ? siteLink(siteUrl, starter.path) : '',
        style: starter.style,
    };
}

/** Lo que se manda a guardar: los campos que no aplican a la audiencia van vacíos y los opcionales vacíos como null. */
export function bannerInput(form: BannerForm): BannerInput {
    return {
        ...form,
        name: form.name.trim(),
        text: form.text.trim(),
        segment_id: form.audience === 'segment' ? form.segment_id : null,
        min_points: form.audience === 'points' ? form.min_points : null,
        text_public: form.text_public.trim() || null,
        cta: form.cta.trim() || null,
        url: form.url.trim() || null,
    };
}

/** Lo que falta para poder guardar (en orden): nombre, texto, segmento elegido o un texto público con datos privados. */
export type BannerProblem = 'name' | 'text' | 'segment' | 'public_leak';

export function bannerProblems(form: BannerForm): BannerProblem[] {
    const out: BannerProblem[] = [];
    if (form.name.trim() === '') out.push('name');
    if (form.text.trim() === '') out.push('text');
    if (form.audience === 'segment' && !form.segment_id) out.push('segment');
    if (usesPrivateVariables(form.text_public)) out.push('public_leak');
    return out;
}

/** Con sesión o sin sesión: lo que ve una persona que la tienda reconoce o una que no. */
export type BannerSession = 'session' | 'public';

/**
 * El texto que se pinta en la vista previa con datos de ejemplo, o null si con esa sesión el banner no se muestra
 * (sin sesión y sin texto público). Sin sesión, el hub no llena el nombre ni los puntos.
 */
export function sceneText(form: Pick<BannerForm, 'text' | 'text_public'>, session: BannerSession, sample: { nombre: string; puntos: string; carrito_items: string }): string | null {
    if (session === 'public') {
        if (form.text_public.trim() === '') return null;
        return renderBannerText(form.text_public, { carrito_items: sample.carrito_items }) || null;
    }
    if (form.text.trim() === '') return null;
    return renderBannerText(form.text, sample) || null;
}

/**
 * El botón como lo pinta la tienda: solo con enlace (el propio o, en el de carrito pendiente, el que lo restaura) y, sin
 * texto, con `fallback` («Ver más»). null si la tienda no lo muestra.
 */
export function sceneCta(form: Pick<BannerForm, 'cta' | 'url' | 'audience'>, fallback: string): string | null {
    if (form.url.trim() === '' && form.audience !== 'pending_cart') return null;
    return form.cta.trim() || fallback;
}

/** Hay texto del botón pero la tienda no lo va a mostrar porque no tiene a dónde llevar. */
export function ctaWithoutLink(form: Pick<BannerForm, 'cta' | 'url' | 'audience'>): boolean {
    return form.cta.trim() !== '' && sceneCta(form, '') === null;
}

/** Las cifras de un banner en el periodo (vistas, clics y tasa), o null si el hub no lo midió. */
export function bannerFigures(stats: BannerStats | undefined, id: string): { views: number; clicks: number; ctr: number | null; revenue: number } | null {
    const row = stats?.banners.find((b) => b.id === id);
    if (!row) return null;
    return { views: row.views, clicks: row.clicks, ctr: row.ctr, revenue: Number(row.revenue) };
}

/** Lo que se ve en la lista: primero los activos, después los en pausa; dentro, por prioridad (menor gana) y nombre. */
export function sortBanners(banners: readonly Banner[]): Banner[] {
    return [...banners].sort((a, b) => Number(b.status === 'active') - Number(a.status === 'active') || a.priority - b.priority || a.name.localeCompare(b.name, 'es'));
}

/** Mete `{{variable}}` donde está el cursor (o al final), con un espacio antes si hace falta. Devuelve el texto y el cursor. */
export function insertVariable(text: string, variable: string, start: number | null, end: number | null): { text: string; caret: number } {
    const tag = `{{${variable}}}`;
    const from = start ?? text.length;
    const before = text.slice(0, from);
    const after = text.slice(end ?? from);
    const pad = before !== '' && !/\s$/.test(before) ? ' ' : '';
    return { text: `${before}${pad}${tag}${after}`, caret: before.length + pad.length + tag.length };
}
