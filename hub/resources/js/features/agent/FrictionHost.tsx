import { lazy, Suspense, useState } from 'react';
import { useSearchParams } from 'react-router';

const LazySheet = lazy(() => import('./FrictionSheet').then((m) => ({ default: m.FrictionSheet })));

/**
 * En el estudio del agente: abre el freno que diga la dirección (`?freno=…`, y con `&ver=chats` sus chats) encima de la sección que se está viendo.
 * Es lo mismo si se tocó en «Cómo va», en «Te pregunta» o en «Para hoy». Se monta la primera vez que hace falta y queda montada para cerrarse con
 * su animación.
 */
export function FrictionHost({ aiReady }: { aiReady: boolean }) {
    const [params] = useSearchParams();
    const id = params.get('freno');
    const [mounted, setMounted] = useState(false);
    if (id && !mounted) setMounted(true);

    if (!mounted) return null;
    return (
        <Suspense fallback={null}>
            <LazySheet id={id === '' ? null : id} chats={params.get('ver') === 'chats'} aiReady={aiReady} />
        </Suspense>
    );
}
