import { CalendarClock, CalendarX2, CircleDashed, Hourglass, MessageSquareQuote, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { nextStepOverdue, shortWhen, upNext, waitingFor } from '../logic';
import { quietDays } from '../stageRules';
import type { LeadRow } from '../types';
import { listOf } from './asks';

type Tone = 'main' | 'today' | 'muted' | 'warning' | 'late';

const TONE: Record<Tone, string> = {
    main: 'igr:text-foreground',
    today: 'igr:font-medium igr:text-primary',
    muted: 'igr:text-muted-foreground',
    warning: 'igr:font-medium igr:text-warning',
    late: 'igr:font-medium igr:text-destructive',
};

function Line({ icon: Icon, tone, clamp = 'igr:line-clamp-2', title, testId, children }: { icon: LucideIcon; tone: Tone; clamp?: string; title?: string; testId?: string; children: ReactNode }) {
    return (
        <p className={cn('igr:mt-2 igr:flex igr:items-start igr:gap-1 igr:text-caption', TONE[tone])} title={title} data-testid={testId}>
            <Icon className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
            <span className={clamp}>{children}</span>
        </p>
    );
}

/**
 * Lo que hay que saber de una tarjeta sin abrirla (0.92.0): si nadie le ha respondido, en qué quedó la conversación, qué sigue, qué le falta de lo que
 * pide su etapa y si lleva mucho quieta. «Sin próximo paso» sale cuando no hay nada pendiente ni se dice algo más urgente.
 */
export function CardLines({ lead, now }: { lead: LeadRow; now: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const waiting = waitingFor(lead, now);
    const open = lead.won_at === null && lead.lost_at === null;
    const status = lead.status ?? null;
    const missing = lead.missing ?? [];
    const next = waiting === null ? upNext(lead) : null;
    return (
        <>
            {waiting !== null ? (
                <Line icon={Hourglass} tone={waiting.urgent ? 'late' : 'warning'}>
                    {t('leads.card.waiting', { since: formatRelative(waiting.since, workspace.locale) })}
                </Line>
            ) : null}
            {/* «Te escribió hace 2 horas» sobra si la línea de arriba ya dice que nadie le ha respondido. */}
            {status !== null && !(waiting !== null && status.kind === 'waiting') ? (
                <Line icon={MessageSquareQuote} tone={status.tone === 'today' ? 'today' : status.tone === 'cold' ? 'warning' : 'main'} title={status.quote ? `«${status.quote}»` : undefined} testId="lead-status">
                    {status.text}
                </Line>
            ) : null}
            {next !== null ? (
                <Line icon={CalendarClock} tone={nextStepOverdue(next.at, now, workspace.timezone) ? 'late' : 'muted'} clamp="igr:flex igr:min-w-0" title={next.step} testId="lead-next">
                    <span className="igr:truncate">{t('leads.card.next', { step: next.step })}</span>
                    {/* Si no cabe todo, se corta el texto y no el día ni la hora. */}
                    {next.at !== null ? <span className="igr:shrink-0 igr:whitespace-pre">{` · ${shortWhen(next.at, next.hour, workspace.locale, workspace.timezone, now)}`}</span> : null}
                </Line>
            ) : null}
            {missing.length > 0 ? (
                <Line icon={CircleDashed} tone="warning" testId="lead-missing">
                    {t('leadClose.missing.line', { list: listOf(missing, workspace.locale) })}
                </Line>
            ) : null}
            {lead.stale && open ? (
                <Line icon={Hourglass} tone="warning" testId="lead-stale">
                    {t('leads.card.stale', { count: quietDays(lead, now) })}
                </Line>
            ) : lead.idle && open && waiting === null && status?.tone !== 'cold' ? (
                <Line icon={CalendarX2} tone="muted" testId="lead-idle">
                    {t('leadClose.status.idle')}
                </Line>
            ) : null}
        </>
    );
}
