import { Lightbulb, RefreshCw, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { SIDE_ACTION, SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { TemperatureTag } from '@/features/leads/TemperatureTag';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { type HighlightFormat, type HighlightKey, type HighlightTone, chatHighlights, emptyKey, hasHighlights, highlightView, recapView, temperatureOf } from './highlights';
import { type HighlightsSource, useContactRecap, useHighlights, useRegenerateRecap } from './highlightsApi';

const NO_OMIT: readonly HighlightKey[] = [];

const TONE: Record<HighlightTone, string> = {
    default: 'igr:text-foreground',
    success: 'igr:text-success',
    warning: 'igr:text-warning',
    danger: 'igr:text-destructive',
};

/**
 * «Destacados» (0.19.0): un resumen de 3 líneas (quién es, cómo va, qué sigue) con «Regenerar» y seis datos que importan
 * para atenderlo, iguales en el perfil del contacto y al lado del chat. Las cifras vienen calculadas del hub; la IA solo
 * redacta el resumen con ellas; sin IA quedan los datos y una línea con lo que conviene hacer (`recapView`). `omit`
 * (0.59.0) quita datos que la pantalla ya muestra en otra tarjeta: en el perfil, «Su proceso» ya dice en qué va, cuánto
 * vale y qué tan interesado está.
 */
export function HighlightsCard({ source, compact = false, omit = NO_OMIT }: { source: HighlightsSource; compact?: boolean; omit?: readonly HighlightKey[] | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const highlights = useHighlights(workspace.id, source);
    const recap = useContactRecap(workspace.id, source);
    const regenerate = useRegenerateRecap(workspace.id, source);
    const format: HighlightFormat = {
        money: (amount) => formatMoney(amount, workspace.currency, workspace.locale),
        date: (iso) => formatDate(iso, workspace.locale, workspace.timezone),
        dateTime: (iso) => formatDateTime(iso, workspace.locale, workspace.timezone),
        channel: (channel) => t(`contacts.channels.${channel}`, { defaultValue: channel }),
    };
    const all = (highlights.data?.items ?? []).filter((item) => !omit.includes(item.key));
    const items = compact ? chatHighlights(all, format) : all;
    const { lines, next } = recapView(recap.data, items.some((item) => item.value !== null));
    const byAi = recap.data?.source === 'ai';

    const summary = (
        <div aria-live="polite">
            {recap.isPending ? (
                <div className="igr:space-y-2 igr:py-0.5">
                    <Skeleton className="igr:h-3 igr:w-11/12" />
                    <Skeleton className="igr:h-3 igr:w-10/12" />
                    <Skeleton className="igr:h-3 igr:w-8/12" />
                </div>
            ) : next ? (
                <p className={cn('igr:flex igr:gap-2 igr:text-foreground', compact ? 'igr:text-support' : 'igr:text-body')}>
                    <Lightbulb aria-hidden className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" />
                    <span className="igr:min-w-0">{next}</span>
                </p>
            ) : lines.length > 0 ? (
                <>
                    <ul className={cn('igr:space-y-1.5 igr:text-foreground', compact ? 'igr:text-support' : 'igr:text-body')}>
                        {lines.map((line, i) => (
                            <li key={i} className="igr:flex igr:gap-2">
                                <span aria-hidden className="igr:mt-[0.55em] igr:size-1 igr:shrink-0 igr:rounded-full igr:bg-muted-foreground/50" />
                                <span className="igr:min-w-0">{line}</span>
                            </li>
                        ))}
                    </ul>
                    {/* Quién lo escribió, en una línea callada y solo cuando fue la IA. */}
                    {byAi ? (
                        <p className="igr:mt-2 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                            <Sparkles aria-hidden className="igr:size-3 igr:text-ai-icon" />
                            {t('contacts.highlights.byAi')}
                        </p>
                    ) : null}
                </>
            ) : (
                <p className="igr:text-support igr:text-muted-foreground">{t('contacts.highlights.noRecap')}</p>
            )}
        </div>
    );

    // Sin IA, pedir otra versión daría lo mismo: el botón no va.
    const regenerateButton =
        recap.data?.ai === false ? null : (
            <Button
                size="sm"
                variant="ghost"
                className={SIDE_ACTION}
                loading={regenerate.isPending}
                disabled={recap.isPending || regenerate.isPending}
                onClick={() => regenerate.mutate(undefined, { onError: (e) => toast.error(errorMessage(e, t)) })}
            >
                {recap.data && !byAi ? <Sparkles aria-hidden className="igr:size-3.5" /> : <RefreshCw aria-hidden className="igr:size-3.5" />}
                {t(recap.data && !byAi ? 'contacts.highlights.summarize' : 'contacts.highlights.regenerate')}
            </Button>
        );

    const facts = blockedByError(highlights) ? (
        <p className="igr:text-support igr:text-muted-foreground">{t('contacts.highlights.error')}</p>
    ) : (
        <dl className={cn('igr:grid igr:grid-cols-2 igr:gap-x-4', compact ? 'igr:gap-y-3' : 'igr:gap-y-4 igr:sm:grid-cols-3 igr:lg:grid-cols-2')}>
            {highlights.isPending
                ? Array.from({ length: Math.max(2, 6 - omit.length) }, (_, i) => (
                      <div key={i} className="igr:space-y-1.5">
                          <Skeleton className="igr:h-2.5 igr:w-16" />
                          <Skeleton className="igr:h-3.5 igr:w-24" />
                      </div>
                  ))
                : items.map((item) => {
                      const view = highlightView(item, format);
                      const temperature = temperatureOf(item);
                      return (
                          <div key={item.key} className="igr:min-w-0">
                              <dt className="igr:truncate igr:text-caption igr:text-muted-foreground">{t(`contacts.highlights.labels.${item.key}`)}</dt>
                              <dd className={cn('igr:mt-0.5 igr:text-support igr:text-balance igr:break-words', view.text ? cn('igr:font-medium', TONE[view.tone]) : 'igr:text-muted-foreground')}>
                                  {!view.text ? (
                                      t(emptyKey(item))
                                  ) : temperature ? (
                                      <TemperatureTag value={temperature}>{t(`contacts.highlights.values.${view.text}`, view.values)}</TemperatureTag>
                                  ) : (
                                      t(`contacts.highlights.values.${view.text}`, view.values)
                                  )}
                              </dd>
                          </div>
                      );
                  })}
        </dl>
    );
    const emptyHelp = !highlights.isPending && !hasHighlights(highlights.data) ? <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('contacts.highlights.emptyHelp')}</p> : null;

    if (compact) {
        return (
            <SideSection title={t('contacts.highlights.title')} titleId={`highlights-${source.id}`} action={regenerateButton}>
                {summary}
                {highlights.data && items.length === 0 ? null : <div className="igr:mt-4">{facts}</div>}
                {emptyHelp}
            </SideSection>
        );
    }
    return (
        <Card>
            <CardHeading title={t('contacts.highlights.title')} action={regenerateButton} className="igr:pb-2 igr:sm:pb-2" />
            <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">{summary}</div>
            <div className="igr:border-t igr:p-4 igr:sm:p-5">
                {facts}
                {emptyHelp}
            </div>
        </Card>
    );
}
