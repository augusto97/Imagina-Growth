import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, moneyDigits } from '@/lib/format';
import { parseAmount } from '@/lib/money';

/*
 * Cuánto se le devuelve de lo que pagó por una cita (0.85.0, docs/diseno/anticipos-citas.md §5.4): lo mismo al cancelarla
 * (`AppointmentCancel`) y al anotar «Ya la devolví» (`AppointmentRefund`). Lo que no se devuelve es del negocio y sigue en sus ventas.
 */

export interface RefundPart {
    currency: string;
    /** Lo escrito. */
    text: string;
    write: (text: string) => void;
    /** El valor que se manda; 0 si todavía no es uno. */
    value: number;
    /** Escribió todo lo que queda: es lo mismo que elegir «todo». */
    whole: boolean;
    /** Con cuánto se queda el negocio, ya escrito; null si todavía no hay una parte que valga. */
    kept: string | null;
    /** Pasa de lo que queda. */
    over: boolean;
    /** Ya intentó seguir sin un valor. */
    tried: boolean;
    /** ¿Se puede mandar? Si no, el campo dice por qué. */
    ready: () => boolean;
    show: (amount: string | number) => string;
}

/** Una parte de `left`, que es lo que queda de lo que pagó. */
export function useRefundPart(left: string, currency: string): RefundPart {
    const { workspace } = useWorkspace();
    const [text, setText] = useState('');
    const [tried, setTried] = useState(false);
    // Se manda lo mismo que se ve debajo del campo: en pesos colombianos no hay centavos.
    const round = (v: number) => Number(v.toFixed(moneyDigits(currency)));
    const show = (v: string | number) => formatMoney(v, currency, workspace.locale);
    const max = round(Number(left));
    const value = round(parseAmount(text) ?? 0);
    const part = value > 0 && value < max;
    return {
        currency,
        text,
        write: (next) => {
            setText(next);
            setTried(false);
        },
        value,
        whole: value > 0 && value === max,
        kept: part ? show(Number(left) - value) : null,
        over: value > max,
        tried,
        ready: () => {
            const ok = value > 0 && value <= max;
            if (!ok) setTried(true);
            return ok;
        },
        show,
    };
}

/** El campo de «una parte»: lo más que se puede o, con un valor que vale, con cuánto se queda el negocio. */
export function RefundPartField({
    part,
    label,
    needed,
    most,
    onEdit,
}: {
    part: RefundPart;
    label: string;
    /** «Escribe cuánto…», si intentó seguir sin un valor. */
    needed: string;
    /** «Lo más que puedes… es $80.000.» */
    most: string;
    onEdit: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const problem = part.over ? most : part.value <= 0 && part.tried ? needed : null;
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <MoneyInput
                id={id}
                currency={part.currency}
                locale={workspace.locale}
                value={part.text}
                aria-invalid={problem !== null}
                aria-describedby={`${id}-hint`}
                onValueChange={(v) => {
                    part.write(v);
                    onEdit();
                }}
            />
            <p
                key={problem !== null ? 'problem' : 'hint'}
                id={`${id}-hint`}
                role={problem !== null ? 'alert' : undefined}
                className={problem !== null ? 'igr:text-caption igr:text-destructive' : part.kept !== null ? 'igr:text-support igr:font-medium' : 'igr:text-caption igr:text-muted-foreground'}
            >
                {problem ?? (part.kept !== null ? t('agenda.pay.refund.ask.left', { left: part.kept }) : most)}
            </p>
        </div>
    );
}

export interface RefundOption<T extends string> {
    value: T;
    title: string;
    description?: string;
}

/** Las opciones, una debajo de la otra. */
export function RefundOptions<T extends string>({
    legend,
    plain = false,
    options,
    chosen,
    onChoose,
}: {
    legend: string;
    /** El título del diálogo ya hace la pregunta: esta solo la dice el lector de pantalla. */
    plain?: boolean;
    options: RefundOption<T>[];
    chosen: T | null;
    onChoose: (value: T) => void;
}) {
    const name = useId();
    return (
        <fieldset className="igr:space-y-2">
            <legend className={plain ? 'igr:sr-only' : 'igr:mb-2 igr:text-body igr:font-medium'}>{legend}</legend>
            {options.map((o) => (
                <ChoiceCard key={o.value} name={name} size="sm" value={o.value} checked={chosen === o.value} onChange={() => onChoose(o.value)} title={o.title} description={o.description} />
            ))}
        </fieldset>
    );
}
