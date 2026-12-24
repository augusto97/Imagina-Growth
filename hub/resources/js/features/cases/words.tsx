import { Frown, Lightbulb, type LucideIcon, MessageCircleQuestion, ShieldCheck, TriangleAlert, Undo2 } from 'lucide-react';
import type { TFunction } from 'i18next';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type CaseClock, deadline, statusKey, type StatusKey } from './cases';
import type { CaseKind, CaseRow, CaseTone } from './types';

/* Lo que dicen igual la lista, la hoja, la franja del chat y la ficha de la persona (0.91.0). */

export const KIND_ICONS: Record<CaseKind, LucideIcon> = {
    request: MessageCircleQuestion,
    complaint: Frown,
    claim: TriangleAlert,
    return: Undo2,
    warranty: ShieldCheck,
    suggestion: Lightbulb,
};

/** Las fechas en la hora del negocio, y la hora de ahora, que se mueve sola. */
export function useCaseClock(): CaseClock {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    // Cada minuto, no en cada pintada.
    const minute = Math.floor(now.getTime() / 60_000);
    return useMemo(() => ({ t, locale: workspace.locale, timeZone: workspace.timezone, now: new Date(minute * 60_000) }), [t, workspace.locale, workspace.timezone, minute]);
}

const STATUS_TONE: Record<StatusKey, BadgeProps['variant']> = {
    received: 'info',
    reviewing: 'brand',
    waiting_customer: 'secondary',
    waiting_other: 'secondary',
    resolved: 'success',
    cancelled: 'outline',
};

/** «En revisión», «Espera al cliente», «Resuelto». */
export function CaseStatusBadge({ c, className }: { c: Pick<CaseRow, 'status' | 'waiting_on'>; className?: string }) {
    const { t } = useTranslation();
    const key = statusKey(c);
    return (
        <Badge variant={STATUS_TONE[key]} className={className}>
            {t(`cases.status.${key}`)}
        </Badge>
    );
}

/** « · pedido 2210» o « · ref. FV-88»: de qué habla, después del tipo. */
export function aboutText(c: Pick<CaseRow, 'order' | 'reference'>, t: TFunction): string {
    if (c.order !== null) return ` · ${t('cases.order', { number: c.order })}`;
    return c.reference !== null ? ` · ${t('cases.reference', { number: c.reference })}` : '';
}

/** Rojo solo lo que ya se pasó; ámbar, lo de hoy y los próximos tres días hábiles. */
export const TONE_TEXT: Record<Exclude<CaseTone, null>, string> = {
    late: 'igr:font-medium igr:text-destructive',
    today: 'igr:font-medium igr:text-warning',
    soon: 'igr:font-medium igr:text-warning',
    ok: 'igr:text-muted-foreground',
};

/** «Quedan 3 días hábiles», «Se venció hace 2 días hábiles» o cómo terminó. */
export function CaseDeadline({ c, className }: { c: Parameters<typeof deadline>[0]; className?: string }) {
    const clock = useCaseClock();
    const { text, tone } = deadline(c, clock);
    return <span className={cn(tone === null ? 'igr:text-muted-foreground' : TONE_TEXT[tone], className)}>{text}</span>;
}

/** Desde cuántas letras o renglones un texto se muestra recortado. */
const LONG = { letters: 420, lines: 7 };

/** Lo que escribió alguien, tal cual y con sus renglones; uno largo se recorta y se abre. */
export function LongText({ text, className }: { text: string; className?: string }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    const long = text.length > LONG.letters || text.split('\n').length > LONG.lines;
    return (
        <div className={className}>
            <p className={cn('igr:break-words igr:whitespace-pre-line', long && !all && 'igr:line-clamp-6')}>{text}</p>
            {long ? (
                <button type="button" onClick={() => setAll((v) => !v)} aria-expanded={all} className={cn(TOUCH_LINE, 'igr:mt-1 igr:rounded-sm igr:text-caption igr:font-medium igr:text-primary igr:underline-offset-2 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}>
                    {t(all ? 'cases.seeLess' : 'cases.seeAll')}
                </button>
            ) : null}
        </div>
    );
}
