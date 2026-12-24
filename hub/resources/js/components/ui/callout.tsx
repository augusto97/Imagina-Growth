import { CircleAlert, CircleCheck, Info, Lightbulb, TriangleAlert, X, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { TOUCH_AROUND } from './touch';

export type CalloutTone = 'info' | 'success' | 'warning' | 'danger' | 'brand' | 'neutral';

const TONES: Record<CalloutTone, { box: string; icon: string; Icon: LucideIcon }> = {
    info: { box: 'igr:border-info-line igr:bg-info-soft', icon: 'igr:text-info-icon', Icon: Info },
    success: { box: 'igr:border-success-line igr:bg-success-soft', icon: 'igr:text-success-icon', Icon: CircleCheck },
    warning: { box: 'igr:border-warning-line igr:bg-warning-soft', icon: 'igr:text-warning-icon', Icon: TriangleAlert },
    danger: { box: 'igr:border-destructive-line igr:bg-destructive-soft', icon: 'igr:text-destructive-icon', Icon: CircleAlert },
    brand: { box: 'igr:border-primary/15 igr:bg-brand-soft', icon: 'igr:text-primary', Icon: Lightbulb },
    neutral: { box: 'igr:border-transparent igr:bg-secondary/70', icon: 'igr:text-muted-foreground', Icon: Info },
};

/**
 * Aviso dentro de una página (rediseño v2 §7): algo que conviene saber o hacer, con su ícono, un título corto, el
 * detalle y, si hay, la acción. El color nunca va solo: siempre lleva ícono y texto. `role="status"` para avisos
 * informativos; los de peligro usan `role="alert"`.
 */
export function Callout({
    tone = 'info',
    title,
    children,
    action,
    icon,
    onDismiss,
    className,
}: {
    tone?: CalloutTone;
    title?: ReactNode;
    children?: ReactNode;
    action?: ReactNode;
    icon?: LucideIcon;
    onDismiss?: () => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const spec = TONES[tone];
    const Icon = icon ?? spec.Icon;
    return (
        <div
            role={tone === 'danger' ? 'alert' : 'status'}
            className={cn('igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:rounded-xl igr:border igr:px-3.5 igr:py-3 igr:text-support', spec.box, className)}
        >
            <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', spec.icon)} strokeWidth={2.1} aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-48">
                {title ? <p className="igr:font-semibold igr:text-foreground">{title}</p> : null}
                {children ? <div className={cn('igr:text-muted-foreground', title ? 'igr:mt-0.5' : null)}>{children}</div> : null}
            </div>
            {/* En el celular la acción va debajo del texto, y cerrar se queda arriba a la derecha. */}
            {action ? <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2 igr:max-sm:order-last igr:max-sm:w-full igr:max-sm:pl-7">{action}</div> : null}
            {onDismiss ? (
                <button
                    type="button"
                    onClick={onDismiss}
                    aria-label={t('common.close')}
                    className={cn('igr:-mr-1 igr:rounded-md igr:p-1 igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent igr:hover:text-foreground', TOUCH_AROUND)}
                >
                    <X className="igr:size-3.5" aria-hidden />
                </button>
            ) : null}
        </div>
    );
}
