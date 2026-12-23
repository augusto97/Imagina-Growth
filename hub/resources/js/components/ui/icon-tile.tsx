import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/cn';

/**
 * Tonos de los mosaicos por categoría (rediseño v2 §7): un ícono de Lucide dentro de un cuadro redondeado con el tinte
 * de su categoría. Cada tono pasa 4,5:1 contra su fondo en claro y en oscuro: también lo llevan letras (`contrast.test.ts` lo mide).
 * `brand` es el degradado índigo-violeta de la marca, para lo destacado (una estrategia, la sección actual).
 */
export type IconTone = 'indigo' | 'violet' | 'sky' | 'emerald' | 'amber' | 'rose' | 'teal' | 'orange' | 'slate' | 'brand';

export const ICON_TONES: IconTone[] = ['indigo', 'violet', 'sky', 'emerald', 'amber', 'rose', 'teal', 'orange', 'slate', 'brand'];

const TONE: Record<IconTone, string> = {
    indigo: 'igr:bg-linear-to-b igr:from-indigo-50 igr:to-indigo-100 igr:text-indigo-600 igr:ring-indigo-600/15 igr:dark:from-indigo-400/20 igr:dark:to-indigo-400/10 igr:dark:text-indigo-300 igr:dark:ring-indigo-300/15',
    violet: 'igr:bg-linear-to-b igr:from-violet-50 igr:to-violet-100 igr:text-violet-600 igr:ring-violet-600/15 igr:dark:from-violet-400/20 igr:dark:to-violet-400/10 igr:dark:text-violet-300 igr:dark:ring-violet-300/15',
    sky: 'igr:bg-linear-to-b igr:from-sky-50 igr:to-sky-100 igr:text-sky-700 igr:ring-sky-600/15 igr:dark:from-sky-400/20 igr:dark:to-sky-400/10 igr:dark:text-sky-300 igr:dark:ring-sky-300/15',
    emerald: 'igr:bg-linear-to-b igr:from-emerald-50 igr:to-emerald-100 igr:text-emerald-700 igr:ring-emerald-600/15 igr:dark:from-emerald-400/20 igr:dark:to-emerald-400/10 igr:dark:text-emerald-300 igr:dark:ring-emerald-300/15',
    amber: 'igr:bg-linear-to-b igr:from-amber-50 igr:to-amber-100 igr:text-amber-700 igr:ring-amber-600/15 igr:dark:from-amber-400/20 igr:dark:to-amber-400/10 igr:dark:text-amber-300 igr:dark:ring-amber-300/15',
    rose: 'igr:bg-linear-to-b igr:from-rose-50 igr:to-rose-100 igr:text-rose-700 igr:ring-rose-600/15 igr:dark:from-rose-400/20 igr:dark:to-rose-400/10 igr:dark:text-rose-300 igr:dark:ring-rose-300/15',
    teal: 'igr:bg-linear-to-b igr:from-teal-50 igr:to-teal-100 igr:text-teal-700 igr:ring-teal-600/15 igr:dark:from-teal-400/20 igr:dark:to-teal-400/10 igr:dark:text-teal-300 igr:dark:ring-teal-300/15',
    orange: 'igr:bg-linear-to-b igr:from-orange-50 igr:to-orange-100 igr:text-orange-700 igr:ring-orange-600/15 igr:dark:from-orange-400/20 igr:dark:to-orange-400/10 igr:dark:text-orange-300 igr:dark:ring-orange-300/15',
    slate: 'igr:bg-linear-to-b igr:from-card igr:to-muted igr:text-muted-foreground igr:ring-border-strong',
    brand: 'igr:brand-gradient igr:text-primary-foreground igr:ring-white/15 igr:shadow-sm',
};

/** Los mismos tintes, para una marca con letras en lugar de ícono (las iniciales de un producto en un catálogo, 0.61.0). */
export const ICON_TONE_CLASSES: Readonly<Record<IconTone, string>> = TONE;

const SIZE = {
    sm: 'igr:size-7 igr:rounded-md igr:[&_svg]:size-3.5',
    md: 'igr:size-9 igr:rounded-lg igr:[&_svg]:size-[18px]',
    lg: 'igr:size-11 igr:rounded-xl igr:[&_svg]:size-5',
} as const;

/** Ícono en mosaico de color (categoría de una sección, estrategia o tarjeta). Decorativo: el texto de al lado lo nombra. */
export function IconTile({ icon: Icon, tone = 'indigo', size = 'md', className }: { icon: LucideIcon; tone?: IconTone; size?: keyof typeof SIZE; className?: string }) {
    return (
        <span aria-hidden className={cn('igr:inline-flex igr:shrink-0 igr:items-center igr:justify-center igr:ring-1 igr:ring-inset', TONE[tone], SIZE[size], className)}>
            <Icon strokeWidth={1.9} />
        </span>
    );
}
