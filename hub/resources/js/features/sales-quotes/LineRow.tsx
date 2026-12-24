import { Check, ChevronDown, ChevronUp, Copy, GripVertical, MoreHorizontal, Percent, Text, Trash2 } from 'lucide-react';
import { memo, type PointerEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { isBlank, MAX_UNIT } from './form';
import { ItemField } from './ItemField';
import { ChosenField, DetailField, DiscountField, hasNotes, LineNotes, type LineProps, useLineFields } from './lineParts';
import { NumberCell } from './NumberCell';
import { isNumber, shown } from './numbers';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Las columnas: asa, qué es, cantidad, unidad, precio, descuento, valor y menú. */
export const ROW_GRID = 'igr:grid igr:grid-cols-[1.25rem_minmax(0,1fr)_5rem_4.75rem_8rem_6.75rem_7.5rem_2.25rem] igr:gap-x-2';

/** Un renglón en el computador: una fila que se llena con el teclado (las teclas las atiende `LinesEditor`). */
export const LineRow = memo(function LineRow({ line, at, count, net, currency, rate, wrong, server, told, acts, handle }: LineProps & { handle: { onPointerDown: (e: PointerEvent<HTMLElement>) => void } }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const notes = useId();
    const { quantity, price, tax, money } = useLineFields({ line, currency, acts });
    const [detail, setDetail] = useState(line.detail !== '');
    const n = at + 1;
    const blank = isBlank(line);
    const noted = hasNotes({ line, wrong, server, told });
    const mark = (field: 'name' | 'quantity' | 'price' | 'discount' | 'tax_rate', label: string) => ({
        'aria-label': t(`salesQuotes.line.of.${label}`, { n }),
        'aria-invalid': wrong?.[field] !== undefined || server?.[field] !== undefined ? (true as const) : undefined,
        'aria-describedby': noted ? notes : undefined,
    });
    return (
        <li
            data-line={line.key}
            aria-label={t('salesQuotes.line.label', { n, name: line.name.trim() === '' ? t('salesQuotes.line.empty') : line.name })}
            className="igr:relative igr:rounded-lg igr:bg-popover igr:py-1 igr:transition-transform igr:duration-150 igr:data-dragged:z-10 igr:data-dragged:shadow-lg igr:data-dragged:transition-none"
        >
            <div className={cn(ROW_GRID, 'igr:items-start')}>
                <button
                    type="button"
                    tabIndex={-1}
                    aria-hidden
                    title={t('salesQuotes.line.drag')}
                    className="igr:flex igr:h-9 igr:cursor-grab igr:touch-none igr:items-center igr:justify-center igr:rounded igr:text-muted-foreground/60 igr:hover:text-foreground igr:active:cursor-grabbing"
                    {...handle}
                >
                    <GripVertical className="igr:size-4" />
                </button>
                <ItemField
                    line={line}
                    currency={currency}
                    {...mark('name', 'name')}
                    placeholder={at === 0 ? t('salesQuotes.line.placeholder') : t('salesQuotes.line.placeholderNext')}
                    onPatch={(patch) => acts.patch(line.key, patch)}
                    onPicked={() => acts.goTo(line.key, 'quantity')}
                    onPasteRows={(text) => acts.paste(line.key, text)}
                />
                <NumberCell {...quantity} {...mark('quantity', 'quantity')} data-col="quantity" />
                <Input
                    data-col="unit"
                    maxLength={MAX_UNIT}
                    autoComplete="off"
                    value={line.unit}
                    aria-label={t('salesQuotes.line.of.unit', { n })}
                    placeholder={t('salesQuotes.line.unitPlaceholder')}
                    onChange={(e) => acts.patch(line.key, { unit: e.target.value })}
                />
                <NumberCell {...price} {...mark('price', 'price')} data-col="price" placeholder={blank ? '' : t('salesQuotes.line.pricePlaceholder')} className={line.price === '' && !blank ? 'igr:border-warning-line igr:bg-warning-soft' : undefined} />
                <DiscountField line={line} currency={currency} acts={acts} marks={mark('discount', 'discount')} />
                <p className={cn('igr:flex igr:h-9 igr:items-center igr:justify-end igr:text-support igr:font-medium igr:tabular-nums igr:pointer-coarse:h-10', line.optional && !line.chosen && 'igr:font-normal igr:text-muted-foreground')}>
                    {blank || net === null ? <span className="igr:text-muted-foreground">—</span> : money(net)}
                </p>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button type="button" variant="ghost" size="icon" aria-label={t('salesQuotes.line.more', { n })}>
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="igr:w-64">
                        {detail ? null : (
                            <DropdownMenuItem
                                onSelect={() => {
                                    setDetail(true);
                                    acts.goTo(line.key, 'detail');
                                }}
                            >
                                <Text aria-hidden />
                                {t('salesQuotes.line.addDetail')}
                            </DropdownMenuItem>
                        )}
                        <DropdownMenuItem onSelect={() => acts.patch(line.key, { optional: !line.optional, chosen: false })}>
                            {line.optional ? <Check aria-hidden /> : <span className="igr:size-4" aria-hidden />}
                            <span>
                                {t('salesQuotes.line.optional')}
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('salesQuotes.line.optionalHelp')}</span>
                            </span>
                        </DropdownMenuItem>
                        {rate === null ? null : (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel>{t('salesQuotes.line.tax')}</DropdownMenuLabel>
                                <DropdownMenuItem onSelect={() => acts.patch(line.key, { tax_rate: null })}>
                                    {line.tax_rate === null ? <Check aria-hidden /> : <span className="igr:size-4" aria-hidden />}
                                    {isNumber(rate) ? t('salesQuotes.line.taxSame', { rate: shown(rate, workspace.locale, 2) }) : t('salesQuotes.line.taxSameNone')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => acts.patch(line.key, { tax_rate: '0' })}>
                                    {line.tax_rate === '0' ? <Check aria-hidden /> : <span className="igr:size-4" aria-hidden />}
                                    {t('salesQuotes.line.taxNone')}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => {
                                        if (line.tax_rate === null || line.tax_rate === '0') acts.patch(line.key, { tax_rate: '' });
                                        acts.goTo(line.key, 'tax');
                                    }}
                                >
                                    <Percent aria-hidden />
                                    {t('salesQuotes.line.taxOther')}
                                </DropdownMenuItem>
                            </>
                        )}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => acts.copy(line.key)}>
                            <Copy aria-hidden />
                            {t('salesQuotes.line.copy')}
                        </DropdownMenuItem>
                        <DropdownMenuItem disabled={at === 0} onSelect={() => acts.move(line.key, at - 1)}>
                            <ChevronUp aria-hidden />
                            {t('salesQuotes.line.up')}
                        </DropdownMenuItem>
                        <DropdownMenuItem disabled={n === count} onSelect={() => acts.move(line.key, at + 1)}>
                            <ChevronDown aria-hidden />
                            {t('salesQuotes.line.down')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => acts.remove(line.key)}>
                            <Trash2 aria-hidden />
                            {t('salesQuotes.line.remove')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            {detail || noted || line.optional || (rate !== null && line.tax_rate !== null) ? (
                <div className="igr:mt-1 igr:ml-7 igr:space-y-1.5 igr:pr-11">
                    {detail ? <DetailField line={line} acts={acts} marks={{ 'aria-label': t('salesQuotes.line.of.detail', { n }) }} /> : null}
                    {line.optional || (rate !== null && line.tax_rate !== null) ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                            {line.optional ? (
                                <span className="igr:inline-flex igr:items-center igr:gap-3">
                                    <span className="igr:font-medium igr:text-foreground">{t('salesQuotes.line.optional')}</span>
                                    <ChosenField line={line} acts={acts} />
                                </span>
                            ) : null}
                            {rate !== null && line.tax_rate !== null ? (
                                line.tax_rate === '0' ? (
                                    <span>{t('salesQuotes.line.taxNoneNote')}</span>
                                ) : (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        {t('salesQuotes.line.taxOf')}
                                        <NumberCell {...tax} {...mark('tax_rate', 'tax')} data-col="tax" className="igr:h-7 igr:w-16 igr:text-support" />%
                                    </span>
                                )
                            ) : null}
                        </div>
                    ) : null}
                    {noted ? <LineNotes id={notes} line={line} currency={currency} wrong={wrong} server={server} told={told} acts={acts} /> : null}
                </div>
            ) : null}
        </li>
    );
});
