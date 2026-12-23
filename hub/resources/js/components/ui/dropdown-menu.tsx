import * as Menu from '@radix-ui/react-dropdown-menu';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/cn';

export const DropdownMenu = Menu.Root;
export const DropdownMenuTrigger = Menu.Trigger;
export const DropdownMenuGroup = Menu.Group;

/**
 * Un menú más alto que la pantalla se desplaza por dentro: antes se salía por arriba y tapaba sus primeras opciones (0.83.0). Al cerrar,
 * el foco vuelve al botón, salvo que ya esté en otra parte: el título de la pantalla a la que se fue, el campo que se abrió (0.84.0).
 */
export function DropdownMenuContent({ className, sideOffset = 6, collisionPadding = 8, onCloseAutoFocus, ...props }: ComponentProps<typeof Menu.Content>) {
    return (
        <Menu.Portal>
            <Menu.Content
                sideOffset={sideOffset}
                collisionPadding={collisionPadding}
                onCloseAutoFocus={(e) => {
                    onCloseAutoFocus?.(e);
                    if (document.activeElement !== null && document.activeElement !== document.body) e.preventDefault();
                }}
                className={cn('igr-pop igr:z-50 igr:max-h-(--radix-dropdown-menu-content-available-height) igr:min-w-48 igr:overflow-x-hidden igr:overflow-y-auto igr:rounded-xl igr:border igr:bg-popover igr:p-1 igr:text-popover-foreground igr:shadow-lg', className)}
                {...props}
            />
        </Menu.Portal>
    );
}

export function DropdownMenuItem({ className, ...props }: ComponentProps<typeof Menu.Item>) {
    return (
        <Menu.Item
            className={cn(
                'igr:flex igr:cursor-default igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-support igr:pointer-coarse:min-h-10 igr:outline-none igr:select-none igr:data-[highlighted]:bg-accent igr:data-[disabled]:opacity-50 igr:[&_svg]:size-4 igr:[&_svg]:shrink-0 igr:[&_svg]:text-muted-foreground',
                className,
            )}
            {...props}
        />
    );
}

export function DropdownMenuLabel({ className, ...props }: ComponentProps<typeof Menu.Label>) {
    return <Menu.Label className={cn('igr:px-2 igr:py-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground', className)} {...props} />;
}

export function DropdownMenuSeparator({ className, ...props }: ComponentProps<typeof Menu.Separator>) {
    return <Menu.Separator className={cn('igr:-mx-1 igr:my-1 igr:h-px igr:bg-border', className)} {...props} />;
}
