import type { WorkspaceBranding } from '@/api/types';
import { usePublicBranding } from '@/features/agency/api';
import { brandInitial, readableOn, useRuntimeBrand } from '@/lib/brand';
import { HEX_COLOR } from '@/lib/brandPalette';
import { cn } from '@/lib/cn';
import type { PlatformBrandRuntime } from '@/lib/runtime';

/**
 * Logo del panel, en capas: la marca de la agencia (M22) si el espacio de trabajo o el dominio son suyos; si no, la de
 * la plataforma (Plataforma → Marca: logo para fondo claro y oscuro, o el ícono, o la inicial del nombre, o la marca de
 * fábrica). Sin espacio de trabajo (pantallas de ingreso), la del dominio.
 */
export function Logo({ className, compact = false, brand }: { className?: string; compact?: boolean; brand?: WorkspaceBranding | null }) {
    const runtime = useRuntimeBrand();
    const agency = useAgencyBrand(brand);
    if (agency) {
        return (
            <div className={cn('igr:flex igr:items-center igr:gap-2', className)}>
                {agency.logo_url ? (
                    <img src={agency.logo_url} alt={agency.name} className="igr:h-6 igr:max-w-32 igr:shrink-0 igr:object-contain" />
                ) : (
                    <AgencyTile brand={agency} />
                )}
                {compact || agency.logo_url ? null : <span className="igr:truncate igr:text-sm igr:font-semibold igr:tracking-tight">{agency.name}</span>}
            </div>
        );
    }
    const platform = runtime.platform;
    const light = platform.logo_light ?? platform.logo_dark;
    const dark = platform.logo_dark ?? platform.logo_light;
    if (light && dark && !compact) {
        return (
            <div className={cn('igr:flex igr:min-w-0 igr:items-center', className)}>
                <img src={light} alt={platform.name} className="igr:h-6 igr:max-w-36 igr:shrink-0 igr:object-contain igr:object-left igr:dark:hidden" />
                <img src={dark} alt={platform.name} className="igr:hidden igr:h-6 igr:max-w-36 igr:shrink-0 igr:object-contain igr:object-left igr:dark:block" />
            </div>
        );
    }
    return (
        <div className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-2', className)}>
            <PlatformMark platform={platform} />
            {compact ? null : <span className="igr:truncate igr:text-sm igr:font-semibold igr:tracking-tight">{platform.name}</span>}
        </div>
    );
}

/** El cuadrito de la marca (la barra lateral contraída): el de la agencia o el de la plataforma. */
export function BrandMark({ brand, className }: { brand?: WorkspaceBranding | null; className?: string }) {
    const runtime = useRuntimeBrand();
    const agency = useAgencyBrand(brand);
    if (agency) return <AgencyTile brand={agency} className={className} />;
    return <PlatformMark platform={runtime.platform} className={className} />;
}

/** La marca de la agencia: la del espacio de trabajo o, en su dominio propio, la que pintó el servidor o la pública. */
function useAgencyBrand(brand: WorkspaceBranding | null | undefined): WorkspaceBranding | null {
    const runtime = useRuntimeBrand();
    const fromServer: WorkspaceBranding | null =
        runtime.source === 'domain' && runtime.agency
            ? { name: runtime.agency.name, logo_url: runtime.agency.logo_url, primary_color: runtime.agency.color, white_label: true, agency: true, panel_color: runtime.agency.color }
            : null;
    const fromHost = usePublicBranding(brand === undefined && fromServer === null);
    const b = brand ?? fromServer ?? fromHost.data?.branding ?? null;
    return b?.agency ? b : null;
}

function AgencyTile({ brand, className }: { brand: WorkspaceBranding; className?: string }) {
    // Con marca blanca, los colores del panel ya son los de la agencia (con AA); sin ella, su color con el texto que se lea.
    const color = !brand.white_label && brand.primary_color && HEX_COLOR.test(brand.primary_color) ? brand.primary_color : undefined;
    return (
        <span
            className={cn(
                'igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:text-xs igr:font-semibold',
                color ? null : 'igr:bg-primary igr:text-primary-foreground',
                className,
            )}
            style={color ? { background: color, color: readableOn(color) } : undefined}
            aria-hidden
        >
            {brand.name.slice(0, 1).toUpperCase()}
        </span>
    );
}

/** El ícono de la plataforma: el subido, la inicial del nombre o la marca de fábrica, con los colores del panel. */
function PlatformMark({ platform, className }: { platform: PlatformBrandRuntime; className?: string }) {
    if (platform.icon) {
        return <img src={platform.icon} alt="" aria-hidden className={cn('igr:size-6 igr:shrink-0 igr:rounded-md igr:object-cover', className)} />;
    }
    if (platform.custom) {
        return (
            <span
                className={cn(
                    'igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-primary igr:text-xs igr:font-semibold igr:text-primary-foreground',
                    className,
                )}
                aria-hidden
            >
                {brandInitial(platform.name) ?? '·'}
            </span>
        );
    }
    return (
        <svg viewBox="0 0 32 32" className={cn('igr:size-6 igr:shrink-0 igr:text-primary-foreground', className)} aria-hidden>
            <rect width="32" height="32" rx="8" className="igr:fill-primary" />
            <path d="M9 21.5 14 15l4 3.5 5-7.5" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" />
            <circle cx="23" cy="11" r="2" fill="currentColor" />
        </svg>
    );
}
