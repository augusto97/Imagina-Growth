import { ChevronDown, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { SIDE_ACTION, SideSection } from '@/components/ui/side-section';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { useContactQuotes } from './api';
import { useQuoteSheet } from './open';
import { QuickActions, QuoteLink } from './QuoteLine';
import { StateBadge } from './StateText';
import type { QuoteFor, QuoteRow } from './types';

/** Cuántas de las que ya no se mueven se ven sin pedirlas. */
const OLDER = 1;

/**
 * Las cotizaciones de una persona, en su lead y en su perfil (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): las que todavía piden algo, con lo que
 * sigue, y las de antes plegadas. Si nunca se le ha cotizado, no aparece: para empezar está «Cotizar», arriba. `framed` la pone en una tarjeta.
 */
export function QuotesSection({ contact, target, framed = false }: { contact: string; target: QuoteFor; framed?: boolean }) {
    const { workspace } = useWorkspace();
    const allowed = useCan('useLeads');
    const quotes = useContactQuotes(workspace.id, allowed ? contact : null).data;
    if (quotes === undefined || quotes.data.length === 0) return null;
    const live = quotes.live.map((q) => q.id);
    const body = <Quotes live={quotes.live} older={quotes.data.filter((q) => !live.includes(q.id))} target={target} />;
    return framed ? <Card className="igr:p-4 igr:sm:p-5">{body}</Card> : body;
}

/** Lo mismo al lado del chat, con lo que ya trajo el perfil: la franja de arriba muestra las que piden algo. */
export function QuotesHistory({ quotes, target }: { quotes: QuoteRow[] | undefined; target: QuoteFor }) {
    if (quotes === undefined || quotes.length === 0) return null;
    return <Quotes live={[]} older={quotes} target={target} />;
}

function Quotes({ live, older, target }: { live: QuoteRow[]; older: QuoteRow[]; target: QuoteFor }) {
    const { t } = useTranslation();
    const sheet = useQuoteSheet();
    const [all, setAll] = useState(false);
    const seen = live.length > 0 ? 0 : OLDER;
    const hidden = older.length - seen;
    return (
        <SideSection
            title={t('quoteStrip.title')}
            data-testid="quotes-section"
            action={
                <Button type="button" variant="ghost" size="sm" className={SIDE_ACTION} onClick={() => sheet.start(target)}>
                    <Plus aria-hidden />
                    {t('quoteStrip.quote')}
                </Button>
            }
        >
            <ul className="igr:divide-y">
                {live.map((q) => (
                    <Line key={q.id} quote={q} actions />
                ))}
                {older.slice(0, all ? undefined : seen).map((q) => (
                    <Line key={q.id} quote={q} />
                ))}
            </ul>
            {hidden > 0 ? (
                <Button type="button" variant="link" size="sm" className="igr:h-8 igr:px-0 igr:text-caption igr:pointer-coarse:h-10" aria-expanded={all} onClick={() => setAll(!all)}>
                    {all ? t('quoteStrip.less') : t('quoteStrip.older', { count: hidden })}
                    <ChevronDown className={cn('igr:transition-transform', all && 'igr:rotate-180')} aria-hidden />
                </Button>
            ) : null}
        </SideSection>
    );
}

/** Una: se toca en cualquier parte para abrirla y, si pide algo, trae el botón. */
function Line({ quote: q, actions = false }: { quote: QuoteRow; actions?: boolean }) {
    const { workspace } = useWorkspace();
    return (
        <li className="igr:relative igr:py-2.5 igr:text-support igr:first:pt-0.5 igr:last:pb-0">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                <QuoteLink quote={q} className="igr:min-w-0 igr:font-medium igr:break-words igr:underline-offset-4 igr:after:absolute igr:after:inset-0 igr:hover:underline">
                    {q.name}
                </QuoteLink>
                <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">{formatMoney(q.total, q.currency, workspace.locale)}</span>
            </div>
            <div className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                <StateBadge quote={q} />
            </div>
            {actions ? (
                <div className="igr:relative igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5 igr:empty:hidden">
                    <QuickActions quote={q} />
                </div>
            ) : null}
        </li>
    );
}
