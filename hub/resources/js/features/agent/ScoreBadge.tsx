import { Star } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { scoreTone } from './quality';

/*
 * La nota de un chat (1 a 5, 0.18.0) con su color. Va aparte de «Desempeño» para que la bandeja la use sin cargar la
 * pantalla del estudio.
 */

const TONE_CLASS = {
    danger: 'igr:bg-destructive-soft igr:text-destructive',
    warning: 'igr:bg-warning-soft igr:text-warning',
    success: 'igr:bg-success-soft igr:text-success',
    neutral: 'igr:bg-muted igr:text-muted-foreground',
} as const;

/**
 * La nota con su color; el motivo va en el título y la nota para el lector de pantalla. `label` cambia la cifra que se
 * ve (un promedio con un decimal, «3,1») sin cambiar el color, que sale de la nota redondeada.
 */
export function ScoreBadge({ score, reason, label, className }: { score: number; reason?: string | null; label?: string; className?: string }) {
    const { t } = useTranslation();
    return (
        <span
            className={cn('igr:inline-flex igr:h-6 igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:text-caption igr:font-semibold igr:tabular-nums', TONE_CLASS[scoreTone(score)], className)}
            title={reason ?? undefined}
            role="img"
            aria-label={t('agent.quality.scoreLabel', { score: label ?? score })}
        >
            <Star className="igr:size-3 igr:fill-current" aria-hidden />
            <span aria-hidden>{label ?? score}</span>
        </span>
    );
}
