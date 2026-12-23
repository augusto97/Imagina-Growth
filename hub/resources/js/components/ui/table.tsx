import { useEffect, useRef, useState, type HTMLAttributes, type TdHTMLAttributes, type ThHTMLAttributes } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';

/*
 * Tablas del sistema v5: encabezado con fondo tenue y texto de apoyo, filas de 44 px con hover suave y cifras
 * alineadas a la derecha con `tabular-nums` (agrega `igr:text-right igr:tabular-nums` a la celda). La primera y la última
 * celda dejan el mismo aire que la tarjeta que las lleva. El contenedor
 * desplaza de lado por su cuenta: una tabla ancha nunca desborda la pantalla del celular (hub/CLAUDE.md §14).
 * Dentro de una tarjeta, envuélvela en `Card` con `igr:overflow-hidden` para que el encabezado llegue a los bordes.
 *
 * Cuando no cabe (0.84.0) lo dice sola: una sombra del lado que sigue, la columna del nombre quieta al deslizar, los botones del
 * final a la vista si hay espacio, y una parada de teclado para moverla con las flechas. En el celular, si la fila tiene un botón
 * que importa, no confíes en eso: muestra una lista (`useMedia(PHONE_QUERY)`), como en las facturas y los clientes de la agencia.
 */

/** La columna del nombre puede quedarse quieta si deja ver el resto: hasta el 55 % del ancho. */
const NAME_SHARE = 0.55;
/** Con los botones del final también quietos, al menos esta parte del ancho queda para lo del medio. */
const MIDDLE_SHARE = 0.5;

/*
 * Una celda quieta tapa lo que pasa por debajo con el color de la tarjeta y, encima, el de su fila (una elegida, una por revisar).
 * Van en la tabla y no en cada celda: hay tablas de miles.
 */
const PIN_FIRST =
    'igr:group-data-[pin=1]/table:[&_tr>:first-child]:sticky igr:group-data-[pin=1]/table:[&_tr>:first-child]:left-0 igr:group-data-[pin=1]/table:[&_tr>:first-child]:z-1 igr:group-data-[pin=1]/table:[&_tr>:first-child]:bg-inherit igr:group-data-[pin=1]/table:[&_tr>:first-child]:before:absolute igr:group-data-[pin=1]/table:[&_tr>:first-child]:before:inset-0 igr:group-data-[pin=1]/table:[&_tr>:first-child]:before:-z-1 igr:group-data-[pin=1]/table:[&_tr>:first-child]:before:bg-card igr:group-data-[pin=1]/table:[&_tr>:first-child]:after:absolute igr:group-data-[pin=1]/table:[&_tr>:first-child]:after:inset-0 igr:group-data-[pin=1]/table:[&_tr>:first-child]:after:-z-1 igr:group-data-[pin=1]/table:[&_tr>:first-child]:after:bg-inherit igr:group-data-[pin=1]/table:[&_thead_tr>:first-child]:after:bg-muted/60';
const PIN_SECOND =
    'igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:sticky igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:left-0 igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:z-1 igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:bg-inherit igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:before:absolute igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:before:inset-0 igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:before:-z-1 igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:before:bg-card igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:after:absolute igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:after:inset-0 igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:after:-z-1 igr:group-data-[pin=2]/table:[&_tr>:nth-child(2)]:after:bg-inherit igr:group-data-[pin=2]/table:[&_thead_tr>:nth-child(2)]:after:bg-muted/60';
const PIN_LAST =
    'igr:group-data-[pin-end]/table:[&_tr>:last-child]:sticky igr:group-data-[pin-end]/table:[&_tr>:last-child]:right-0 igr:group-data-[pin-end]/table:[&_tr>:last-child]:z-1 igr:group-data-[pin-end]/table:[&_tr>:last-child]:bg-inherit igr:group-data-[pin-end]/table:[&_tr>:last-child]:before:absolute igr:group-data-[pin-end]/table:[&_tr>:last-child]:before:inset-0 igr:group-data-[pin-end]/table:[&_tr>:last-child]:before:-z-1 igr:group-data-[pin-end]/table:[&_tr>:last-child]:before:bg-card igr:group-data-[pin-end]/table:[&_tr>:last-child]:after:absolute igr:group-data-[pin-end]/table:[&_tr>:last-child]:after:inset-0 igr:group-data-[pin-end]/table:[&_tr>:last-child]:after:-z-1 igr:group-data-[pin-end]/table:[&_tr>:last-child]:after:bg-inherit igr:group-data-[pin-end]/table:[&_thead_tr>:last-child]:after:bg-muted/60';

/** Una columna que solo trae la casilla para elegir: la del nombre es la siguiente. */
const onlyCheckbox = (cell: Element) => cell.textContent.trim() === '' && cell.querySelector('input[type="checkbox"], [role="checkbox"]') !== null;

/** Mide la tabla y deja en `frame` hacia dónde sigue y qué columnas se quedan quietas; avisa si no cabe. */
function watchTable(frame: HTMLElement, box: HTMLElement, onWide: (wide: boolean) => void): () => void {
    const edges = () => {
        const max = box.scrollWidth - box.clientWidth;
        frame.toggleAttribute('data-more-start', max > 1 && box.scrollLeft > 1);
        frame.toggleAttribute('data-more-end', max > 1 && box.scrollLeft < max - 1);
    };
    const measure = () => {
        const table = box.querySelector('table');
        const room = box.clientWidth;
        const wide = box.scrollWidth - room > 1;
        const head = wide ? [...(table?.rows[0]?.cells ?? [])] : [];
        const name = head[0] && onlyCheckbox(head[0]) ? 1 : 0;
        const start = head.length > 2 ? (head[name]?.offsetWidth ?? 0) : 0;
        const pinStart = start > 0 && start <= room * NAME_SHARE;
        const last = head.length > 2 ? table?.tBodies[0]?.rows[0]?.cells[head.length - 1] : undefined;
        const end = last?.querySelector('button, a') ? last.offsetWidth : 0;
        const pinEnd = end > 0 && room - end - (pinStart ? start : 0) >= room * MIDDLE_SHARE;
        if (pinStart) frame.dataset.pin = String(name + 1);
        else delete frame.dataset.pin;
        frame.toggleAttribute('data-pin-end', pinEnd);
        frame.style.setProperty('--igr-pin-start', `${pinStart ? start : 0}px`);
        frame.style.setProperty('--igr-pin-end', `${pinEnd ? end : 0}px`);
        // La sombra no pinta sobre la barra de desplazamiento.
        frame.style.setProperty('--igr-bar', `${Math.max(0, box.offsetHeight - box.clientHeight)}px`);
        edges();
        onWide(wide);
    };
    box.addEventListener('scroll', edges, { passive: true });
    const size = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(measure);
    for (const node of [box, box.querySelector('table')]) if (node) size?.observe(node);
    return () => {
        box.removeEventListener('scroll', edges);
        size?.disconnect();
    };
}

const EDGE = 'igr:pointer-events-none igr:absolute igr:top-0 igr:bottom-(--igr-bar) igr:z-2 igr:w-4 igr:from-black/7 igr:to-transparent igr:opacity-0 igr:transition-opacity igr:duration-150 igr:dark:from-black/45';

export function Table({ className, 'aria-label': label, ...props }: HTMLAttributes<HTMLTableElement>) {
    const { t } = useTranslation();
    const frame = useRef<HTMLDivElement>(null);
    const box = useRef<HTMLDivElement>(null);
    const [wide, setWide] = useState(false);
    useEffect(() => (frame.current && box.current ? watchTable(frame.current, box.current, setWide) : undefined), []);
    return (
        <div ref={frame} data-igr-table className="igr:group/table igr:relative igr:w-full igr:min-w-0">
            <div
                ref={box}
                className="igr:peer igr:w-full igr:overflow-x-auto igr:focus-visible:outline-none"
                {...(wide ? { role: 'region', tabIndex: 0, 'aria-label': label ?? t('ui.table.wide') } : {})}
            >
                <table aria-label={label} className={cn('igr:w-full igr:caption-bottom igr:text-support', PIN_FIRST, PIN_SECOND, PIN_LAST, className)} {...props} />
            </div>
            <span aria-hidden className={cn(EDGE, 'igr:left-(--igr-pin-start) igr:bg-linear-to-r igr:group-data-[pin]/table:border-l igr:group-data-[more-start]/table:opacity-100')} />
            <span aria-hidden className={cn(EDGE, 'igr:right-(--igr-pin-end) igr:bg-linear-to-l igr:group-data-[pin-end]/table:border-r igr:group-data-[more-end]/table:opacity-100')} />
            {/* El foco va encima: las columnas quietas lo taparían. */}
            <span aria-hidden className="igr:pointer-events-none igr:absolute igr:inset-0 igr:z-3 igr:ring-ring igr:ring-inset igr:peer-focus-visible:ring-2" />
        </div>
    );
}

export function THead({ className, ...props }: HTMLAttributes<HTMLTableSectionElement>) {
    return <thead className={cn('igr:bg-muted/60 igr:[&_tr]:border-b igr:[&_tr]:hover:bg-transparent', className)} {...props} />;
}

export function TBody({ className, ...props }: HTMLAttributes<HTMLTableSectionElement>) {
    return <tbody className={cn('igr:[&_tr:last-child]:border-0', className)} {...props} />;
}

export function TR({ className, ...props }: HTMLAttributes<HTMLTableRowElement>) {
    return <tr className={cn('igr:border-b igr:transition-colors igr:hover:bg-muted/60', className)} {...props} />;
}

/** Sin texto es la columna de los botones: no lo lleva a la vista, pero el lector de pantalla oye «Acciones» y no una columna sin nombre. */
export function TH({ className, children, ...props }: ThHTMLAttributes<HTMLTableCellElement>) {
    const { t } = useTranslation();
    return (
        <th
            className={cn('igr:h-9 igr:px-3 igr:first:pl-4 igr:last:pr-4 igr:sm:first:pl-5 igr:sm:last:pr-5 igr:text-left igr:align-middle igr:text-caption igr:font-medium igr:whitespace-nowrap igr:text-muted-foreground', className)}
            {...props}
        >
            {children ?? (props['aria-label'] === undefined ? <span className="igr:sr-only">{t('ui.table.actions')}</span> : null)}
        </th>
    );
}

export function TD({ className, ...props }: TdHTMLAttributes<HTMLTableCellElement>) {
    return <td className={cn('igr:h-11 igr:px-3 igr:py-2 igr:first:pl-4 igr:last:pr-4 igr:sm:first:pl-5 igr:sm:last:pr-5 igr:align-middle', className)} {...props} />;
}
