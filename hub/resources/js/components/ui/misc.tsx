import { CircleAlert, WifiOff } from 'lucide-react';
import { type ReactNode, useId, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { NoAccess } from '@/app/NoAccess';
import { useProblem } from '@/hooks/useProblem';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { ERROR_ATTRIBUTE } from '@/lib/fieldErrors';
import { Button } from './button';

/*
 * `PageHeader` (v2, con la miga de la sección) y `EmptyState` (v2, con ilustraciones) viven en su propio archivo; se
 * reexportan aquí para que las pantallas que los importan de `misc` sigan igual.
 */
export { PageHeader } from './page-header';
export { EmptyState } from './empty-state';

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
    const { t } = useTranslation();
    const message = isApiError(error) && error.message !== '' ? error.message : t('errors.generic');
    // Un permiso que falta no es un error: no va en rojo ni se reintenta (0.84.0).
    if (isApiError(error, 'forbidden')) return <NoAccess reason={t('errors.byCode.forbidden').startsWith(error.message) ? undefined : error.message} />;
    return (
        <div role="alert" className="igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:border igr:border-destructive-line igr:bg-destructive-soft igr:p-4 igr:text-support">
            <CircleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-hidden />
            <div className="igr:min-w-0">
                <p className="igr:font-medium igr:text-destructive">{t('errors.title')}</p>
                <p className="igr:mt-1 igr:text-muted-foreground">{message}</p>
                {onRetry ? (
                    <Button variant="outline" size="sm" className="igr:mt-3" onClick={onRetry}>
                        {t('common.retry')}
                    </Button>
                ) : null}
            </div>
        </div>
    );
}

/** Una actualización falló y se sigue viendo lo último que llegó (0.78.0, `showingStale`): una línea, sin tapar nada. */
export function StaleNotice({ className }: { className?: string }) {
    const { t } = useTranslation();
    return (
        <p role="status" className={cn('igr:flex igr:shrink-0 igr:items-center igr:gap-1.5 igr:bg-warning-soft igr:px-3 igr:py-1 igr:text-caption igr:text-foreground', className)}>
            <WifiOff className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            {t('errors.reconnecting')}
        </p>
    );
}

/**
 * El error de un campo, debajo de él. Se une solo a su campo (el de la única etiqueta de su bloque): lo marca en rojo, el lector lo lee
 * con él y, al guardar, el foco va al primero que falla (0.84.0, `lib/fieldErrors.ts`). Si el campo no está en el mismo bloque, o el
 * error habla de dos, dilo con `htmlFor` (uno o varios `id` separados por un espacio). Para un campo nuevo usa `Field`, que ya lo trae.
 */
export function FieldError({ message, htmlFor = '', id, className }: { message?: string | undefined; htmlFor?: string; id?: string; className?: string }) {
    const own = useId();
    const box = useRef<HTMLParagraphElement>(null);
    useProblem(box, message, htmlFor === '' ? NONE : htmlFor.split(' '));
    if (!message) {
        return null;
    }
    return (
        <p ref={box} id={id ?? own} {...{ [ERROR_ATTRIBUTE]: '' }} className={cn('igr:scroll-m-6 igr:text-caption igr:text-destructive', className)}>
            {message}
        </p>
    );
}

const NONE: readonly string[] = [];

export function DescriptionList({ items }: { items: { label: ReactNode; value: ReactNode }[] }) {
    return (
        <dl className="igr:grid igr:grid-cols-[minmax(120px,max-content)_minmax(0,1fr)] igr:gap-x-6 igr:gap-y-2 igr:text-support">
            {items.map((item, i) => (
                <div key={i} className="igr:contents">
                    <dt className="igr:text-muted-foreground">{item.label}</dt>
                    <dd className="igr:min-w-0 igr:break-words">{item.value}</dd>
                </div>
            ))}
        </dl>
    );
}
