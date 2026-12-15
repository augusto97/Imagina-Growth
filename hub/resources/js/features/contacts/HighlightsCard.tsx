import { RefreshCw, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { type HighlightFormat, type HighlightKey, type HighlightTone, emptyKey, hasHighlights, highlightView } from './highlights';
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
 * redacta el resumen con ellas (y si no puede, sale con plantilla). `omit` (0.59.0) quita datos que la pantalla ya
 * muestra en otra tarjeta: en el perfil, «Su proceso» ya dice en qué va, cuánto vale y qué tan interesado está.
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
    const items = (highlights.data?.items ?? []).filter((item) => !omit.includes(item.key));
    const lines = recap.data?.lines.filter((l) => l.trim() !== '') ?? [];

    const body = (
        <>
            <div className={cn('igr:rounded-lg igr:bg-brand-soft/50 igr:px-3 igr:py-2.5', compact ? 'igr:text-xs' : 'igr:text-support')} aria-live="polite">
                {recap.isPending ? (
                    <div className="igr:space-y-1.5">
                        <Skeleton className="igr:h-3 igr:w-11/12" />
                        <Skeleton className="igr:h-3 igr:w-10/12" />
                        <Skeleton className="igr:h-3 igr:w-8/12" />
                    </div>
                ) : lines.length > 0 ? (
                    <ul className="igr:space-y-1 igr:leading-snug igr:text-foreground">
                        {lines.map((line, i) => (
                            <li key={i} className="igr:flex igr:gap-1.5">
                                <span aria-hidden className="igr:mt-[0.45em] igr:size-1 igr:shrink-0 igr:rounded-full igr:bg-primary/60" />
                                <span>{line}</span>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="igr:text-muted-foreground">{t('contacts.highlights.noRecap')}</p>
                )}
                <div className="igr:mt-1.5 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-[11px] igr:text-muted-foreground">
                    <span>{recap.data?.source === 'fallback' ? t('contacts.highlights.withoutAi') : recap.data ? t('contacts.highlights.byAi') : ''}</span>
                    <Button
                        size="sm"
                        variant="ghost"
                        className="igr:-mr-1.5 igr:h-6 igr:px-1.5 igr:text-[11px]"
                        loading={regenerate.isPending}
                        disabled={recap.isPending}
                        onClick={() => regenerate.mutate(undefined, { onError: (e) => toast.error(errorMessage(e, t)) })}
                    >
                        <RefreshCw aria-hidden className="igr:size-3" />
                        {t('contacts.highlights.regenerate')}
                    </Button>
                </div>
            </div>
            {highlights.isError ? (
                <p className="igr:mt-2 igr:text-xs igr:text-muted-foreground">{t('contacts.highlights.error')}</p>
            ) : (
                <dl className={cn('igr:mt-3 igr:grid igr:grid-cols-2 igr:gap-x-3', compact ? 'igr:gap-y-2.5' : 'igr:gap-y-3 igr:sm:grid-cols-3 igr:lg:grid-cols-2')}>
                    {highlights.isPending
                        ? Array.from({ length: Math.max(2, 6 - omit.length) }, (_, i) => (
                              <div key={i} className="igr:space-y-1">
                                  <Skeleton className="igr:h-2.5 igr:w-16" />
                                  <Skeleton className="igr:h-3.5 igr:w-24" />
                              </div>
                          ))
                        : items.map((item) => {
                              const view = highlightView(item, format);
                              return (
                                  <div key={item.key} className="igr:min-w-0">
                                      <dt className="igr:truncate igr:text-[11px] igr:text-muted-foreground">{t(`contacts.highlights.labels.${item.key}`)}</dt>
                                      <dd className={cn('igr:mt-0.5 igr:font-medium igr:break-words', compact ? 'igr:text-xs' : 'igr:text-support', view.text ? TONE[view.tone] : 'igr:text-muted-foreground igr:font-normal')}>
                                          {view.text ? t(`contacts.highlights.values.${view.text}`, view.values) : t(emptyKey(item))}
                                      </dd>
                                  </div>
                              );
                          })}
                </dl>
            )}
            {!highlights.isPending && !hasHighlights(highlights.data) ? <p className="igr:mt-2 igr:text-[11px] igr:text-muted-foreground">{t('contacts.highlights.emptyHelp')}</p> : null}
        </>
    );

    if (compact) {
        return (
            <section aria-labelledby={`highlights-${source.id}`}>
                <h3 id={`highlights-${source.id}`} className="igr:mb-1.5 igr:flex igr:items-center igr:gap-1.5 igr:text-[11px] igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">
                    <Sparkles className="igr:size-3 igr:text-primary" aria-hidden />
                    {t('contacts.highlights.title')}
                </h3>
                {body}
            </section>
        );
    }
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:flex igr:items-center igr:gap-1.5">
                    <Sparkles className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('contacts.highlights.title')}
                </CardTitle>
            </CardHeader>
            <CardContent>{body}</CardContent>
        </Card>
    );
}
