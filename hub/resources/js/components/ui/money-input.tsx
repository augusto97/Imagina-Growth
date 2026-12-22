import { useId, useState } from 'react';
import type { InputHTMLAttributes } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { moneyText, parseDecimal, parseMoney, parseNumber } from '@/lib/money';
import { Input } from './input';

type Props = Omit<InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange' | 'type' | 'inputMode' | 'min' | 'max' | 'step'> & {
    /** El valor guardado («850000», 850000 o vacío). */
    value: string | number | null | undefined;
    /** Recibe el monto ya normalizado («850000», «99.9»), vacío si se borró, o lo escrito tal cual si no es un monto. */
    onValueChange: (value: string) => void;
    /** La moneda del monto; null si es una cantidad (puntos, un campo propio): también lee los miles, sin el signo. */
    currency: string | null;
    /** El mismo campo a veces es un porcentaje (un cupón de «12,5 %»): ahí un punto nunca son miles. */
    percent?: boolean;
    /** Un recargo que también puede restar (las opciones del cotizador). */
    allowNegative?: boolean;
    locale?: string;
    /** Clases del contenedor (el ancho en una rejilla). */
    wrapperClassName?: string;
};

/**
 * Un campo de dinero (0.75.0): «850.000», «850000» y «850.000,50» se leen bien y debajo se ve cuánto es, ya con formato,
 * antes de guardar.
 */
export function MoneyInput({
    value,
    onValueChange,
    currency,
    percent = false,
    allowNegative = false,
    locale = 'es-CO',
    wrapperClassName,
    className,
    'aria-describedby': describedBy,
    'aria-invalid': invalid,
    onFocus,
    onBlur,
    ...props
}: Props) {
    const { t } = useTranslation();
    const noteId = useId();
    const parse = (raw: string): number | null => {
        const negative = allowNegative && raw.trim().startsWith('-');
        const read = percent ? parseDecimal : currency === null ? parseNumber : parseMoney;
        const parsed = read(raw.replace('-', ''));
        return parsed !== null && negative ? -parsed : parsed;
    };
    const normalize = (raw: string): string => {
        const parsed = parse(raw);
        return parsed === null ? raw.trim() : String(parsed);
    };
    const stored = (v: Props['value']): string => (v === null || v === undefined || v === '' || Number.isNaN(Number(v)) ? String(v ?? '') : String(Number(v)));
    const [text, setText] = useState(() => moneyText(value));
    // Lo escrito se conserva mientras valga lo mismo que el valor; si el valor cambió por fuera, manda el valor.
    const [seen, setSeen] = useState({ value, percent });
    if (!Object.is(seen.value, value) || seen.percent !== percent) {
        setSeen({ value, percent });
        // Quien guarda un número convierte lo vacío en 0: el campo se queda vacío para seguir escribiendo.
        const cleared = text === '' && value === 0;
        if (!Number.isNaN(value) && !cleared && normalize(text) !== stored(value)) setText(moneyText(value));
    }
    const [focused, setFocused] = useState(false);
    const amount = parse(text);
    const wrong = text.trim() !== '' && amount === null;
    // «1.250.0» camino a «1.250.000»: mientras se escribe no es un error.
    const typing = focused && !percent && /^-?[1-9]\d{0,2}(([.]\d{3})+[.]|([,]\d{3})+[,])\d{1,2}$/.test(text.trim());
    const formatted = (n: number) => (currency === null ? new Intl.NumberFormat(locale, { maximumFractionDigits: 2 }).format(n) : formatMoney(n, currency, locale));
    // Una cantidad corta («40») ya se entiende sola.
    const problem = wrong ? t(percent ? 'common.numberInvalid' : 'common.moneyInvalid') : null;
    const alarm = wrong && !typing;
    const note = problem !== null ? (alarm ? problem : null) : percent || amount === null || (currency === null && Math.abs(amount) < 1000) ? null : `= ${formatted(amount)}`;

    return (
        <div className={cn('igr:min-w-0', wrapperClassName)}>
            <Input
                autoComplete="off"
                {...props}
                // Un formulario no se envía con un monto que no se entiende (como hacía el campo numérico del navegador).
                ref={(el: HTMLInputElement | null) => el?.setCustomValidity(problem ?? '')}
                type="text"
                inputMode="decimal"
                className={className}
                value={text}
                aria-invalid={alarm || invalid || undefined}
                aria-describedby={[describedBy, note !== null ? noteId : undefined].filter(Boolean).join(' ') || undefined}
                onFocus={(e) => {
                    setFocused(true);
                    onFocus?.(e);
                }}
                onBlur={(e) => {
                    setFocused(false);
                    onBlur?.(e);
                }}
                onChange={(e) => {
                    const next = e.target.value.replace(allowNegative ? /[^\d.,\s$-]/g : /[^\d.,\s$]/g, '');
                    setText(next);
                    onValueChange(normalize(next));
                }}
            />
            {note !== null ? (
                <p id={noteId} data-testid="money-note" className={cn('igr:mt-1 igr:text-caption igr:tabular-nums', alarm ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                    {note}
                </p>
            ) : null}
        </div>
    );
}
