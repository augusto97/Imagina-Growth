import { MoreHorizontal } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { Button } from './button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from './dropdown-menu';

/**
 * «Más» de una cabecera o de una barra (0.59.0, rediseño v4 §3): una sola acción principal a la vista y las demás aquí,
 * detrás de un botón de tres puntos del mismo alto que los otros. Los hijos son `DropdownMenuItem` (con `asChild` y un
 * `Link` para ir a otra pantalla). `label` es el nombre del botón para el lector de pantalla y la ayuda al pasar;
 * `size="sm"` lo deja del alto de los botones pequeños de una barra.
 */
export function MoreMenu({
    label,
    children,
    align = 'end',
    size = 'default',
    className,
}: {
    label: string;
    children: ReactNode;
    align?: 'start' | 'end';
    size?: 'default' | 'sm';
    className?: string;
}) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" size="icon" aria-label={label} title={label} className={cn(size === 'sm' && 'igr:size-8', className)}>
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align={align}>{children}</DropdownMenuContent>
        </DropdownMenu>
    );
}
