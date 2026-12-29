import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Comercio en el sitio (M16): recomendaciones, «avísame» y banners. Rutas en hub/routes/api/recommendations.php. */

export const RECO_KINDS = ['para_ti', 'bought_together', 'recently_viewed', 'best_sellers_category', 'trending', 'complete_cart'] as const;
export type RecoKind = (typeof RECO_KINDS)[number];
export type RecoNeeds = 'product' | 'category' | 'cart' | 'contact' | null;

export interface RecoProduct {
    id: string;
    name: string;
    price: string;
    /** Se muestra con «+ IVA» al final (0.98.0). */
    plus_tax?: boolean;
    regular_price: string | null;
    sale_price: string | null;
    currency: string;
    image: string | null;
    url: string | null;
    rating_avg: number | null;
    rating_count: number;
    /** Simple y con stock: «Agregar al carrito» desde la tarjeta (0.34.0, W8). */
    quick_add?: boolean;
}

export interface RecoOverview {
    sites: { id: string; name: string; url: string }[];
    site_id: string | null;
    settings: { enabled: boolean; kinds: Record<RecoKind, boolean>; auto: { product: boolean; cart: boolean } };
    /** Los sitios con un plugin anterior al que pinta las recomendaciones solas (`PluginRelease::STORE_WIDGETS_V3`). */
    plugin: { version: string; old_sites: { id: string; name: string; plugin_version: string | null }[] };
    kinds: { kind: RecoKind; enabled: boolean; personal: boolean; needs: RecoNeeds; shortcode: string }[];
    stats: {
        products: number;
        in_stock: number;
        with_sales_90d: number;
        trending: number;
        rules: number;
        products_with_rules: number;
        stats_computed_at: string | null;
        rules_computed_at: string | null;
    } | null;
    config: { min_pair_orders: number; window_days: number; best_sellers_days: number };
}

export interface RecoPreview {
    kind: RecoKind;
    products: RecoProduct[];
    fallback: boolean;
}

export interface PreviewParams {
    kind: RecoKind;
    site_id?: string | null;
    product_id?: string;
    category_id?: string;
    contact_id?: string;
    cart?: string;
}

export interface AssociationRow {
    product: { id: string; name: string | null; image: string | null };
    related: { id: string; name: string | null; image: string | null; in_stock: boolean };
    pair_orders: number;
    support: number;
    confidence: number;
    lift: number;
}

export interface CatalogProduct {
    id: string;
    name: string;
    image: string | null;
    price: string;
    in_stock: boolean;
    sold_90d: number;
    category_ids: string[];
}

export type WatchKind = 'back_in_stock' | 'price_drop';
export type WatchStatus = 'active' | 'notified' | 'cancelled';
export type MessageChannel = 'whatsapp' | 'email' | 'sms';
/** Los canales de «Avísame»: los de plantilla y, desde la 0.57.0, el navegador (`push`), que lleva su propio texto. */
export type WatchChannel = MessageChannel | 'push';

/** El texto del aviso del navegador de un tipo de «Avísame» (`templates.{kind}.push`, 0.57.0). */
export interface WatchPushText {
    title: string;
    body: string;
}

export interface WatchSettings {
    enabled: boolean;
    channels: WatchChannel[];
    templates: Record<WatchKind, Record<MessageChannel, string | null> & { push?: WatchPushText | null }>;
    library: Record<WatchKind, Partial<Record<MessageChannel, string>>>;
    available_templates: { id: string; name: string; channel: MessageChannel; category: string; library_key: string | null }[];
    /** Si los avisos del navegador están encendidos y la tienda los puede usar (0.57.0). */
    push_available?: boolean;
}

export interface WatchSummary {
    days: number;
    currency: string;
    totals: {
        active: number;
        active_back_in_stock: number;
        active_price_drop: number;
        notified: number;
        notified_in_range: number;
        cancelled: number;
        orders_after: number;
        revenue_after: string;
        buyers_after: number;
        conversion_rate: number | null;
    };
    weekly: { week: string; created: number; notified: number }[];
    top_products: { id: string; name: string | null; image: string | null; in_stock: boolean; price: string | null; back_in_stock: number; price_drop: number }[];
    sale_window_days: number;
    settings: WatchSettings;
    /** El contrato de la 0.57.0 admite `push_available` junto a los ajustes o dentro de ellos. */
    push_available?: boolean;
}

export interface WatchRow {
    id: string;
    kind: WatchKind;
    status: WatchStatus;
    channel: WatchChannel;
    product: { id: string; name: string | null; image: string | null; in_stock: boolean };
    contact: { id: string; name: string | null } | null;
    threshold: string | null;
    notified_price: string | null;
    created_at: string | null;
    notified_at: string | null;
    next_attempt_at: string | null;
    last_reason: string | null;
}

export interface Paged<T> {
    data: T[];
    page: number;
    per_page: number;
    total: number;
}

export type BannerAudience = 'segment' | 'points' | 'pending_cart' | 'at_risk';
export type BannerStyle = 'brand' | 'info' | 'success' | 'warning';

export interface Banner {
    id: string;
    name: string;
    placement: 'top' | 'account';
    audience: BannerAudience;
    segment: { id: string; name: string | null } | null;
    min_points: number | null;
    text: string;
    text_public: string | null;
    cta: string | null;
    url: string | null;
    style: BannerStyle;
    priority: number;
    status: 'active' | 'paused';
    site_id: string | null;
    starts_at: string | null;
    ends_at: string | null;
    live: boolean;
}

/** El color de la marca del negocio y su texto legible (`StoreTheme`); null si el negocio no tiene color. */
export interface StoreColor {
    accent: string;
    accent_text: string;
}

export interface BannersResponse {
    data: Banner[];
    segments: { id: string; name: string; members: number }[];
    sites: { id: string; name: string; url: string }[];
    variables: { private: string[]; public: string[] };
    store_color?: StoreColor | null;
}

/** El color «marca» de la tienda cuando no hay color de marca ni tema (el de `BASE` en `tracker/widgets/lib/dom.ts`). */
export const SITE_DEFAULT_ACCENT = '#1D4ED8';

/** Los colores sólidos de cada estilo, los mismos que pinta la tienda (`.bn.*` de `tracker/widgets/commerce.ts`). */
const BANNER_SOLID: Record<Exclude<BannerStyle, 'brand'>, string> = { info: '#1E40AF', success: '#047857', warning: '#B45309' };

/** Fondo y texto del banner como se ve en la web (W2): «marca» con el color de la tienda, los demás sólidos con blanco. */
export function bannerColors(style: BannerStyle, store: StoreColor | null | undefined): { background: string; color: string } {
    if (style === 'brand') return store ? { background: store.accent, color: store.accent_text } : { background: SITE_DEFAULT_ACCENT, color: '#FFFFFF' };
    return { background: BANNER_SOLID[style], color: '#FFFFFF' };
}

export interface BannerInput {
    name?: string;
    placement?: Banner['placement'];
    audience?: BannerAudience;
    segment_id?: string | null;
    min_points?: number | null;
    text?: string;
    text_public?: string | null;
    cta?: string | null;
    url?: string | null;
    style?: BannerStyle;
    priority?: number;
    status?: Banner['status'];
    site_id?: string | null;
}

/** Lo que vendieron las recomendaciones y los banners (0.30.0, W5): vistas reales, clics, agregados y ventas atribuidas. */
export const STATS_RANGES = [7, 30, 90] as const;
export type StatsRange = (typeof STATS_RANGES)[number];

export interface OnsiteStatsRow {
    views: number;
    clicks: number;
    added: number;
    orders: number;
    revenue: string;
    /** Clics ÷ vistas en %, o null sin vistas. */
    ctr: number | null;
}

export interface OnsiteStatsBase {
    currency: string;
    days: StatsRange;
    /** Días de la ventana de atribución por clic (la misma de los mensajes). */
    window_days: number;
    totals: OnsiteStatsRow;
    daily: { date: string; views: number; clicks: number; orders: number; revenue: string }[];
    /** Sitios con un plugin anterior al que mide (no envían vistas ni clics). */
    plugin: { version: string; old_sites: { id: string; name: string; plugin_version: string | null }[] };
}

export interface RecoStats extends OnsiteStatsBase {
    kinds: (OnsiteStatsRow & { kind: RecoKind })[];
}

export interface BannerStats extends OnsiteStatsBase {
    banners: (OnsiteStatsRow & { id: string; name: string; placement: Banner['placement']; status: Banner['status'] })[];
}

/** ¿Hay algo que mostrar en la gráfica y la tabla? */
export function hasActivity(t: OnsiteStatsRow): boolean {
    return t.views + t.clicks + t.added + t.orders > 0;
}

const base = (ws: string) => `${wsPath(ws)}/onsite-commerce`;

function qs(params: Record<string, string | number | null | undefined>): string {
    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (value !== null && value !== undefined && value !== '') {
            search.set(key, String(value));
        }
    }
    const s = search.toString();
    return s === '' ? '' : `?${s}`;
}

export const recoKeys = {
    overview: (ws: string, site: string | null) => ['ws', ws, 'onsite-commerce', 'overview', site] as const,
    preview: (ws: string, p: PreviewParams) => ['ws', ws, 'onsite-commerce', 'preview', p] as const,
    rules: (ws: string, site: string | null, product: string, page: number) => ['ws', ws, 'onsite-commerce', 'rules', site, product, page] as const,
    products: (ws: string, site: string | null, q: string) => ['ws', ws, 'onsite-commerce', 'products', site, q] as const,
    watchSummary: (ws: string, days: number) => ['ws', ws, 'onsite-commerce', 'watches', 'summary', days] as const,
    watches: (ws: string, f: WatchFilters) => ['ws', ws, 'onsite-commerce', 'watches', 'list', f] as const,
    banners: (ws: string) => ['ws', ws, 'onsite-commerce', 'banners'] as const,
    recoStats: (ws: string, days: number) => ['ws', ws, 'onsite-commerce', 'stats', 'recommendations', days] as const,
    bannerStats: (ws: string, days: number) => ['ws', ws, 'onsite-commerce', 'stats', 'banners', days] as const,
};

export function useRecoStats(ws: string, days: StatsRange, enabled = true) {
    return useQuery({
        queryKey: recoKeys.recoStats(ws, days),
        queryFn: ({ signal }) => api.get<RecoStats>(`${base(ws)}/recommendations/stats${qs({ days })}`, signal),
        enabled,
        placeholderData: keepPreviousData,
    });
}

export function useBannerStats(ws: string, days: StatsRange, enabled = true) {
    return useQuery({
        queryKey: recoKeys.bannerStats(ws, days),
        queryFn: ({ signal }) => api.get<BannerStats>(`${base(ws)}/banners/stats${qs({ days })}`, signal),
        enabled,
        placeholderData: keepPreviousData,
    });
}

export function useRecoOverview(ws: string, site: string | null) {
    return useQuery({ queryKey: recoKeys.overview(ws, site), queryFn: ({ signal }) => api.get<RecoOverview>(`${base(ws)}/recommendations${qs({ site_id: site })}`, signal) });
}

export function useRecoPreview(ws: string, params: PreviewParams, enabled: boolean) {
    return useQuery({
        queryKey: recoKeys.preview(ws, params),
        queryFn: ({ signal }) => api.get<RecoPreview>(`${base(ws)}/recommendations/preview${qs({ ...params })}`, signal),
        enabled,
        placeholderData: keepPreviousData,
        retry: false,
    });
}

export function useAssociations(ws: string, site: string | null, product: string, page: number) {
    return useQuery({
        queryKey: recoKeys.rules(ws, site, product, page),
        queryFn: ({ signal }) => api.get<Paged<AssociationRow>>(`${base(ws)}/recommendations/associations${qs({ site_id: site, product_id: product, page })}`, signal),
        placeholderData: keepPreviousData,
    });
}

export function useCatalogSearch(ws: string, site: string | null, q: string) {
    return useQuery({
        queryKey: recoKeys.products(ws, site, q),
        queryFn: ({ signal }) => api.get<{ data: CatalogProduct[] }>(`${base(ws)}/products${qs({ site_id: site, q })}`, signal),
        placeholderData: keepPreviousData,
    });
}

export function useSaveRecoSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: { enabled?: boolean; kinds?: Partial<Record<RecoKind, boolean>>; auto?: Partial<RecoOverview['settings']['auto']> }) => api.patch<{ settings: RecoOverview['settings'] }>(`${base(ws)}/recommendations/settings`, input),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['ws', ws, 'onsite-commerce', 'overview'] }),
    });
}

export function useRebuildReco(ws: string) {
    return useMutation({ mutationFn: () => api.post<{ queued: boolean }>(`${base(ws)}/recommendations/rebuild`, {}) });
}

export interface WatchFilters {
    status: WatchStatus | '';
    kind: WatchKind | '';
    page: number;
}

export function useWatchSummary(ws: string, days: number) {
    return useQuery({ queryKey: recoKeys.watchSummary(ws, days), queryFn: ({ signal }) => api.get<WatchSummary>(`${base(ws)}/watches/summary${qs({ days })}`, signal) });
}

export function useWatches(ws: string, filters: WatchFilters) {
    return useQuery({
        queryKey: recoKeys.watches(ws, filters),
        queryFn: ({ signal }) => api.get<Paged<WatchRow>>(`${base(ws)}/watches${qs({ ...filters })}`, signal),
        placeholderData: keepPreviousData,
    });
}

export interface WatchSettingsInput {
    enabled?: boolean;
    channels?: WatchChannel[];
    templates?: Partial<Record<WatchKind, Partial<Record<MessageChannel, string | null>> & { push?: WatchPushText }>>;
}

export function useSaveWatchSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: WatchSettingsInput) =>
            api.patch<{ settings: WatchSettings }>(`${base(ws)}/watches/settings`, input),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['ws', ws, 'onsite-commerce', 'watches'] }),
    });
}

export function useCancelWatch(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ id: string; status: WatchStatus }>(`${base(ws)}/watches/${encodeURIComponent(id)}/cancel`, {}),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['ws', ws, 'onsite-commerce', 'watches'] }),
    });
}

export function useBanners(ws: string) {
    return useQuery({ queryKey: recoKeys.banners(ws), queryFn: ({ signal }) => api.get<BannersResponse>(`${base(ws)}/banners`, signal) });
}

export function useSaveBanner(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, input }: { id: string | null; input: BannerInput }) =>
            id === null ? api.post<Banner>(`${base(ws)}/banners`, input) : api.patch<Banner>(`${base(ws)}/banners/${encodeURIComponent(id)}`, input),
        onSuccess: () => qc.invalidateQueries({ queryKey: recoKeys.banners(ws) }),
    });
}

export function useDeleteBanner(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete(`${base(ws)}/banners/${encodeURIComponent(id)}`),
        onSuccess: () => qc.invalidateQueries({ queryKey: recoKeys.banners(ws) }),
    });
}

/** Variables que solo se llenan con sesión iniciada: no pueden ir en el texto sin sesión. */
export const PRIVATE_BANNER_VARIABLES = ['nombre', 'puntos'] as const;

export function usesPrivateVariables(text: string | null | undefined): boolean {
    if (!text) return false;
    return PRIVATE_BANNER_VARIABLES.some((v) => new RegExp(`\\{\\{\\s*${v}\\s*\\}\\}`).test(text));
}

/** Vista previa del texto del banner, como lo arma el hub (ResolveBanner::render). */
export function renderBannerText(text: string, vars: Record<string, string>): string {
    return text
        .replace(/\{\{\s*([a-z_]+)\s*\}\}/g, (_, name: string) => vars[name] ?? '')
        .replace(/\s{2,}/g, ' ')
        .trim();
}
