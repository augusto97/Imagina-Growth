import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { refreshPlatformBrand } from '@/lib/brand';
import type { BrandRadius } from '@/lib/brandPalette';
import { api, apiRequest } from '@/lib/api';
import type { PlatformBrandRuntime } from '@/lib/runtime';

/*
 * Plataforma → Marca: el nombre, el logo, el ícono, el favicon y los estilos del panel (hub/CLAUDE.md §16). Rutas en el
 * ModuleServiceProvider de app/Domain/Platform (`api/platform/branding…`), solo para el superadmin con 2FA.
 */

export type BrandAssetKind = 'logo_light' | 'logo_dark' | 'icon' | 'favicon';
export const BRAND_ASSETS: readonly BrandAssetKind[] = ['logo_light', 'logo_dark', 'icon', 'favicon'];
export type BrandTheme = 'light' | 'dark' | 'system';

export interface PlatformBranding {
    /** El nombre propio (null: el de fábrica). */
    name: string | null;
    display_name: string;
    factory_name: string;
    primary_color: string | null;
    accent_color: string | null;
    radius: BrandRadius;
    default_theme: BrandTheme;
    /** Las direcciones de lo subido (versionadas: cambian con cada archivo). */
    assets: Record<BrandAssetKind, string | null>;
    /** El favicon que se usa: el subido, el ícono o el generado con el color y la inicial. */
    favicon_url: string;
    /** Si el ícono tiene sus PNG de 192 y 512 px (la app instalada). */
    icon_sizes: { '192': boolean; '512': boolean };
    adjusted: { primary: boolean; accent: boolean };
    swatches: { primary: string | null; accent: string | null };
    factory: boolean;
    factory_primary: string;
}

export interface BrandingResponse {
    branding: PlatformBranding;
    runtime: PlatformBrandRuntime;
    warnings: string[];
}

export interface BrandingValues {
    name: string | null;
    primary_color: string | null;
    accent_color: string | null;
    radius: BrandRadius;
    default_theme: BrandTheme;
}

const base = '/api/platform/branding';
const key = ['platform', 'branding'] as const;

export function usePlatformBranding(enabled = true) {
    return useQuery({ queryKey: key, queryFn: () => api.get<BrandingResponse>(base), enabled });
}

/** Lo que responde el hub queda en la caché y en el panel al instante (estilo, favicon, título, logo y tema). */
function useApply() {
    const client = useQueryClient();
    return (data: BrandingResponse) => {
        client.setQueryData(key, { ...data, warnings: [] });
        refreshPlatformBrand(data.runtime, data.branding.default_theme);
    };
}

export function useSaveBranding() {
    const apply = useApply();
    return useMutation({ mutationFn: (values: BrandingValues) => api.put<BrandingResponse>(base, values), onSuccess: apply });
}

export function useUploadBrandAsset() {
    const apply = useApply();
    return useMutation({
        mutationFn: (v: { kind: BrandAssetKind; file: File }) => {
            const form = new FormData();
            form.append('file', v.file);
            return apiRequest<BrandingResponse>(`${base}/assets/${v.kind}`, { method: 'POST', body: form });
        },
        onSuccess: apply,
    });
}

export function useRemoveBrandAsset() {
    const apply = useApply();
    return useMutation({ mutationFn: (kind: BrandAssetKind) => api.delete<BrandingResponse>(`${base}/assets/${kind}`), onSuccess: apply });
}

export function useResetBranding() {
    const apply = useApply();
    return useMutation({ mutationFn: () => api.post<BrandingResponse>(`${base}/reset`, {}), onSuccess: apply });
}
