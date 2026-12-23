import { ChevronLeft, ChevronRight, type LucideIcon } from 'lucide-react';
import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { activeChild, itemPath, sectionName, sectionPath } from '@/components/layout/nav';
import { usePageContext } from '@/components/layout/pageContext';
import { cn } from '@/lib/cn';
import { IconTile, type IconTone } from './icon-tile';
import { TOUCH_LINE } from './touch';

export interface Crumb {
    label: ReactNode;
    to?: string;
}

/**
 * La miga automática, para volver: la sección y la entrada en un detalle, o en una pantalla hermana (Conexiones → Tu
 * web). Vacía en Inicio, en las páginas de entrada y, desde la v5, en las listas de una sección («Personas»): ahí el menú
 * ya marca dónde está la persona y la miga solo repetía el nombre de la sección encima del título.
 */
export function useAutoCrumbs(): Crumb[] {
    const { t } = useTranslation();
    const ctx = usePageContext();
    const { pathname } = useLocation();
    if (!ctx || ctx.isEntry || ctx.item === null) {
        return [];
    }
    const item = ctx.item;
    const crumbs: Crumb[] = [{ label: sectionName(t, ctx.section.key, ctx.vertical), to: sectionPath(ctx.base, ctx.section) }];
    // Una pantalla hermana de la entrada (Conexiones → Tu web): la entrada y, en un detalle, la pantalla hermana.
    const childKey = activeChild(item, pathname, ctx.base);
    const child = item.children?.find((c) => c.key === childKey);
    if (child && child.to !== item.to) {
        crumbs.push({ label: t(`nav.${item.key}`), to: itemPath(ctx.base, item) });
        if (pathname.replace(/\/+$/, '') !== `${ctx.base}/${child.to}`) {
            crumbs.push({ label: t(`nav.${child.key}`), to: `${ctx.base}/${child.to}` });
        }
        return crumbs;
    }
    if (!ctx.isDetail) {
        return [];
    }
    crumbs.push({ label: t(`nav.${item.key}`), to: itemPath(ctx.base, item) });
    return crumbs;
}

/** La miga automática sola, para las pantallas de detalle con un encabezado propio (perfil, sitio, editor). */
export function AutoBreadcrumbs({ className }: { className?: string }) {
    return <Breadcrumbs items={useAutoCrumbs()} className={cn('igr:mb-3', className)} />;
}

/** La miga. En el celular solo queda el último paso, con la flecha de volver: el resto no cabe y no hace falta. */
export function Breadcrumbs({ items, className }: { items: Crumb[]; className?: string }) {
    const { t } = useTranslation();
    if (items.length === 0) {
        return null;
    }
    return (
        <nav aria-label={t('ui.breadcrumb')} className={className}>
            <ol className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-1 igr:text-support igr:text-muted-foreground">
                {items.map((crumb, i) => (
                    <li key={i} className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-1', i < items.length - 1 && 'igr:max-sm:hidden')}>
                        {i > 0 ? <ChevronRight className="igr:size-3.5 igr:shrink-0 igr:opacity-50 igr:max-sm:hidden" aria-hidden /> : null}
                        {i === items.length - 1 && crumb.to ? <ChevronLeft className="igr:-ml-1 igr:size-4 igr:shrink-0 igr:sm:hidden" aria-hidden /> : null}
                        {crumb.to ? (
                            <Link to={crumb.to} className={cn('igr:truncate igr:rounded-sm igr:transition-colors igr:hover:text-foreground', TOUCH_LINE)}>
                                {crumb.label}
                            </Link>
                        ) : (
                            <span className="igr:truncate">{crumb.label}</span>
                        )}
                    </li>
                ))}
            </ol>
        </nav>
    );
}

/** Lo que el título pide como mínimo al lado de las acciones (`basis-40`) más el espacio entre los dos (`gap-x-3`). */
const TITLE_ROOM = 160 + 12;

/**
 * En el celular, si las acciones caben al lado del título. Si no caben bajan de línea, y entonces la descripción va
 * primero: título, para qué sirve y los botones, en ese orden (antes los botones quedaban metidos entre los dos).
 */
function useActionsBelow() {
    const header = useRef<HTMLElement>(null);
    const actions = useRef<HTMLDivElement>(null);
    const [below, setBelow] = useState(false);
    useLayoutEffect(() => {
        const box = header.current;
        const row = actions.current;
        if (!box || !row) {
            return;
        }
        // Con décimas: redondeado, unos botones de 186,2 px parecían caber y bajaban de línea antes que la descripción.
        const measure = () => setBelow(row.getBoundingClientRect().width + TITLE_ROOM > box.clientWidth);
        measure();
        if (typeof ResizeObserver === 'undefined') {
            return;
        }
        const observer = new ResizeObserver(measure);
        observer.observe(box);
        observer.observe(row);
        return () => observer.disconnect();
    });
    return { header, actions, below };
}

/**
 * Encabezado de página v5 («plantilla de página»): la miga si es un detalle, el título (24 px), una línea de para qué
 * sirve la pantalla y, a la derecha, la acción principal y las secundarias. Es el mismo en todas las pantallas. En el
 * celular el título (20 px) y las acciones van en la misma línea si caben, y la descripción debajo, completa (0.84.0: antes
 * se cortaba en dos líneas y no había cómo leer el resto).
 *
 * - `description`: una sola idea, en segunda persona y sin jerga («Quién te compra y quién está por volver»). Hasta unas 90
 *   letras: en el celular son dos líneas, y el contenido empieza lo antes posible.
 * - `actions`: la principal (variante `default`) al final; las secundarias antes, en `outline` o `ghost`. En el celular
 *   bajan debajo del título solo si no caben a su lado, sin desbordar.
 * - `breadcrumb`: automática según la URL (`useAutoCrumbs`); `false` la quita y una lista la reemplaza.
 * - `icon` y `tone`: mosaico opcional junto al título (páginas de entrada y estrategias).
 * - `meta`: insignias junto al título (estado, plan…).
 */
export function PageHeader({
    title,
    description,
    actions,
    breadcrumb,
    icon,
    tone = 'indigo',
    meta,
    className,
}: {
    title: ReactNode;
    description?: ReactNode;
    actions?: ReactNode;
    breadcrumb?: Crumb[] | false;
    icon?: LucideIcon;
    tone?: IconTone;
    meta?: ReactNode;
    className?: string;
}) {
    const auto = useAutoCrumbs();
    const crumbs = breadcrumb === false ? [] : (breadcrumb ?? auto);
    const { header, actions: row, below } = useActionsBelow();
    return (
        // En el celular las columnas se disuelven (`contents`) y todo se acomoda en una sola fila que envuelve: miga, título
        // con las acciones al lado si caben, y la descripción debajo.
        <header
            ref={header}
            className={cn(
                'igr:mb-5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:sm:flex-nowrap igr:sm:items-start igr:sm:justify-between igr:sm:gap-x-6 igr:lg:mb-6',
                className,
            )}
        >
            <div className="igr:contents igr:sm:block igr:sm:min-w-0 igr:sm:flex-1">
                <Breadcrumbs items={crumbs} className="igr:order-1 igr:basis-full igr:sm:mb-1.5" />
                <div className="igr:contents igr:sm:flex igr:sm:min-w-0 igr:sm:items-center igr:sm:gap-3.5">
                    {icon ? <IconTile icon={icon} tone={tone} size="lg" className="igr:max-sm:hidden" /> : null}
                    <div className="igr:contents igr:sm:block igr:sm:min-w-0">
                        <div className="igr:order-2 igr:flex igr:min-w-0 igr:flex-1 igr:basis-40 igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1">
                            <h1 className="igr:text-xl igr:font-semibold igr:tracking-[-0.02em] igr:text-balance igr:break-words igr:text-foreground igr:sm:text-title">{title}</h1>
                            {meta}
                        </div>
                        {description ? (
                            <p
                                className={cn(
                                    'igr:max-w-3xl igr:basis-full igr:text-support igr:text-pretty igr:text-muted-foreground igr:sm:mt-1 igr:sm:text-body',
                                    below ? 'igr:order-3' : 'igr:order-4',
                                )}
                            >
                                {description}
                            </p>
                        ) : null}
                    </div>
                </div>
            </div>
            {actions ? (
                <div
                    ref={row}
                    className={cn(
                        'igr:flex igr:max-w-full igr:flex-wrap igr:items-center igr:gap-2 igr:sm:order-3 igr:sm:shrink-0 igr:sm:justify-end igr:sm:pt-0.5',
                        below ? 'igr:max-sm:order-4 igr:max-sm:mt-1' : 'igr:max-sm:order-3',
                    )}
                >
                    {actions}
                </div>
            ) : null}
        </header>
    );
}
