import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import { postMultipart } from '@/features/contacts/api';
import { api } from '@/lib/api';

/**
 * Kit de marca del negocio (Configuración → Tu negocio; 0.30.0, revisión de módulos A10): el color y el logo que usan
 * por defecto el chat de la web, los popups nuevos y los correos de la biblioteca. La lectura de la web (al conectar el
 * sitio o con «Volver a leer de mi web») solo llena lo vacío; aquí la persona lo confirma o lo cambia. Lógica pura con
 * pruebas en `brandKit.test.tsx`.
 */

export interface BrandKitDetected {
    url: string | null;
    at: string | null;
    status: 'ok' | 'empty' | 'failed';
    color: string | null;
    colors: string[];
    logo_url: string | null;
    logo_source: string | null;
    applied: ('color' | 'logo')[];
    reviewed: boolean;
    running: boolean;
}

export interface BrandKit {
    color: string | null;
    /** El texto que se lee sobre el color (lo calcula el hub con el mismo contraste que los widgets). */
    text: string | null;
    /** El logo que se usa: el subido o tomado de la web; si no, el escrito en «Tu marca y contacto». */
    logo_url: string;
    logo_uploaded: boolean;
    logo_typed: string;
    detected: BrandKitDetected | null;
}

/** El aviso de arriba de la tarjeta. */
export type BrandKitNotice = 'running' | 'review' | 'failed' | 'none';

export const LOGO_MAX_BYTES = 2 * 1024 * 1024;

export const LOGO_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'] as const;

/** `#RRGGBB` en mayúsculas, o null si no es un color completo. */
export function normalizeHex(value: string | null | undefined): string | null {
    const v = (value ?? '').trim();
    return /^#[0-9a-f]{6}$/i.test(v) ? v.toUpperCase() : null;
}

/** Qué aviso mostrar: leyendo, «Tomado de tu web» por revisar, la lectura falló o nada. */
export function kitNotice(kit: BrandKit | undefined): BrandKitNotice {
    const d = kit?.detected;
    if (!d) return 'none';
    if (d.running) return 'running';
    if (d.reviewed) return 'none';
    if (d.applied.length > 0) return 'review';
    return d.status === 'failed' ? 'failed' : 'none';
}

/** Los colores de la web para elegir con un toque (sin el que ya está), hasta 6. */
export function swatches(kit: BrandKit | undefined, current: string | null): string[] {
    const all = [...(kit?.detected?.colors ?? []), ...(kit?.detected?.color ? [kit.detected.color] : [])];
    const out: string[] = [];
    for (const c of all) {
        const hex = normalizeHex(c);
        if (hex && hex !== current && !out.includes(hex)) out.push(hex);
    }
    return out.slice(0, 6);
}

/** ¿Se ofrece «Usar el logo de tu web»? Si la web tiene uno y el negocio no subió el suyo. */
export function canUseWebLogo(kit: BrandKit | undefined): boolean {
    return Boolean(kit?.detected?.logo_url) && !kit?.logo_uploaded;
}

/** Revisión antes de subir (el hub la repite por el contenido): la clave del error o null. */
export function logoFileProblem(file: Pick<File, 'type' | 'size'>): 'type' | 'size' | null {
    if (file.type === 'image/svg+xml' || !(LOGO_TYPES as readonly string[]).includes(file.type)) return 'type';
    if (file.size > LOGO_MAX_BYTES) return 'size';
    return null;
}

const path = (ws: string) => `${wsPath(ws)}/brand-kit`;
const queryKey = (ws: string) => ['ws', ws, 'brand-kit'] as const;

export function useBrandKit(ws: string, enabled = true) {
    return useQuery({
        queryKey: queryKey(ws),
        queryFn: ({ signal }) => api.get<BrandKit>(path(ws), signal),
        enabled,
        // Mientras lee la web, se vuelve a pedir cada 3 s.
        refetchInterval: (q) => (q.state.data?.detected?.running ? 3000 : false),
    });
}

function useKitMutation<TVars>(ws: string, fn: (vars: TVars) => Promise<BrandKit>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: fn,
        onSuccess: (kit) => {
            qc.setQueryData(queryKey(ws), kit);
            // El color va en `/api/me` (`workspace.brand_kit`): el editor de correo lo ofrece primero.
            void qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}

export function useSaveBrandColor(ws: string) {
    return useKitMutation(ws, (color: string | null) => api.put<BrandKit>(path(ws), { color }));
}

export function useUploadBrandLogo(ws: string) {
    return useKitMutation(ws, (input: File | 'detected') => {
        if (input === 'detected') return api.post<BrandKit>(`${path(ws)}/logo`, { from: 'detected' });
        const form = new FormData();
        form.append('logo', input);
        return postMultipart<BrandKit>(`${path(ws)}/logo`, form);
    });
}

export function useRemoveBrandLogo(ws: string) {
    return useKitMutation(ws, () => api.delete<BrandKit>(`${path(ws)}/logo`));
}

export function useConfirmBrandKit(ws: string) {
    return useKitMutation(ws, () => api.post<BrandKit>(`${path(ws)}/confirm`, {}));
}

export function useDetectBrandKit(ws: string) {
    return useKitMutation(ws, () => api.post<BrandKit>(`${path(ws)}/detect`, {}));
}
