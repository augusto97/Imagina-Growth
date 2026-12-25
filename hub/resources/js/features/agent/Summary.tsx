import { Check } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useAgentToday } from './api';
import { useFrictions } from './frictions';
import { FrictionsCard } from './Frictions';
import { type ReviewCounts, type StudioSection, SUMMARY_PARTS, agentInboxLink, studioPart } from './logic';
import { QualitySection } from './Quality';
import { Overview, PartNav, SectionHeader } from './Studio';

/*
 * El resumen del estudio (0.32.0, revisión de módulos C5): «Lo de hoy» arriba (atendiendo, esperando y vendido hoy, cada
 * cifra abre sus chats en la bandeja), el texto que explica qué hace el agente solo la primera vez y una sola sección
 * «Resumen» con dos partes y un solo periodo: lo general y el desempeño (antes una sección aparte). Arriba de lo general, lo que
 * más lo frena (0.89.0).
 */

/** La sección «Resumen»: el periodo, sus partes (`?parte=desempeno`) y lo de cada una. */
export function SummarySection({
    params,
    onGo,
    review,
    aiReady = true,
}: {
    params: URLSearchParams;
    onGo: (s: StudioSection, sub?: string) => void;
    review?: ReviewCounts | null;
    /** Si la IA puede responder: sin ella no se ofrece encender lo que la necesita. */
    aiReady?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState<7 | 30 | 90>(30);
    const part = studioPart(params, SUMMARY_PARTS);
    // Lo que más la frena (0.89.0). Las cifras esperan su primera respuesta para no moverse cuando llega; si falla, siguen sin ella.
    const frictions = useFrictions(workspace.id);
    const told = blockedByError(frictions) ? undefined : frictions.data;
    return (
        <>
            <SectionHeader section="resumen">
                <SegmentedControl
                    size="sm"
                    label={t('agent.studio.overview.period')}
                    value={String(days) as '7' | '30' | '90'}
                    onChange={(v) => setDays(Number(v) as 7 | 30 | 90)}
                    options={(['7', '30', '90'] as const).map((d) => ({ value: d, label: t('agent.studio.overview.days', { count: Number(d) }) }))}
                />
            </SectionHeader>
            <PartNav section="resumen" parts={SUMMARY_PARTS} value={part} onChange={(p) => onGo('resumen', p === 'general' ? undefined : p)} />
            {part === 'general' ? (
                <>
                    {told === undefined ? null : <FrictionsCard frictions={told} />}
                    <Overview days={days} onGo={onGo} review={review} aiReady={aiReady} told={told?.data} waiting={frictions.isPending && frictions.failureCount === 0} />
                </>
            ) : (
                <QualitySection days={days} onGo={onGo} />
            )}
        </>
    );
}

/**
 * Lo que va debajo de la identidad en «Resumen»: mientras sea la primera vez del agente (nunca se ha prendido o no sabe nada del
 * negocio, `first_time` de `GET agent/today`), qué hace y cómo quieres que trabaje (`intro`); después, lo de hoy.
 */
export function TodayOrIntro({ intro }: { intro: ReactNode }) {
    const { workspace } = useWorkspace();
    const today = useAgentToday(workspace.id);
    if (today.data?.first_time || blockedByError(today)) return <div className="igr:border-t igr:p-4">{intro}</div>;
    return <TodayStrip />;
}

/** Lo de hoy (0.32.0, C5): tres cifras que abren la bandeja con sus chats. Va dentro de la tarjeta de la identidad, de borde a borde. */
export function TodayStrip() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const today = useAgentToday(workspace.id);
    if (today.isPending) {
        return (
            <div className="igr:border-t igr:px-4 igr:py-3">
                <Skeleton className="igr:h-11" />
            </div>
        );
    }
    if (blockedByError(today)) return null;
    const d = today.data;
    const base = `/w/${workspace.id}/`;
    return (
        <FigureStrip bleed label={t('agent.studio.today.title')}>
            <FigureItem to={base + agentInboxLink('attending')} label={t('agent.studio.today.attending', { count: d.attending })} value={formatNumber(d.attending, workspace.locale)} />
            <FigureItem
                to={base + agentInboxLink('waiting')}
                label={t('agent.studio.today.waiting', { count: d.waiting })}
                value={formatNumber(d.waiting, workspace.locale)}
                tone={d.waiting > 0 ? 'warning' : undefined}
            />
            <FigureItem
                to={base + agentInboxLink('sales')}
                label={t('agent.studio.today.sold', { count: d.sold.orders })}
                value={formatMoney(d.sold.revenue, d.sold.currency || workspace.currency, workspace.locale)}
            />
        </FigureStrip>
    );
}

/** Qué hace el agente (0.10.0): solo la primera vez, con `TodayOrIntro`. */
export function AgentIntro({ store, byChat = false }: { store: boolean; byChat?: boolean }) {
    const { t } = useTranslation();
    return (
        <>
            <p className="igr:max-w-prose igr:text-body igr:text-muted-foreground">{t(byChat ? 'agent.page.whatByChat' : store ? 'agent.page.what' : 'agent.page.whatServices')}</p>
            <ul className="igr:mt-3 igr:space-y-1.5 igr:text-support">
                {(['answers', byChat ? 'tells' : store ? 'sells' : 'books', 'handoff'] as const).map((k) => (
                    <li key={k} className="igr:flex igr:gap-2">
                        <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                        <span>{t(`agent.page.does.${k}`)}</span>
                    </li>
                ))}
            </ul>
        </>
    );
}
