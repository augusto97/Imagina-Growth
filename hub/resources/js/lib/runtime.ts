/*
 * Configuración que depende del servidor y no del build (docs/despliegue.md §3): el HTML que
 * sirve Laravel define `window.igrRuntime` antes de cargar la SPA. En desarrollo con Vite sin
 * ese valor, se usan las variables VITE_REVERB_*.
 */

export interface ReverbRuntime {
    key: string;
    host: string;
    port: number;
    scheme: 'http' | 'https';
}

/** La marca de la plataforma (Plataforma → Marca) como la manda el HTML (`ResolvedBrand::runtime`). */
export interface PlatformBrandRuntime {
    name: string;
    /** Si el nombre no es el de fábrica (sin logo, se muestra su inicial en vez de la marca de fábrica). */
    custom: boolean;
    logo_light: string | null;
    logo_dark: string | null;
    icon: string | null;
    favicon: string;
    /** El color de la marca ya ajustado (el que se ve), para la inicial y el favicon generado. */
    color: string;
    radius: 'sharp' | 'soft' | 'round';
    /** Los tokens de la marca para `<style id="igr-brand">` (vacío con todo de fábrica). */
    css: string;
}

/** La marca blanca de la agencia que pintó el servidor (su dominio o el espacio de trabajo de la URL). */
export interface AgencyBrandRuntime {
    name: string;
    logo_url: string | null;
    color: string | null;
    css: string;
    favicon: string;
}

export interface BrandRuntime {
    name: string;
    layer: 'platform' | 'agency';
    /** `domain`: el dominio propio de la agencia (la SPA no la cambia al navegar); `workspace`: la del espacio de la URL. */
    source: 'platform' | 'domain' | 'workspace';
    css_key: string;
    default_theme: 'light' | 'dark' | 'system';
    platform: PlatformBrandRuntime;
    agency: AgencyBrandRuntime | null;
}

export interface IgrRuntime {
    version?: string | null;
    reverb?: ReverbRuntime | null;
    registration?: boolean;
    brand?: BrandRuntime;
}

declare global {
    interface Window {
        igrRuntime?: IgrRuntime;
    }
}

/** La conexión pública a Reverb, o null si este servidor no tiene tiempo real. */
export function reverbConfig(): ReverbRuntime | null {
    const fromServer = typeof window !== 'undefined' ? window.igrRuntime?.reverb : undefined;
    if (fromServer && typeof fromServer.key === 'string' && fromServer.key !== '') {
        const scheme = fromServer.scheme === 'http' ? 'http' : 'https';
        return {
            key: fromServer.key,
            host: fromServer.host || window.location.hostname,
            port: fromServer.port > 0 ? fromServer.port : scheme === 'https' ? 443 : 80,
            scheme,
        };
    }
    const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined;
    if (typeof key !== 'string' || key === '') {
        return null;
    }
    const scheme = (import.meta.env.VITE_REVERB_SCHEME as string | undefined) === 'http' ? 'http' : 'https';
    return {
        key,
        host: (import.meta.env.VITE_REVERB_HOST as string | undefined) || window.location.hostname,
        port: Number(import.meta.env.VITE_REVERB_PORT ?? (scheme === 'https' ? 443 : 80)),
        scheme,
    };
}

/** Versión instalada que anunció el servidor al cargar la página. */
export function serverVersion(): string | null {
    const v = typeof window !== 'undefined' ? window.igrRuntime?.version : undefined;
    return typeof v === 'string' && v !== '' ? v : null;
}

/** Si cualquiera puede crear una cuenta (si no, solo quien trae una invitación). Sin el dato, se muestra. */
export function registrationOpen(): boolean {
    return typeof window === 'undefined' || window.igrRuntime?.registration !== false;
}

const FACTORY_BRAND: PlatformBrandRuntime = {
    name: 'Imagina Growth',
    custom: false,
    logo_light: null,
    logo_dark: null,
    icon: null,
    favicon: '/marca/auto.svg?c=6051D9',
    color: '#6051D9',
    radius: 'soft',
    css: '',
};

const FACTORY_RUNTIME: BrandRuntime = {
    name: FACTORY_BRAND.name,
    layer: 'platform',
    source: 'platform',
    css_key: 'platform',
    default_theme: 'system',
    platform: FACTORY_BRAND,
    agency: null,
};

/** La marca que mandó el servidor (en desarrollo sin el HTML de Laravel, la de fábrica). Siempre el mismo objeto hasta que cambie. */
export function runtimeBrand(): BrandRuntime {
    const brand = typeof window !== 'undefined' ? window.igrRuntime?.brand : undefined;
    // El HTML de una versión anterior (o de desarrollo sin Laravel) puede no traerla: la de fábrica.
    if (brand !== undefined && typeof brand === 'object' && 'platform' in brand) return brand;
    return FACTORY_RUNTIME;
}

const brandListeners = new Set<() => void>();

/** Avisa cuando cambia la marca de la plataforma (al guardar en Plataforma → Marca): el logo se vuelve a pintar. */
export function subscribeBrand(listener: () => void): () => void {
    brandListeners.add(listener);
    return () => brandListeners.delete(listener);
}

/** Pone la marca nueva de la plataforma en el runtime (lo que guardó Plataforma → Marca) y avisa. */
export function setPlatformBrand(platform: PlatformBrandRuntime, defaultTheme: BrandRuntime['default_theme']): BrandRuntime {
    const current = runtimeBrand();
    const next: BrandRuntime = {
        ...current,
        name: current.layer === 'platform' ? platform.name : current.name,
        default_theme: defaultTheme,
        platform,
    };
    if (typeof window !== 'undefined') window.igrRuntime = { ...(window.igrRuntime ?? {}), brand: next };
    brandListeners.forEach((listener) => listener());
    return next;
}
