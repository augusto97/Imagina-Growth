import {
    AppWindow,
    Disc3,
    Flame,
    Gift,
    ListChecks,
    ListOrdered,
    type LucideIcon,
    MessageCircle,
    MessagesSquare,
    PackagePlus,
    PanelLeft,
    PanelTop,
    ShoppingCart,
    TextCursorInput,
    Truck,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge, StatusDot } from '@/components/ui/badge';
import { cn } from '@/lib/cn';
import type { WidgetKind, WidgetStatus } from './types';
import { KIND_SHAPE } from './where';

export const KIND_ICON: Record<WidgetKind, LucideIcon> = {
    popup: AppWindow,
    embedded_form: TextCursorInput,
    bar: PanelTop,
    spin_wheel: Disc3,
    teaser: PanelLeft,
    two_step: ListOrdered,
    quiz: ListChecks,
    wa_widget: MessageCircle,
    referral_welcome: Gift,
    web_chat: MessagesSquare,
    store_bar: Truck,
    sticky_buy: ShoppingCart,
    cart_suggest: PackagePlus,
    popularity: Flame,
};

export function KindLabel({ kind }: { kind: WidgetKind }) {
    const { t } = useTranslation();
    const Icon = KIND_ICON[kind];
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
            <Icon className="igr:size-3.5" aria-hidden />
            {t(`onsite.kinds.${kind}.name`)}
        </span>
    );
}

export function StatusBadge({ status, live }: { status: WidgetStatus; live?: boolean }) {
    const { t } = useTranslation();
    if (status === 'active' && live === false) {
        return <Badge variant="warning">{t('onsite.status.scheduled')}</Badge>;
    }
    const variant = status === 'active' ? 'success' : status === 'paused' ? 'warning' : status === 'archived' ? 'outline' : 'secondary';
    return <Badge variant={variant}>{t(`onsite.status.${status}`)}</Badge>;
}

/** El estado en una fila: «Activo» es lo normal y va con su punto; el que es distinto lleva su insignia (v5 §5). */
export function StatusText({ status, live }: { status: WidgetStatus; live?: boolean }) {
    const { t } = useTranslation();
    if (status !== 'active' || live === false) return <StatusBadge status={status} live={live} />;
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
            <StatusDot tone="success" />
            {t('onsite.status.active')}
        </span>
    );
}

/**
 * La página en chiquito con el widget donde aparece (0.61.0): una ventana en el centro, un bloque dentro del contenido,
 * una franja arriba o abajo, una pestaña, la burbuja de la esquina (verde si es WhatsApp), un panel lateral o una marca.
 */
export function KindGlyph({ kind, className }: { kind: WidgetKind; className?: string }) {
    const shape = KIND_SHAPE[kind];
    const fill = kind === 'wa_widget' ? 'igr:bg-[#25D366]' : 'igr:bg-primary';
    return (
        <span aria-hidden className={cn('igr:relative igr:block igr:h-11 igr:w-16 igr:shrink-0 igr:overflow-hidden igr:rounded-md igr:border igr:bg-card', className)}>
            <span className="igr:absolute igr:inset-x-0 igr:top-0 igr:h-2 igr:border-b igr:bg-muted/70" />
            <span className="igr:absolute igr:top-3.5 igr:left-2 igr:h-1 igr:w-8 igr:rounded-full igr:bg-muted-foreground/20" />
            <span className="igr:absolute igr:top-6 igr:left-2 igr:h-1 igr:w-10 igr:rounded-full igr:bg-muted-foreground/15" />
            {shape === 'modal' ? (
                <>
                    <span className="igr:absolute igr:inset-0 igr:bg-foreground/15" />
                    <span className="igr:absolute igr:top-1/2 igr:left-1/2 igr:h-6 igr:w-8 igr:-translate-x-1/2 igr:-translate-y-1/2 igr:rounded-sm igr:bg-card igr:shadow-sm">
                        <span className={cn('igr:absolute igr:right-1.5 igr:bottom-1 igr:left-1.5 igr:h-1.5 igr:rounded-[2px]', fill)} />
                    </span>
                </>
            ) : shape === 'inline' ? (
                <span className="igr:absolute igr:right-2 igr:bottom-1.5 igr:left-2 igr:h-3 igr:rounded-sm igr:border igr:border-primary/40 igr:bg-brand-soft">
                    <span className={cn('igr:absolute igr:top-0.5 igr:right-0.5 igr:bottom-0.5 igr:w-3 igr:rounded-[2px]', fill)} />
                </span>
            ) : shape === 'top' ? (
                <span className={cn('igr:absolute igr:inset-x-0 igr:top-0 igr:h-2', fill)} />
            ) : shape === 'bottom' ? (
                <span className={cn('igr:absolute igr:inset-x-0 igr:bottom-0 igr:h-2', fill)} />
            ) : shape === 'tab' ? (
                <span className={cn('igr:absolute igr:bottom-1 igr:left-0 igr:h-2.5 igr:w-5 igr:rounded-r-sm', fill)} />
            ) : shape === 'bubble' ? (
                <span className={cn('igr:absolute igr:right-1 igr:bottom-1 igr:size-3 igr:rounded-full', fill)} />
            ) : shape === 'drawer' ? (
                <span className="igr:absolute igr:inset-y-0 igr:right-0 igr:w-5 igr:border-l igr:bg-card igr:shadow-sm">
                    <span className={cn('igr:absolute igr:right-1 igr:bottom-1 igr:left-1 igr:h-1.5 igr:rounded-[2px]', fill)} />
                </span>
            ) : (
                <span className={cn('igr:absolute igr:top-5 igr:right-2 igr:h-1.5 igr:w-4 igr:rounded-full', fill)} />
            )}
        </span>
    );
}
