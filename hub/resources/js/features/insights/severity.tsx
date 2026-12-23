import { CircleAlert, Info, OctagonAlert, TrendingUp } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';

/* Qué tan urgente es una recomendación, con los colores de estado (se ven igual de claros en oscuro) y siempre con ícono y texto. */

export const SEVERITIES = ['critical', 'warning', 'opportunity', 'info'] as const;
export type Severity = (typeof SEVERITIES)[number];

const STYLE: Record<Severity, { icon: LucideIcon; color: string }> = {
    critical: { icon: OctagonAlert, color: 'igr:text-destructive' },
    warning: { icon: CircleAlert, color: 'igr:text-warning-icon' },
    opportunity: { icon: TrendingUp, color: 'igr:text-success-icon' },
    info: { icon: Info, color: 'igr:text-muted-foreground' },
};

export function isSeverity(value: string): value is Severity {
    return (SEVERITIES as readonly string[]).includes(value);
}

/** Lo que pide atención lleva insignia; una oportunidad es lo normal y, si todas la llevan, no dice nada (0.84.0). */
export function needsAttention(severity: string): boolean {
    return severity === 'critical' || severity === 'warning';
}

export function SeverityBadge({ severity, className }: { severity: string; className?: string }) {
    const { t } = useTranslation();
    const key: Severity = isSeverity(severity) ? severity : 'info';
    const { icon: Icon, color } = STYLE[key];
    return (
        <span className={cn('igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-full igr:border igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:whitespace-nowrap', className)}>
            <Icon className={cn('igr:size-3.5', color)} aria-hidden />
            {t(`insights.severity.${key}`)}
        </span>
    );
}
