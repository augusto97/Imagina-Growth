import { ArrowLeft, SearchX } from 'lucide-react';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { isApiError } from '@/lib/api';

/**
 * Un enlace a algo que ya no existe (0.61.0): «No encontramos…» con el botón para volver a la lista, en lugar de
 * «Algo salió mal». Cualquier otro error sigue mostrando el aviso con «Reintentar». Lo usan los editores de En el
 * sitio, Páginas de captura y Cotizador.
 */
export function MissingOrError({
    error,
    onRetry,
    title,
    description,
    back,
    backLabel,
}: {
    error: unknown;
    onRetry: () => void;
    title: string;
    description: string;
    back: string;
    backLabel: string;
}) {
    if (!isApiError(error) || (error.code !== 'not_found' && error.status !== 404)) return <ErrorState error={error} onRetry={onRetry} />;
    return (
        <EmptyState
            icon={SearchX}
            title={title}
            description={description}
            action={
                <Button asChild>
                    <Link to={back}>
                        <ArrowLeft aria-hidden />
                        {backLabel}
                    </Link>
                </Button>
            }
        />
    );
}
