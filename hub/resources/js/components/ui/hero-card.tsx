import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { IconTile } from './icon-tile';
import { Illustration, type IllustrationName } from './illustrations';

/**
 * Tarjeta héroe (v5): lo más importante de una pantalla. Antetítulo, título o cifra héroe, una explicación, acciones y,
 * a la derecha en el escritorio, una ilustración o lo que se pase en `aside`.
 *
 * - `tone="soft"` (por defecto): degradado suave de la marca, para bienvenidas y estados vacíos.
 * - `tone="ink"`: la superficie oscura con la luz de la marca (`hero-ink`, app.css), para **la** cifra de la pantalla
 *   («tu dinero generado»). Una por pantalla. Cambia los colores de lo que lleva adentro: el botón principal queda blanco.
 * - `value`: la cifra héroe (32–40 px con `tabular-nums`), p. ej. «$ 4.250.000».
 * - `corner`: una acción corta arriba a la derecha («Ver el detalle»), en la línea del antetítulo.
 * - `children`: contenido extra debajo (un desglose, una gráfica).
 * - `asideWhenRoom`: el `aside` va al lado solo cuando la tarjeta mide al menos 42rem (consulta de contenedor), no según
 *   el ancho de la pantalla; así una cifra larga no choca con él en una columna angosta.
 */
export function HeroCard({
    eyebrow,
    title,
    value,
    description,
    actions,
    corner,
    icon: Icon,
    illustration,
    aside,
    asideWhenRoom = false,
    tone = 'soft',
    children,
    className,
}: {
    eyebrow?: ReactNode;
    title?: ReactNode;
    value?: ReactNode;
    description?: ReactNode;
    actions?: ReactNode;
    corner?: ReactNode;
    icon?: LucideIcon;
    illustration?: IllustrationName;
    aside?: ReactNode;
    asideWhenRoom?: boolean;
    tone?: 'soft' | 'ink';
    children?: ReactNode;
    className?: string;
}) {
    const side = aside ?? (illustration ? <Illustration name={illustration} className="igr:w-44 igr:xl:w-52" /> : null);
    const ink = tone === 'ink';
    return (
        <section
            className={cn(
                'igr:relative igr:overflow-hidden igr:rounded-xl igr:border',
                ink ? 'igr:hero-ink' : 'igr:border-primary/12 igr:hero-surface igr:shadow-xs',
                asideWhenRoom && 'igr:@container',
                className,
            )}
        >
            <div
                className={cn(
                    'igr:flex igr:flex-col igr:gap-6 igr:p-4 igr:sm:p-6',
                    asideWhenRoom ? 'igr:@2xl:flex-row igr:@2xl:items-center' : 'igr:md:flex-row igr:md:items-center',
                )}
            >
                <div className="igr:min-w-0 igr:flex-1">
                    {eyebrow || Icon || corner ? (
                        <div className="igr:mb-2 igr:flex igr:min-h-7 igr:items-center igr:gap-2.5">
                            {Icon ? (
                                ink ? (
                                    <span aria-hidden className="igr:inline-flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-muted igr:text-foreground">
                                        <Icon className="igr:size-4" />
                                    </span>
                                ) : (
                                    <IconTile icon={Icon} tone="brand" size="sm" />
                                )
                            ) : null}
                            {eyebrow ? <div className="igr:min-w-0 igr:flex-1 igr:text-support igr:font-medium igr:text-muted-foreground">{eyebrow}</div> : <span className="igr:flex-1" />}
                            {corner ? <div className="igr:-mr-1.5 igr:shrink-0">{corner}</div> : null}
                        </div>
                    ) : null}
                    {title ? <h2 className="igr:text-section igr:font-semibold igr:text-balance igr:text-foreground igr:sm:text-xl">{title}</h2> : null}
                    {value !== undefined && value !== null ? (
                        <p className="igr:text-[32px] igr:leading-10 igr:font-semibold igr:tracking-[-0.03em] igr:text-foreground igr:tabular-nums igr:sm:text-hero">{value}</p>
                    ) : null}
                    {description ? <p className="igr:mt-1.5 igr:max-w-2xl igr:text-body igr:text-muted-foreground">{description}</p> : null}
                    {children ? <div className="igr:mt-3">{children}</div> : null}
                    {actions ? <div className="igr:mt-5 igr:flex igr:flex-wrap igr:items-center igr:gap-2">{actions}</div> : null}
                </div>
                {side ? <div className={cn('igr:hidden igr:shrink-0', asideWhenRoom ? 'igr:@2xl:block' : 'igr:md:block')}>{side}</div> : null}
            </div>
        </section>
    );
}
