import { ChevronDown, ChevronUp, Copy, Minus, Plus, Trash2 } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox, Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoreMenu } from '@/components/ui/more-menu';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useKeyboardInset } from '@/hooks/useKeyboardInset';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isBlank, MAX_UNIT } from './form';
import { ItemField } from './ItemField';
import { ChosenField, DetailField, DiscountField, LineNotes, type LineProps, useLineFields } from './lineParts';
import { NumberCell } from './NumberCell';
import { isNumber, shown } from './numbers';

/**
 * Un renglón en el celular, abierto abajo (0.92.0): lo que se toca queda al alcance del pulgar y los botones siguen a la vista con el teclado
 * abierto. Todo se aplica al momento: «Listo» solo la cierra, y «Otro renglón» sigue con el siguiente sin cerrarla.
 */
export function LineSheet({ onClose, onNext, ...props }: LineProps & { onClose: () => void; onNext: () => void }) {
    const { t } = useTranslation();
    const { line, at, count, net, currency, acts } = props;
    const { money } = useLineFields({ line, currency, acts });
    const inset = useKeyboardInset();
    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent
                side="bottom"
                dirty={false}
                style={inset > 0 ? { bottom: inset, maxHeight: `calc(100dvh - ${inset}px - 0.5rem)` } : undefined}
                onOpenAutoFocus={(e) => {
                    e.preventDefault();
                    const box = e.currentTarget as HTMLElement;
                    if (!box.contains(document.activeElement)) box.focus();
                }}
            >
                <SheetHeader className="igr:py-3">
                    <SheetTitle>{t('salesQuotes.line.numberOf', { n: at + 1, total: count })}</SheetTitle>
                    <SheetDescription className="igr:tabular-nums" aria-live="polite">
                        {net === null || isBlank(line) ? t('salesQuotes.line.noTotal') : money(net)}
                    </SheetDescription>
                </SheetHeader>
                <Fields key={line.key} {...props} onPasted={onClose} />
                <SheetFooter className="igr:flex-nowrap igr:items-center igr:justify-start">
                    <MoreMenu label={t('salesQuotes.line.more', { n: at + 1 })} align="start">
                        <DropdownMenuItem onSelect={() => acts.copy(line.key)}>
                            <Copy aria-hidden />
                            {t('salesQuotes.line.copy')}
                        </DropdownMenuItem>
                        <DropdownMenuItem disabled={at === 0} onSelect={() => acts.move(line.key, at - 1)}>
                            <ChevronUp aria-hidden />
                            {t('salesQuotes.line.up')}
                        </DropdownMenuItem>
                        <DropdownMenuItem disabled={at + 1 === count} onSelect={() => acts.move(line.key, at + 1)}>
                            <ChevronDown aria-hidden />
                            {t('salesQuotes.line.down')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => {
                                onClose();
                                acts.remove(line.key);
                            }}
                        >
                            <Trash2 aria-hidden />
                            {t('salesQuotes.line.remove')}
                        </DropdownMenuItem>
                    </MoreMenu>
                    <Button type="button" variant="outline" className="igr:ml-auto" onClick={onNext}>
                        <Plus aria-hidden />
                        {t('salesQuotes.line.another')}
                    </Button>
                    <Button type="button" onClick={onClose}>
                        {t('salesQuotes.line.done')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

function Fields({ line, currency, rate, wrong, server, told, acts, onPasted }: LineProps & { onPasted: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const notes = useId();
    const name = useId();
    const fields = useLineFields({ line, currency, acts });
    const [fresh] = useState(() => isBlank(line));
    // Lo que ya usa este renglón sale abierto.
    const [extras] = useState(() => line.detail !== '' || line.optional || line.tax_rate !== null);
    useEffect(() => {
        // Uno nuevo se empieza a escribir; en uno que ya está, el teclado no tapa nada hasta que se toque un campo.
        if (fresh) document.getElementById(name)?.focus();
    }, [fresh, name]);
    const wrongs = (field: 'name' | 'quantity' | 'price' | 'discount' | 'tax_rate') => (wrong?.[field] !== undefined || server?.[field] !== undefined ? (true as const) : undefined);
    const step = (by: number) => {
        const next = (isNumber(line.quantity) ? Number(line.quantity) : 0) + by;
        if (next > 0) acts.patch(line.key, { quantity: String(Math.round(next * 1000) / 1000) });
    };
    const taxKind = line.tax_rate === null ? 'same' : line.tax_rate === '0' ? 'none' : 'other';
    return (
        <SheetBody className="igr:space-y-4">
            <div className="igr:space-y-1.5">
                <Label htmlFor={name}>{t('salesQuotes.line.name')}</Label>
                <ItemField
                    id={name}
                    line={line}
                    currency={currency}
                    aria-invalid={wrongs('name')}
                    aria-describedby={notes}
                    placeholder={t('salesQuotes.line.placeholder')}
                    onPatch={(patch) => acts.patch(line.key, patch)}
                    onPasteRows={(text) => {
                        const taken = acts.paste(line.key, text);
                        if (taken) onPasted();
                        return taken;
                    }}
                />
                <LineNotes id={notes} line={line} currency={currency} wrong={wrong} server={server} told={told} acts={acts} />
            </div>
            <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                <Field label={t('salesQuotes.line.quantity')}>
                    {(field) => (
                        <div className="igr:flex igr:items-center igr:gap-1">
                            <Button type="button" variant="outline" size="icon" aria-label={t('salesQuotes.line.less')} disabled={!isNumber(line.quantity) || Number(line.quantity) <= 1} onClick={() => step(-1)}>
                                <Minus />
                            </Button>
                            <NumberCell {...fields.quantity} {...field} aria-invalid={wrongs('quantity')} className="igr:px-1 igr:text-center" />
                            <Button type="button" variant="outline" size="icon" aria-label={t('salesQuotes.line.plus')} onClick={() => step(1)}>
                                <Plus />
                            </Button>
                        </div>
                    )}
                </Field>
                <Field label={t('salesQuotes.line.unit')}>
                    {(field) => (
                        <Input {...field} maxLength={MAX_UNIT} autoComplete="off" autoCapitalize="none" value={line.unit} placeholder={t('salesQuotes.line.unitPlaceholder')} onChange={(e) => acts.patch(line.key, { unit: e.target.value })} />
                    )}
                </Field>
                <Field label={t('salesQuotes.line.price')}>{(field) => <NumberCell {...fields.price} {...field} aria-invalid={wrongs('price')} enterKeyHint="done" className="igr:text-left" />}</Field>
                <Field label={t('salesQuotes.line.discount')}>
                    {(field) => <DiscountField wide line={line} currency={currency} acts={acts} marks={{ id: field.id, 'aria-invalid': wrongs('discount') }} />}
                </Field>
            </div>
            <InlineFold label={<span className="igr:font-medium">{t('salesQuotes.line.moreFields')}</span>} defaultOpen={extras}>
                <div className="igr:space-y-4 igr:pt-3">
                    <Field label={t('salesQuotes.line.detail')}>{(field) => <DetailField line={line} acts={acts} marks={field} />}</Field>
                    <div>
                        <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:py-1 igr:text-support">
                            <Checkbox className="igr:mt-0.5" checked={line.optional} onChange={(e) => acts.patch(line.key, { optional: e.target.checked, chosen: false })} />
                            <span>
                                {t('salesQuotes.line.optional')}
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('salesQuotes.line.optionalHelp')}</span>
                            </span>
                        </label>
                        {line.optional ? (
                            <div className="igr:pl-6">
                                <ChosenField line={line} acts={acts} />
                            </div>
                        ) : null}
                    </div>
                    {rate === null ? null : (
                        <Field label={t('salesQuotes.line.tax')}>
                            {(field) => (
                                <div className="igr:flex igr:items-center igr:gap-2">
                                    <Select {...field} value={taxKind} onChange={(e) => acts.patch(line.key, { tax_rate: e.target.value === 'same' ? null : e.target.value === 'none' ? '0' : '' })}>
                                        <option value="same">{isNumber(rate) ? t('salesQuotes.line.taxSame', { rate: shown(rate, workspace.locale, 2) }) : t('salesQuotes.line.taxSameNone')}</option>
                                        <option value="none">{t('salesQuotes.line.taxNone')}</option>
                                        <option value="other">{t('salesQuotes.line.taxOther')}</option>
                                    </Select>
                                    {taxKind === 'other' ? (
                                        <>
                                            <NumberCell {...fields.tax} aria-label={t('salesQuotes.line.taxOf')} aria-invalid={wrongs('tax_rate')} className="igr:w-20 igr:shrink-0" />
                                            <span aria-hidden>%</span>
                                        </>
                                    ) : null}
                                </div>
                            )}
                        </Field>
                    )}
                </div>
            </InlineFold>
        </SheetBody>
    );
}
