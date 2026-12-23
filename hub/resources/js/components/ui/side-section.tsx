import type { HTMLAttributes, ReactNode } from 'react';
import { cn } from '@/lib/cn';

/**
 * La columna que lleva los apartados (v5, docs/diseno/rediseno-v5.md §5): el perfil al lado del chat o el detalle de un
 * lead. Cada hijo directo tiene su aire y la línea de pelo lo separa del siguiente; lo que no dice nada no se monta y no
 * deja un hueco.
 */
export const SIDE_SECTIONS = 'igr:divide-y igr:[&>*]:px-4 igr:[&>*]:py-4';

/** El botón a la derecha del título («Editar», «Regenerar»): callado, para que no compita con lo que se lee. */
export const SIDE_ACTION = 'igr:-mr-2 igr:h-7 igr:px-2 igr:text-caption igr:text-muted-foreground igr:hover:text-foreground igr:pointer-coarse:h-10';

/** Un enlace a la derecha del título o al final del apartado («Ver tableros», «Abrir el lead»). */
export const SIDE_LINK =
    'igr:inline-flex igr:items-center igr:gap-1 igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:pointer-coarse:min-h-10';

/**
 * Un apartado de una columna angosta: el título corto, un dato al lado si ayuda (`meta`: una insignia), la acción pequeña a
 * la derecha y el contenido debajo, sin caja. Con `titleId` queda como una región con nombre para los lectores de pantalla.
 */
export function SideSection({
    title,
    titleId,
    meta,
    action,
    children,
    ...props
}: Omit<HTMLAttributes<HTMLElement>, 'title'> & { title: ReactNode; titleId?: string; meta?: ReactNode; action?: ReactNode }) {
    return (
        <section aria-labelledby={titleId} {...props}>
            <div className="igr:mb-1.5 igr:flex igr:min-h-7 igr:items-center igr:justify-between igr:gap-2">
                <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <h3 id={titleId} className="igr:text-support igr:font-semibold igr:text-foreground">
                        {title}
                    </h3>
                    {meta}
                </div>
                {action ? <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-1">{action}</div> : null}
            </div>
            {children}
        </section>
    );
}

/** Datos cortos de un apartado: el nombre a la izquierda y la cifra a la derecha, una fila por dato. */
export function SideFacts({ items, className }: { items: { label: ReactNode; value: ReactNode }[]; className?: string }) {
    if (items.length === 0) return null;
    return (
        <dl className={cn('igr:space-y-1.5', className)}>
            {items.map((item, i) => (
                <div key={i} className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                    <dt className="igr:min-w-0 igr:text-muted-foreground">{item.label}</dt>
                    <dd className="igr:shrink-0 igr:font-medium igr:tabular-nums">{item.value}</dd>
                </div>
            ))}
        </dl>
    );
}
