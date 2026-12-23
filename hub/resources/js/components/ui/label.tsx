import * as LabelPrimitive from '@radix-ui/react-label';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/cn';

/**
 * El nombre de un campo, encima de él. Es un bloque: en línea, el espacio que le da su contenedor (`space-y-1.5`) no contaba y el texto
 * quedaba pegado al campo (0.84.0). Con dos renglones, en el celular, no se pegan entre sí.
 */
export function Label({ className, ...props }: ComponentProps<typeof LabelPrimitive.Root>) {
    return <LabelPrimitive.Root className={cn('igr:block igr:text-support igr:leading-4.5 igr:font-medium igr:text-foreground', className)} {...props} />;
}
