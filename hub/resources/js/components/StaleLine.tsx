import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleNotice } from '@/components/ui/misc';
import { cn } from '@/lib/cn';
import { dateTimeFormat } from '@/lib/intlCache';
import { showingStale } from '@/lib/staleQuery';

type StaleQuery = { isError: boolean; data: unknown; error: unknown; dataUpdatedAt: number; refetch: () => unknown };

/** Cada cuánto se vuelve a pedir lo que quedó viejo, con la pestaña a la vista. */
export const STALE_RETRY_MS = 30_000;

/** La hora de lo que se ve, en el reloj de la persona; con el día si no es de hoy (una pestaña abierta desde ayer). */
export function staleTime(at: number, locale: string, now: Date = new Date()): string {
    const date = new Date(at);
    const today = date.toDateString() === now.toDateString();
    return dateTimeFormat(locale, { ...(today ? {} : { day: 'numeric', month: 'short' }), hour: 'numeric', minute: '2-digit' }).format(date);
}

/**
 * «Sin conexión, reintentando… Ves lo de las 9:41 a. m.» (0.84.0): la actualización de una pantalla falló y sigue a la vista
 * lo último que llegó, en lugar de cambiarla entera por un error. Va arriba de lo que muestra `query` (o varias, si la
 * pantalla sale de más de una) y la vuelve a pedir cada medio minuto, así una actualización de la plataforma o una mala
 * señal se arreglan solas. Sin nada que mostrar, la pantalla usa `ErrorState` (`blockedByError`).
 */
export function StaleLine({ query, className }: { query: StaleQuery | StaleQuery[]; className?: string }) {
    const { t, i18n } = useTranslation();
    const stale = (Array.isArray(query) ? query : [query]).filter(showingStale);
    const refetch = useRef<() => void>(() => undefined);
    useEffect(() => {
        refetch.current = () => stale.forEach((q) => void q.refetch());
    });
    const any = stale.length > 0;
    useEffect(() => {
        if (!any) {
            return;
        }
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                refetch.current();
            }
        }, STALE_RETRY_MS);
        return () => window.clearInterval(timer);
    }, [any]);
    if (!any) {
        return null;
    }
    const oldest = Math.min(...stale.map((q) => q.dataUpdatedAt));
    return (
        <div className={cn('igr:mb-3 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:rounded-lg igr:bg-warning-soft igr:px-3 igr:py-1', className)}>
            <StaleNotice className="igr:bg-transparent igr:px-0 igr:py-0.5" />
            <span className="igr:text-xs igr:text-muted-foreground">{t('errors.staleSince', { time: staleTime(oldest, i18n.language) })}</span>
        </div>
    );
}
