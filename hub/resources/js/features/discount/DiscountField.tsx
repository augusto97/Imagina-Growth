import { TicketPercent } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/cn';
import { chosenDiscount, type DiscountChoice, discountText } from './discount';
import type { Discount } from './types';

/**
 * El control del cupón: si se da, cuánto y hasta cuándo vale. El interruptor solo aparece si queda algo por enviar sin él; si no, se
 * explica por qué no se puede quitar.
 */
export function DiscountField({
    discount,
    choice,
    onChoice,
    without,
}: {
    discount: Pick<Discount, 'percent' | 'expires_in_days' | 'removable'>;
    choice: DiscountChoice;
    onChoice: (choice: DiscountChoice) => void;
    /** Qué pasa si no se da, cuando no es «no salen los mensajes que lo anuncian». */
    without?: string;
}) {
    const { t } = useTranslation();
    const about = t('discount.about', { count: discount.expires_in_days });
    return (
        <div className="igr:space-y-3">
            {discount.removable ? (
                <Switch checked={choice.given} onCheckedChange={(given) => onChoice({ ...choice, given })} label={t('discount.toggle')} description={choice.given ? about : (without ?? t('discount.without'))} />
            ) : (
                <p className="igr:text-support igr:text-muted-foreground">{t('discount.needed', { about })}</p>
            )}
            {choice.given ? (
                <Field label={t('discount.percent')} error={chosenDiscount(choice).wrong ? t('discount.wrong') : undefined}>
                    {(field) => (
                        <span className="igr:flex igr:items-center igr:gap-2">
                            <Input
                                {...field}
                                type="number"
                                inputMode="numeric"
                                min={1}
                                max={100}
                                className="igr:w-24"
                                value={choice.percent ?? String(discount.percent ?? '')}
                                onChange={(e) => onChoice({ ...choice, percent: e.target.value })}
                            />
                            <span aria-hidden className="igr:text-body igr:text-muted-foreground">
                                %
                            </span>
                        </span>
                    )}
                </Field>
            ) : null}
        </div>
    );
}

/**
 * El cupón en un renglón, para una lista: qué recibe cada persona y «Cambiar», que abre el control ahí mismo. El que ya tiene una
 * automatización o una ventana se cambia en su pantalla (`base` + `to`).
 */
export function DiscountLine({
    discount,
    name,
    choice,
    onChoice,
    base,
    without,
    className,
}: {
    discount: Discount;
    name: string;
    choice: DiscountChoice;
    /** Sin él, solo se lee. */
    onChoice?: (choice: DiscountChoice) => void;
    base: string;
    without?: string;
    className?: string;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const id = useId();
    const { value } = discount.editable ? chosenDiscount(choice) : { value: null };
    const change = discount.editable && onChoice;
    return (
        <div className={className}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                <p className="igr:flex igr:min-w-0 igr:gap-2 igr:text-support igr:text-foreground">
                    <TicketPercent aria-hidden className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', value === 0 ? 'igr:text-muted-foreground' : 'igr:text-primary')} />
                    <span className="igr:min-w-0">{discountText(t, discount, value)}</span>
                </p>
                {change ? (
                    <Button variant="link" size="sm" className="igr:h-auto igr:p-0" aria-expanded={open} aria-controls={id} aria-label={t('discount.changeLabel', { name })} onClick={() => setOpen(!open)}>
                        {t('discount.change')}
                    </Button>
                ) : discount.to ? (
                    <Button asChild variant="link" size="sm" className="igr:h-auto igr:p-0">
                        <Link to={`${base}/${discount.to}`}>{t('discount.changeThere')}</Link>
                    </Button>
                ) : null}
            </div>
            {change && open ? (
                <div id={id} className="igr:mt-3 igr:rounded-xl igr:bg-muted/50 igr:p-4">
                    <DiscountField discount={discount} choice={choice} onChoice={change} without={without} />
                </div>
            ) : null}
        </div>
    );
}
