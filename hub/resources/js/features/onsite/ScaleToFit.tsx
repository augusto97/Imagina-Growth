import { useEffect, useRef, useState, type ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** La escala de una miniatura: el ancho disponible entre el ancho al que se pinta, nunca más grande que 1. */
export function fitScale(available: number, virtualWidth: number): number {
    if (!(available > 0) || !(virtualWidth > 0)) return 1;
    return Math.min(1, available / virtualWidth);
}

/**
 * Una miniatura real (0.61.0): pinta su contenido al ancho de una página de verdad (`virtualWidth`, p. ej. 960 px) y lo
 * escala para caber en su contenedor, como se ve una página de la tienda achicada. No se puede tocar ni enfocar
 * (`inert`): la vista previa que se usa está en el editor. `height` es el alto visible ya escalado; lo de más abajo se
 * recorta. Antes de medir (o sin `ResizeObserver`) usa `fallbackWidth`.
 */
export function ScaleToFit({
    virtualWidth,
    height,
    fallbackWidth = 320,
    label,
    className,
    children,
}: {
    virtualWidth: number;
    height: number;
    fallbackWidth?: number;
    /** El nombre de la imagen para el lector de pantalla. */
    label: string;
    className?: string;
    children: ReactNode;
}) {
    const box = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(fallbackWidth);
    useEffect(() => {
        const el = box.current;
        if (!el || typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver((entries) => {
            const w = entries[0]?.contentRect.width ?? 0;
            if (w > 0) setWidth(w);
        });
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    const scale = fitScale(width, virtualWidth);
    return (
        <div ref={box} role="img" aria-label={label} className={cn('igr:relative igr:w-full igr:overflow-hidden', className)} style={{ height }}>
            <div
                inert
                aria-hidden
                className="igr:pointer-events-none igr:absolute igr:top-0 igr:left-0 igr:select-none"
                style={{ width: virtualWidth, height: height / scale, transform: `scale(${scale})`, transformOrigin: '0 0' }}
            >
                {children}
            </div>
        </div>
    );
}
