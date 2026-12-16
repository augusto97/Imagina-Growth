import { useMutation } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { PreviewDevice } from '@/components/ui/device-frame';
import { payload } from './model';
import type { OnsiteOptions, WidgetDraft } from './types';

/*
 * Vista previa fiel de los widgets (W1, 0.30.0): el hub pinta el borrador sin guardar con los mismos paquetes que el
 * plugin (`connector/assets/igr-widgets.js` e `igr-w-*.js`) en una página de producto de ejemplo, y el editor lo muestra
 * en un `iframe` aislado (`srcdoc`, sin el origen del panel). Aquí va la lógica pura y la llamada; la pantalla está en
 * `LivePreview.tsx`.
 */

/**
 * La página de ejemplo donde se pinta el widget (0.61.0): la ficha de un producto en una tienda o la portada de un
 * negocio de servicios (sin carrito ni precio) cuando no hay tienda.
 */
export type PreviewPage = 'product' | 'service';

/** Lo que pide `POST onsite/widgets/{id}/preview`: lo mismo que guardar (sin nombre, reglas ni fechas), la variante y la página. */
export interface WidgetPreviewBody {
    site_id: string | null;
    variants: WidgetDraft['variants'];
    consent_config: WidgetDraft['consent_config'];
    coupon_config: WidgetDraft['coupon_config'];
    quiz: WidgetDraft['quiz'];
    variant: number;
    page: PreviewPage;
}

/** Sin tienda, la página de servicios; con tienda (o sin saberlo), la ficha de producto de siempre. */
export function previewPage(audience: { store: boolean }): PreviewPage {
    return audience.store ? 'product' : 'service';
}

/** `html: null` con `reason: 'bundles_missing'` si el servidor no tiene los archivos de los widgets. */
export interface WidgetPreviewResponse {
    html: string | null;
    reason: 'bundles_missing' | null;
}

export function previewBody(draft: WidgetDraft, variant: number, page: PreviewPage = 'product'): WidgetPreviewBody {
    const clean = payload(draft);
    return {
        site_id: clean.site_id,
        variants: clean.variants,
        consent_config: clean.consent_config,
        coupon_config: clean.coupon_config,
        quiz: clean.quiz,
        variant: Math.max(0, Math.min(clean.variants.length - 1, variant)),
        page,
    };
}

export function useWidgetPreview(ws: string, id: string) {
    return useMutation({
        mutationFn: (body: WidgetPreviewBody) => api.post<WidgetPreviewResponse>(`${wsPath(ws)}/onsite/widgets/${encodeURIComponent(id)}/preview`, body),
    });
}

/**
 * El ancho al que se pinta la página: el de un celular (390) o el de una laptop pequeña (1024; los widgets pasan a su
 * diseño de celular por debajo de 600 a 768 px, así que sigue siendo el de escritorio y se lee mejor en la columna).
 */
export function previewWidth(device: PreviewDevice): number {
    return device === 'mobile' ? 390 : 1024;
}

/** Alto del área visible: la ficha de producto con el widget encima (en el celular, un poco más alta). */
export function previewHeight(device: PreviewDevice): number {
    return device === 'mobile' ? 640 : 580;
}

/** Lo que se ve en la barra del navegador de la vista previa: el sitio del widget (o el primero) sin `https://`. */
export function previewAddress(options: OnsiteOptions | undefined, siteId: string | null, page: PreviewPage = 'product'): string {
    const sites = options?.sites ?? [];
    const site = sites.find((s) => s.id === siteId) ?? sites[0];
    const host = (site?.url ?? '').replace(/^https?:\/\//i, '').replace(/\/+$/, '');
    return host ? `${host}${page === 'service' ? '/servicios/' : '/producto/'}` : '';
}
