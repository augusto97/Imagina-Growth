import { type ComponentType, lazy, Suspense, useState } from 'react';
import { loadPart } from '@/lib/deployRecovery';

/**
 * Un diálogo de la bandeja que se baja la primera vez que se abre (0.42.0). Cerrado no monta nada (el contenido de un
 * diálogo de Radix solo existe abierto, así que no cambia lo que hace); desde que se abre queda montado, para que el
 * cierre se anime igual y no se vuelva a pedir el archivo. Sin conexión no rompe la pantalla: se abre cuando vuelve (0.84.0).
 */
export function lazyDialog<P extends { open: boolean }>(load: () => Promise<ComponentType<P>>): ComponentType<P> {
    const Impl = lazy(() => loadPart(load).then((component) => ({ default: component })));
    function LazyDialog(props: P) {
        const [mounted, setMounted] = useState(props.open);
        if (props.open && !mounted) setMounted(true);
        if (!mounted) return null;
        return (
            <Suspense fallback={null}>
                <Impl {...props} />
            </Suspense>
        );
    }
    return LazyDialog;
}
