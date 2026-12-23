import { useId, type ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { MARK_GLYPH, type MarkSize, MarkTile } from './mark-tile';

/*
 * Los logos de las plataformas que se conectan (v5, docs/diseno/rediseno-v5.md §7): se reconocen de un vistazo, cosa que una
 * letra de color no lograba. Dibujados aquí en SVG con sus colores (sin archivos ni paquetes), para nombrar la plataforma y nada
 * más: no se deforman, no se pintan de otro color y siempre van junto a su nombre escrito, así que aquí son decorativos.
 *
 * `BrandGlyph` es el dibujo solo (sobre un avatar, en una línea de texto); `BrandMark`, el mosaico claro de una tarjeta o una
 * fila, del mismo tamaño que `IconTile`. Los servicios que se conectan (cobros, IA, copias, calendarios) están en `service-mark`.
 */

export type Brand = 'meta' | 'facebook' | 'instagram' | 'messenger' | 'whatsapp' | 'google' | 'tiktok' | 'linkedin';

/** El degradado de un dibujo: cada uno con su propio id, porque en una pantalla puede salir varias veces. */
function Gradient({ id, stops, children }: { id: string; stops: readonly (readonly [string, string])[]; children: ReactNode }) {
    return (
        <>
            <defs>
                <linearGradient id={id} x1="0" y1="1" x2="1" y2="0">
                    {stops.map(([offset, color]) => (
                        <stop key={offset} offset={offset} stopColor={color} />
                    ))}
                </linearGradient>
            </defs>
            {children}
        </>
    );
}

const META =
    'M6.915 4.03c-1.968 0-3.683 1.28-4.871 3.113C.704 9.208 0 11.883 0 14.449c0 .706.07 1.369.21 1.973a6.624 6.624 0 0 0 .265.86 5.297 5.297 0 0 0 .371.761c.696 1.159 1.818 1.927 3.593 1.927 1.497 0 2.633-.671 3.965-2.444.76-1.012 1.144-1.626 2.663-4.32l.756-1.339.186-.325c.061.1.121.196.183.3l2.152 3.595c.724 1.21 1.665 2.556 2.47 3.314 1.046.987 1.992 1.22 3.06 1.22 1.075 0 1.876-.355 2.455-.843a3.743 3.743 0 0 0 .81-.973c.542-.939.861-2.127.861-3.745 0-2.72-.681-5.357-2.084-7.45-1.282-1.912-2.957-2.93-4.716-2.93-1.047 0-2.088.467-3.053 1.308-.652.57-1.257 1.29-1.82 2.05-.69-.875-1.335-1.547-1.958-2.056-1.182-.966-2.315-1.303-3.454-1.303zm10.16 2.053c1.147 0 2.188.758 2.992 1.999 1.132 1.748 1.647 4.195 1.647 6.4 0 1.548-.368 2.9-1.839 2.9-.58 0-1.027-.23-1.664-1.004-.496-.601-1.343-1.878-2.832-4.358l-.617-1.028a44.908 44.908 0 0 0-1.255-1.98c.07-.109.141-.224.211-.327 1.12-1.667 2.118-2.602 3.358-2.602zm-10.201.553c1.265 0 2.058.791 2.675 1.446.307.327.737.871 1.234 1.579l-1.02 1.566c-.757 1.163-1.882 3.017-2.837 4.338-1.191 1.649-1.81 1.817-2.486 1.817-.524 0-1.038-.237-1.383-.794-.263-.426-.464-1.13-.464-2.046 0-2.221.63-4.535 1.66-6.088.454-.687.964-1.226 1.533-1.533a2.264 2.264 0 0 1 1.088-.285z';

const TIKTOK =
    'M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z';

/** El dibujo de una plataforma en sus colores. Decorativo: el nombre va escrito al lado (o en el `aria-label` de quien lo usa). */
export function BrandGlyph({ brand, className }: { brand: Brand; className?: string }) {
    const id = useId();
    const props = { viewBox: '0 0 24 24', className: cn('igr:shrink-0', className), 'aria-hidden': true } as const;
    switch (brand) {
        case 'meta':
            return (
                <svg {...props}>
                    <Gradient id={id} stops={[['0', '#0064E0'], ['1', '#0082FB']]}>
                        <path fill={`url(#${id})`} d={META} />
                    </Gradient>
                </svg>
            );
        case 'facebook':
            return (
                <svg {...props}>
                    <circle cx="12" cy="12" r="11" fill="#0866FF" />
                    <path fill="#fff" d="M15.7 14.9l.5-3h-2.9V10c0-.9.5-1.7 1.8-1.7h1.3V5.7s-1.2-.2-2.4-.2c-2.4 0-4 1.5-4 4.1v2.3H7.4v3H10v8a11 11 0 0 0 3.3 0v-8h2.4Z" />
                </svg>
            );
        case 'instagram':
            return (
                <svg {...props}>
                    <Gradient id={id} stops={[['0', '#FEDA75'], ['.35', '#FA7E1E'], ['.6', '#D62976'], ['1', '#4F5BD5']]}>
                        <rect x="2.5" y="2.5" width="19" height="19" rx="5.5" fill={`url(#${id})`} />
                    </Gradient>
                    <rect x="6.1" y="6.1" width="11.8" height="11.8" rx="3.5" fill="none" stroke="#fff" strokeWidth="1.45" />
                    <circle cx="12" cy="12" r="2.75" fill="none" stroke="#fff" strokeWidth="1.45" />
                    <circle cx="15.5" cy="8.5" r=".9" fill="#fff" />
                </svg>
            );
        case 'messenger':
            return (
                <svg {...props}>
                    <Gradient id={id} stops={[['0', '#0866FF'], ['1', '#A033FF']]}>
                        <path fill={`url(#${id})`} d="M12 2C6.4 2 2 6.1 2 11.3c0 2.9 1.4 5.4 3.6 7.1V22l3.3-1.8c1 .3 2 .4 3.1.4 5.6 0 10-4.1 10-9.3S17.6 2 12 2Z" />
                    </Gradient>
                    <path fill="#fff" d="m6.6 14.4 3-4.7c.5-.8 1.5-.9 2.2-.4l2.4 1.8c.2.2.5.2.7 0l3.2-2.4c.4-.3 1 .2.7.6l-3 4.7c-.5.8-1.5.9-2.2.4l-2.4-1.8a.6.6 0 0 0-.7 0l-3.2 2.4c-.4.3-1-.2-.7-.6Z" />
                </svg>
            );
        case 'whatsapp':
            return (
                <svg {...props}>
                    <path fill="#25D366" d="M12 2.2a9.8 9.8 0 0 0-8.4 14.8L2.2 21.8l4.9-1.3A9.8 9.8 0 1 0 12 2.2Z" />
                    <path
                        fill="#fff"
                        d="M9.2 7.1c-.2-.4-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3c-.3.3-1 .9-1 2.2s1 2.6 1.1 2.8c.1.2 1.9 3 4.7 4.1 2.3.9 2.8.7 3.3.7s1.6-.7 1.8-1.3c.2-.7.2-1.2.2-1.3l-.6-.4-1.9-.9c-.3-.1-.5-.1-.7.1l-.9 1.1c-.2.2-.3.2-.6.1-.3-.1-1.2-.5-2.3-1.4a8.3 8.3 0 0 1-1.6-2c-.2-.3 0-.4.1-.6l.4-.5.3-.5c.1-.2 0-.4 0-.5l-.9-2.1Z"
                    />
                </svg>
            );
        case 'google':
            return (
                <svg {...props} viewBox="0 0 48 48">
                    <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z" />
                    <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z" />
                    <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z" />
                    <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z" />
                </svg>
            );
        case 'tiktok':
            return (
                <svg {...props}>
                    {/* La nota con su sombra cian y magenta; el negro cambia a blanco en modo oscuro, como la usa TikTok. */}
                    <path fill="#25F4EE" d={TIKTOK} transform="translate(.6 .6) scale(.92)" />
                    <path fill="#FE2C55" d={TIKTOK} transform="translate(1.9 1.7) scale(.92)" />
                    <path className="igr:fill-black igr:dark:fill-white" d={TIKTOK} transform="translate(1.25 1.15) scale(.92)" />
                </svg>
            );
        case 'linkedin':
            return (
                <svg {...props}>
                    <rect x="2" y="2" width="20" height="20" rx="4" fill="#0A66C2" />
                    <path
                        fill="#fff"
                        d="M6.4 9.6h2.5V18H6.4V9.6Zm1.25-4a1.45 1.45 0 1 1 0 2.9 1.45 1.45 0 0 1 0-2.9ZM10.6 9.6H13v1.15h.04c.33-.63 1.15-1.3 2.37-1.3 2.53 0 3 1.67 3 3.83V18h-2.5v-4.15c0-.99-.02-2.26-1.38-2.26-1.38 0-1.6 1.08-1.6 2.19V18h-2.5V9.6Z"
                    />
                </svg>
            );
    }
}

/** El mosaico de una plataforma, del tamaño de `IconTile`: fondo de tarjeta, borde fino y el logo adentro. */
export function BrandMark({ brand, size = 'md', className }: { brand: Brand; size?: MarkSize; className?: string }) {
    return (
        <MarkTile size={size} className={className}>
            <BrandGlyph brand={brand} className={MARK_GLYPH[size]} />
        </MarkTile>
    );
}
