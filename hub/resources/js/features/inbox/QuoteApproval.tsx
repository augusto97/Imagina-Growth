import { ExternalLink, RotateCcw, Trash2 } from 'lucide-react';
import { type ReactNode, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { MoneyInput } from '@/components/ui/money-input';
import { TOUCH_LINE } from '@/components/ui/touch';
import { quoteTotals } from '@/features/sales-quotes/totals';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import type { QuoteCard } from './types';

/*
 * La cotización que armó la IA, dentro de «La IA pide permiso» (0.92.0, docs/diseno/venta-en-el-chat.md §2.5): lo que va a ver el cliente,
 * renglón por renglón, y en «Cambiar algo» la cantidad y el precio de cada uno con el total al día. Lo que se manda es lo que se ve.
 */

/** «2 × $189.900», o «2 m² × $30.000». */
function each(line: QuoteCard['lines'][number], currency: string, locale: string): string {
    const many = [formatNumber(Number(line.quantity), locale), line.unit].filter(Boolean).join(' ');
    return line.price === null ? many : `${many} × ${formatMoney(line.price, currency, locale)}`;
}

/** Por qué la tiene que ver alguien, lo especial que pidió y si cambia una que ya tiene. */
export function QuoteWhy({ card }: { card: QuoteCard }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (card.was === null && card.note === null && card.review.length === 0) return null;
    return (
        <div className="igr:mt-1.5 igr:space-y-1 igr:text-support igr:break-words">
            {card.was !== null ? <p>{t('inbox.approval.quote.was', { number: card.was.number, total: formatMoney(card.was.total, card.currency, workspace.locale) })}</p> : null}
            {card.note !== null ? (
                <p>
                    <span className="igr:text-muted-foreground">{t('inbox.approval.quote.note')}</span> «{card.note}»
                </p>
            ) : null}
            {card.review.map((why) => (
                <p key={why} className="igr:font-medium igr:text-warning">
                    {why}
                </p>
            ))}
        </div>
    );
}

/** Lo que lleva, lo que suma y hasta cuándo vale. */
export function QuoteLook({ card }: { card: QuoteCard }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (value: string) => formatMoney(value, card.currency, workspace.locale);
    return (
        <div className="igr:mt-2 igr:rounded-lg igr:border igr:bg-card igr:px-3 igr:py-2">
            <ul aria-label={t('inbox.approval.quote.lines')} className="igr:divide-y">
                {card.lines.map((line, n) => (
                    <li key={n} className="igr:flex igr:items-baseline igr:gap-3 igr:py-1.5 igr:first:pt-0">
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:text-support igr:font-medium igr:break-words">
                                {line.name}
                                {line.optional ? <span className="igr:font-normal igr:text-muted-foreground"> · {t(line.chosen ? 'inbox.approval.quote.optionalOn' : 'inbox.approval.quote.optional')}</span> : null}
                            </p>
                            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{each(line, card.currency, workspace.locale)}</p>
                        </div>
                        {line.amount !== null ? (
                            <p className="igr:shrink-0 igr:text-support igr:font-medium igr:tabular-nums">{money(line.amount)}</p>
                        ) : (
                            <p className="igr:shrink-0 igr:text-support igr:font-medium igr:text-warning">{t('inbox.approval.quote.noPrice')}</p>
                        )}
                    </li>
                ))}
            </ul>
            <Sum card={card} total={card.total} tax={card.tax} deposit={card.deposit} missing={card.missing} />
            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('inbox.approval.quote.until', { day: formatDate(card.valid_until, workspace.locale) })}</p>
        </div>
    );
}

function Sum({ card, total, tax, deposit, missing }: { card: QuoteCard; total: string; tax: string; deposit: string; missing: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (value: string) => formatMoney(value, card.currency, workspace.locale);
    return (
        <div className="igr:border-t igr:pt-1.5">
            <p className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:font-semibold">
                <span className="igr:text-support">{t('inbox.approval.quote.total')}</span>
                <span className="igr:text-body igr:tabular-nums">{missing > 0 ? t('inbox.approval.quote.missing', { count: missing }) : money(total)}</span>
            </p>
            {Number(tax) > 0 && missing === 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.approval.quote.tax', { amount: money(tax) })}</p> : null}
            {Number(deposit) > 0 && missing === 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.approval.quote.deposit', { amount: money(deposit) })}</p> : null}
        </div>
    );
}

/**
 * Cantidad y precio de cada renglón. Quitar uno es ponerlo en cero: así lo entiende el hub, y se puede volver a poner.
 * `typed`: lo escrito, por campo (`quantity:0`, `price:0`), como en las demás tarjetas.
 */
export function QuoteChange({
    card,
    typed,
    wrong,
    busy,
    onType,
    children,
}: {
    card: QuoteCard;
    typed: Record<string, string>;
    wrong: { field: string | null; message: string } | null;
    busy: boolean;
    onType: (field: string, value: string) => void;
    /** Hasta cuándo vale. */
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const now = card.lines.map((line, n) => {
        const quantity = typed[`quantity:${n}`] ?? line.quantity;
        const price = typed[`price:${n}`] ?? line.price ?? '';
        return { ...line, quantity, price: price.trim() === '' ? null : price, out: quantity.trim() !== '' && Number(quantity) === 0 };
    });
    const totals = quoteTotals(now.map((l) => (l.out ? { ...l, price: '0' } : l)), { currency: card.currency, ...card.terms });
    const first = now.findIndex((l) => l.price === null && !l.out);
    return (
        <>
            <ul aria-label={t('inbox.approval.quote.lines')} className="igr:space-y-3">
                {now.map((line, n) => {
                    const lineId = `${id}-${n}`;
                    const at = [`quantity:${n}`, `price:${n}`] as const;
                    const error = wrong?.field === at[0] || wrong?.field === at[1] ? wrong : null;
                    const errorId = `${lineId}-error`;
                    const bad = (field: string) => (error?.field === field ? { 'aria-invalid': true, 'aria-describedby': errorId } : {});
                    return (
                        <li key={n} className="igr:space-y-1">
                            <div className="igr:flex igr:items-center igr:gap-2">
                                <p className={cn('igr:min-w-0 igr:flex-1 igr:text-support igr:font-medium igr:break-words', line.out && 'igr:text-muted-foreground igr:line-through')}>
                                    {line.name}
                                    {line.unit !== null ? <span className="igr:font-normal igr:text-muted-foreground"> ({line.unit})</span> : null}
                                </p>
                                {line.out ? (
                                    <Button type="button" size="sm" variant="ghost" disabled={busy} aria-label={t('inbox.approval.quote.putBackLabel', { name: line.name })} onClick={() => onType(at[0], card.lines[n]?.quantity ?? '1')}>
                                        <RotateCcw aria-hidden />
                                        {t('inbox.approval.quote.putBack')}
                                    </Button>
                                ) : card.lines.length > 1 ? (
                                    <Button type="button" size="icon" variant="ghost" className="igr:size-8" disabled={busy} title={t('inbox.approval.quote.remove')} aria-label={t('inbox.approval.quote.removeLabel', { name: line.name })} onClick={() => onType(at[0], '0')}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                ) : null}
                            </div>
                            {line.out ? null : (
                                <div className="igr:grid igr:grid-cols-[4.5rem_minmax(0,1fr)_auto] igr:items-start igr:gap-x-2 igr:md:grid-cols-[6rem_12rem_minmax(0,1fr)]">
                                    <div>
                                        <label htmlFor={`${lineId}-q`} className="igr:text-caption igr:text-muted-foreground">
                                            {t('inbox.approval.quote.quantity')}
                                        </label>
                                        <MoneyInput
                                            id={`${lineId}-q`}
                                            aria-label={t('inbox.approval.quote.quantityOf', { name: line.name })}
                                            currency={null}
                                            locale={workspace.locale}
                                            value={line.quantity}
                                            readOnly={busy}
                                            className="igr:pointer-coarse:h-10"
                                            onValueChange={(v) => onType(at[0], v)}
                                            {...bad(at[0])}
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor={`${lineId}-p`} className="igr:text-caption igr:text-muted-foreground">
                                            {t('inbox.approval.quote.price')}
                                        </label>
                                        <MoneyInput
                                            id={`${lineId}-p`}
                                            aria-label={t('inbox.approval.quote.priceOf', { name: line.name })}
                                            data-first={n === first || undefined}
                                            currency={card.currency}
                                            locale={workspace.locale}
                                            value={line.price ?? ''}
                                            readOnly={busy}
                                            className="igr:pointer-coarse:h-10"
                                            onValueChange={(v) => onType(at[1], v)}
                                            {...bad(at[1])}
                                        />
                                    </div>
                                    <p className="igr:pt-7 igr:text-right igr:text-support igr:font-medium igr:tabular-nums">{totals.lines[n]?.net != null ? formatMoney(totals.lines[n].net, card.currency, workspace.locale) : '—'}</p>
                                </div>
                            )}
                            {error !== null ? (
                                <p id={errorId} role="alert" className="igr:text-caption igr:font-medium igr:text-destructive">
                                    {error.message}
                                </p>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <div aria-live="polite">
                <Sum card={card} total={totals.total} tax={totals.tax} deposit={totals.deposit} missing={totals.missing} />
            </div>
            {children}
            {card.path !== null ? (
                <p className="igr:text-caption igr:text-muted-foreground">
                    {t('inbox.approval.quote.more')}{' '}
                    <Link to={`/w/${workspace.id}/${card.path}`} className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)}>
                        {t('inbox.approval.quote.open')}
                        <ExternalLink className="igr:size-3" aria-hidden />
                    </Link>
                </p>
            ) : null}
        </>
    );
}
