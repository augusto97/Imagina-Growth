import { type ReactNode, useEffect, useRef } from 'react';

/**
 * Lo que contestó una prueba (0.90.0): se anuncia y, si quedó tapado, se trae a la vista. En el celular sale debajo de los botones de guardar, y
 * al probar parecía que no había pasado nada.
 */
export function Outcome({ of, children }: { /** La respuesta que se muestra: con una nueva se vuelve a traer. */ of: object | null; children: ReactNode }) {
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => {
        // jsdom no trae `scrollIntoView`.
        if (of !== null) (box.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'nearest' });
    }, [of]);
    return (
        <div ref={box} aria-live="polite" className="igr:scroll-my-4 igr:space-y-3">
            {children}
        </div>
    );
}
