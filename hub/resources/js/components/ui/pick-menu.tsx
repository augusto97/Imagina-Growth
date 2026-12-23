import { Check, ChevronsUpDown } from 'lucide-react';
import { Fragment, useId } from 'react';
import { cn } from '@/lib/cn';
import { Button } from './button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from './dropdown-menu';

export interface PickOption {
    value: string;
    label: string;
    /** El color de la opción (la columna de un tablero): una clase de fondo. */
    dot?: string;
    /** Va aparte, después de una línea: quitar lo que ya hay. */
    apart?: boolean;
}

/**
 * Un campo que se cambia con un menú (0.84.0): las flechas recorren las opciones y nada cambia hasta elegir una con Enter o un toque.
 * Es para lo que tiene consecuencias al instante (la etapa y el vendedor de un lead, la columna de un tablero): una lista del navegador
 * lo aplica con cada flecha. `layout="row"` es la fila «nombre · valor» del perfil del chat; `quiet` atenúa el valor cuando dice que
 * todavía no hay nada («Fuera del tablero»).
 */
export function PickMenu({
    label,
    value,
    options,
    disabled,
    onPick,
    id,
    layout = 'stack',
    quiet = false,
}: {
    label: string;
    value: string;
    options: PickOption[];
    disabled?: boolean;
    onPick: (value: string) => void;
    id?: string;
    layout?: 'stack' | 'row';
    quiet?: boolean;
}) {
    const own = useId();
    const field = id ?? own;
    const row = layout === 'row';
    const current = options.find((o) => o.value === value);
    const dots = options.some((o) => o.dot !== undefined);
    return (
        <div className={row ? 'igr:grid igr:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] igr:items-center igr:gap-2' : 'igr:space-y-1'}>
            <span id={`${field}-label`} title={row ? label : undefined} className={row ? 'igr:truncate igr:text-muted-foreground' : 'igr:block igr:text-support igr:font-medium'}>
                {label}
            </span>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        id={field}
                        size={row ? 'sm' : 'md'}
                        variant="outline"
                        disabled={disabled}
                        aria-labelledby={`${field}-label ${field}`}
                        className={cn('igr:w-full igr:justify-between', !row && 'igr:font-normal', quiet && 'igr:font-normal igr:text-muted-foreground')}
                    >
                        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                            {current?.dot ? <Dot className={current.dot} /> : null}
                            <span className="igr:truncate">{current?.label ?? value}</span>
                        </span>
                        <ChevronsUpDown className="igr:text-muted-foreground" aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align={row ? 'end' : 'start'} className="igr:min-w-(--radix-dropdown-menu-trigger-width)">
                    {options.map((o) => (
                        <Fragment key={o.value}>
                            {o.apart ? <DropdownMenuSeparator /> : null}
                            <DropdownMenuItem role="menuitemradio" aria-checked={o.value === value} onSelect={() => (o.value !== value ? onPick(o.value) : undefined)}>
                                <Check className={o.value === value ? 'igr:size-4' : 'igr:size-4 igr:opacity-0'} aria-hidden />
                                {dots ? <Dot className={o.dot} /> : null}
                                <span className="igr:truncate">{o.label}</span>
                            </DropdownMenuItem>
                        </Fragment>
                    ))}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}

/** Sin color (fuera del tablero), un círculo vacío: así los nombres quedan alineados. */
function Dot({ className }: { className?: string }) {
    return <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', className ?? 'igr:border igr:border-muted-foreground/40')} />;
}
