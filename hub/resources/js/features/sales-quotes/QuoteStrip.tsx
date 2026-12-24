import { ChevronDown, FileText } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { QuickActions, QuoteLink } from './QuoteLine';
import { amountOf } from './state';
import { StateText } from './StateText';
import type { QuoteRow, QuoteState } from './types';

/** El color dice algo solo cuando importa: ya dijo que sí o se le pasó la fecha. */
const ICON_TONE: Partial<Record<QuoteState, string>> = { accepted: 'igr:text-success', expired: 'igr:text-warning', declined: 'igr:text-muted-foreground', draft: 'igr:text-muted-foreground' };

/**
 * La franja de las cotizaciones en el chat (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): en qué va la que más importa y qué sigue. Con varias, las
 * demás se despliegan. Las trae el detalle del chat: no pide nada, y el editor se baja solo al abrir una.
 */
export function QuoteStrip({ quotes }: { quotes: QuoteRow[] | undefined }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    const [first, ...rest] = quotes ?? [];
    if (first === undefined) return null;
    return (
        <section aria-label={t('quoteStrip.title')} className="igr:@container igr:shrink-0 igr:border-b igr:bg-muted/40" data-testid="quote-strip">
            <ul className={cn('igr:divide-y', all && 'igr:max-h-[40vh] igr:overflow-y-auto')}>
                {(all ? [first, ...rest] : [first]).map((q) => (
                    <li key={q.id} className="igr:flex igr:min-h-9 igr:items-center igr:gap-1.5 igr:px-3 igr:py-1 igr:md:px-4">
                        <FileText className={cn('igr:size-4 igr:shrink-0', ICON_TONE[q.state] ?? 'igr:text-primary')} aria-hidden />
                        <Summary quote={q} />
                        {q === first && rest.length > 0 ? (
                            <button
                                type="button"
                                aria-expanded={all}
                                onClick={() => setAll(!all)}
                                className="igr:inline-flex igr:h-7 igr:shrink-0 igr:items-center igr:gap-0.5 igr:rounded-md igr:px-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:h-10"
                            >
                                {all ? t('quoteStrip.less') : t('quoteStrip.more', { count: rest.length })}
                                <ChevronDown className={cn('igr:size-3.5 igr:transition-transform', all && 'igr:rotate-180')} aria-hidden />
                            </button>
                        ) : null}
                        <QuickActions quote={q} className="igr:h-7 igr:px-2.5 igr:text-caption igr:[&_svg]:size-3.5 igr:@max-md:[&_svg]:hidden" second="igr:@max-2xl:hidden" />
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** «Pintura de la casa · $3.400.000 · La abrió hace 10 minutos». En un chat angosto, en qué va baja a un segundo renglón en vez de cortarse. */
function Summary({ quote: q }: { quote: QuoteRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const amount = amountOf(q, workspace.locale);
    return (
        <QuoteLink quote={q} className="igr:group igr:min-w-0 igr:flex-1 igr:py-1 igr:text-support">
            <span className="igr:sr-only">{t('quoteStrip.do.view')} </span>
            <span className="igr:flex igr:min-w-0 igr:flex-col igr:@lg:flex-row igr:@lg:gap-x-1.5">
                <span className="igr:flex igr:min-w-0 igr:gap-x-1.5">
                    <span className="igr:min-w-0 igr:truncate igr:font-medium igr:text-foreground igr:underline-offset-4 igr:group-hover:underline">{q.name}</span>
                    {amount !== null ? (
                        <span className="igr:shrink-0 igr:tabular-nums">
                            <span aria-hidden>· </span>
                            {amount}
                        </span>
                    ) : null}
                </span>
                <span className="igr:min-w-0 igr:truncate igr:text-muted-foreground igr:@max-lg:text-caption">
                    <span aria-hidden className="igr:hidden igr:@lg:inline">
                        ·{' '}
                    </span>
                    <StateText quote={q} />
                </span>
            </span>
        </QuoteLink>
    );
}
