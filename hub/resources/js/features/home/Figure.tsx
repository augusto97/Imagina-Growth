import { createContext, useContext, type ReactNode } from 'react';
import { cn } from '@/lib/cn';
import type { DetailMetric, DetailPeriod } from './types';

/*
 * «Cada cifra abre sus chats o sus ventas» (0.15.0, investigación de competencia #2): una cifra del Inicio es un botón
 * que abre el detalle en una hoja lateral (`GET home/detail`). Las cifras de chats piden la bandeja (`can.open_chats`);
 * sin ese permiso, o fuera del Inicio, la cifra es solo texto.
 */

export const CHAT_METRICS: readonly DetailMetric[] = ['waiting', 'chats', 'attended', 'resolved_alone', 'ended_in_case'];

export type OpenDetail = (metric: DetailMetric, period: DetailPeriod) => void;

interface Opener {
    open: OpenDetail;
    canChats: boolean;
}

const OpenerContext = createContext<Opener | null>(null);

export const DetailOpenerProvider = OpenerContext.Provider;

/** Cómo abrir el detalle de una cifra, o null si esta persona no puede abrirlo. */
export function useDetailOpener(metric: DetailMetric): OpenDetail | null {
    const opener = useContext(OpenerContext);
    if (opener === null || (CHAT_METRICS.includes(metric) && !opener.canChats)) {
        return null;
    }
    return opener.open;
}

export function Figure({
    metric,
    period,
    label,
    className,
    children,
}: {
    metric: DetailMetric;
    period: DetailPeriod;
    /** Lo que abre, para el lector de pantalla y el tooltip nativo («Ver los chats que atendió la IA hoy»). */
    label: string;
    className?: string;
    children: ReactNode;
}) {
    const open = useDetailOpener(metric);
    if (open === null) {
        return <span className={cn('igr:tabular-nums', className)}>{children}</span>;
    }
    return (
        <button
            type="button"
            onClick={() => open(metric, period)}
            title={label}
            className={cn(
                'igr:-mx-1 igr:cursor-pointer igr:rounded-md igr:px-1 igr:text-left igr:tabular-nums igr:underline-offset-4 igr:decoration-primary/40 igr:transition-colors igr:hover:bg-accent/70 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                className,
            )}
        >
            {children}
            <span className="igr:sr-only"> · {label}</span>
        </button>
    );
}
