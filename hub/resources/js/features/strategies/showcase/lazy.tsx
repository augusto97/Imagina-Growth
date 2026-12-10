import { lazy, Suspense } from 'react';
import { cn } from '@/lib/cn';
import { CANVAS_H, CANVAS_W } from './scenes';
import type { ShowcaseSize, StrategyShowcaseProps, ToolShowcaseProps } from './Showcase';

/*
 * Las vistas previas de Estrategias se bajan aparte (las maquetas pesan): el catálogo, la hoja de detalle y el asistente
 * importan de aquí, y mientras llega el código se ve un recuadro del mismo tamaño (sin saltos de diseño).
 */

const load = () => import('./Showcase');
const StrategyShowcase = lazy(() => load().then((m) => ({ default: m.StrategyShowcase })));
const ToolShowcase = lazy(() => load().then((m) => ({ default: m.ToolShowcase })));

/** El lugar que ocupa la vista previa mientras llega su código: misma proporción y, en la grande, el renglón del pie. */
export function ShowcaseSkeleton({ size = 'card', className }: { size?: ShowcaseSize; className?: string }) {
    const stage = <div className={cn('igr:w-full igr:bg-muted/60', size === 'large' && 'igr:rounded-xl')} style={{ aspectRatio: `${CANVAS_W} / ${CANVAS_H}` }} />;
    if (size === 'card') {
        return (
            <div aria-hidden className={className}>
                {stage}
            </div>
        );
    }
    return (
        <div aria-hidden className={className}>
            {stage}
            <div className="igr:mt-2 igr:h-4" />
        </div>
    );
}

export function LazyStrategyShowcase(props: StrategyShowcaseProps) {
    return (
        <Suspense fallback={<ShowcaseSkeleton size={props.size} className={props.className} />}>
            <StrategyShowcase {...props} />
        </Suspense>
    );
}

export function LazyToolShowcase(props: ToolShowcaseProps) {
    return (
        <Suspense fallback={<ShowcaseSkeleton size={props.size} className={props.className} />}>
            <ToolShowcase {...props} />
        </Suspense>
    );
}

/** Para precargar las maquetas al pasar el puntero (el chunk ya está listo cuando se abre la hoja). */
export function preloadShowcase(): void {
    void load();
}
