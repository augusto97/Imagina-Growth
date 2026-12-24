import { CircleAlert, PackageX, Tags } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Checkbox, Textarea } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { isBlank, type LineDraft, type LineProblem, MAX_DETAIL, readDiscount } from './form';
import { ChooseMenu, type FieldMarks } from './ItemField';
import { NumberCell } from './NumberCell';
import { editable, isNumber, readPercent, readPrice, readQuantity, shown, shownPrice } from './numbers';

/** Lo que se le puede hacer a un renglón. No cambia mientras el editor esté abierto: así solo se pinta el renglón que se toca. */
export interface LineActs {
    patch: (key: string, patch: Partial<LineDraft>) => void;
    remove: (key: string) => void;
    copy: (key: string) => void;
    move: (key: string, to: number) => void;
    /** Varias filas copiadas de una hoja de cálculo. `false` si es un texto normal. */
    paste: (key: string, text: string) => boolean;
    goTo: (key: string, col: string) => void;
}

export interface LineProps {
    line: LineDraft;
    /** Su lugar, desde cero, y cuántos hay. */
    at: number;
    count: number;
    /** Lo que vale: null si no tiene precio. */
    net: string | null;
    currency: string;
    /** El impuesto de la cotización («19»); null si no lleva: entonces un renglón tampoco. */
    rate: string | null;
    wrong: LineProblem | undefined;
    server: Record<string, string> | undefined;
    /** Ya se quiso mandar: se dice también lo que falta. Antes, el precio vacío solo se ve en su campo y la fila no salta al escribir. */
    told: boolean;
    acts: LineActs;
}

/** El descuento en dinero es mayor que lo que vale el renglón: queda en cero. */
const isOver = (line: LineDraft): boolean =>
    line.discount_type === 'amount' && isNumber(line.price) && isNumber(line.discount) && isNumber(line.quantity) && Number(line.discount) > Number(line.price) * Number(line.quantity);

/** ¿Hay algo que mirar en él? */
export const hasNotes = ({ line, wrong, server, told }: Pick<LineProps, 'line' | 'wrong' | 'server' | 'told'>): boolean =>
    !isBlank(line) &&
    (wrong !== undefined || server !== undefined || (line.price === '' && (told || line.hint === 'missing' || line.hint === 'options')) || line.hint === 'similar' || isMoved(line) || line.gone || isOver(line));

/** El producto cambió de precio desde que se guardó y todavía lleva el de antes. */
export const isMoved = (line: LineDraft): line is LineDraft & { now: string } => line.moved && !line.gone && line.now !== null && line.now !== line.price;

/** Los campos de un renglón, los mismos en la fila del computador y en la hoja del celular. */
export function useLineFields({ line, currency, acts }: Pick<LineProps, 'line' | 'currency' | 'acts'>) {
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const read = (raw: string, reader: (raw: string) => string | null) => (raw.trim() === '' ? '' : (reader(raw) ?? raw));
    return {
        quantity: { value: line.quantity, onText: (raw: string) => acts.patch(line.key, { quantity: read(raw, (r) => readQuantity(r, locale)) }), show: (v: string) => shown(v, locale), edit: (v: string) => editable(v, locale) },
        price: { value: line.price, onText: (raw: string) => acts.patch(line.key, { price: read(raw, readPrice) }), show: (v: string) => shownPrice(v, locale), edit: (v: string) => editable(v, locale) },
        discount: {
            value: line.discount,
            onText: (raw: string) => acts.patch(line.key, readDiscount(raw, line.discount_type) ?? { discount: raw }),
            show: (v: string) => (line.discount_type === 'percent' ? shown(v, locale, 2) : shownPrice(v, locale)),
            edit: (v: string) => editable(v, locale),
        },
        tax: { value: line.tax_rate ?? '', onText: (raw: string) => acts.patch(line.key, { tax_rate: read(raw, readPercent) }), show: (v: string) => shown(v, locale, 2), edit: (v: string) => editable(v, locale) },
        money: (value: string) => formatMoney(value, currency, locale),
    };
}

/** El descuento, con su tipo al lado: un porcentaje o un valor. */
export function DiscountField({ line, currency, acts, className, marks, wide = false }: Pick<LineProps, 'line' | 'currency' | 'acts'> & { className?: string; marks: FieldMarks; wide?: boolean }) {
    const { t } = useTranslation();
    const { discount } = useLineFields({ line, currency, acts });
    const percent = line.discount_type === 'percent';
    return (
        <div className={cn('igr:relative igr:min-w-0', className)}>
            <NumberCell {...discount} {...marks} data-col="discount" placeholder="0" className={wide ? 'igr:pr-14 igr:text-left' : 'igr:pr-9'} />
            <button
                type="button"
                onClick={() => acts.patch(line.key, { discount_type: percent ? 'amount' : 'percent', ...(!percent && Number(line.discount) > 100 ? { discount: '' } : {}) })}
                aria-label={t(percent ? 'salesQuotes.line.discountPercent' : 'salesQuotes.line.discountAmount')}
                title={t(percent ? 'salesQuotes.line.discountPercent' : 'salesQuotes.line.discountAmount')}
                className={cn(
                    'igr:absolute igr:inset-y-1 igr:right-1 igr:rounded igr:bg-secondary igr:text-caption igr:font-medium igr:text-secondary-foreground igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none',
                    wide ? 'igr:w-11' : 'igr:w-7',
                )}
            >
                {percent ? '%' : '$'}
            </button>
        </div>
    );
}

/**
 * Lo que hay que mirar en un renglón, con el arreglo al lado. `about`: solo lo que es del nombre o solo lo de sus números, donde cada cosa va
 * junto a su campo.
 */
export function LineNotes({ line, currency, wrong, server, told, acts, id, about }: Pick<LineProps, 'line' | 'currency' | 'wrong' | 'server' | 'told' | 'acts'> & { id: string; about?: 'name' | 'numbers' }) {
    const { t } = useTranslation();
    const { money } = useLineFields({ line, currency, acts });
    const patch = (more: Partial<LineDraft>) => acts.patch(line.key, more);
    const all: Array<{ key: string; of: 'name' | 'numbers'; bad?: boolean; icon?: typeof CircleAlert; text: string; action?: ReactNode }> = [];
    const of = (field: string) => (field === 'name' ? 'name' : 'numbers');
    for (const [field, problem] of Object.entries(wrong ?? {})) all.push({ key: field, of: of(field), bad: true, text: t(`salesQuotes.errors.${problem}`) });
    for (const [field, message] of Object.entries(server ?? {})) if (wrong?.[field as keyof LineProblem] === undefined) all.push({ key: `hub-${field}`, of: of(field), bad: true, text: message });
    const missing = line.price === '' && !isBlank(line);
    if (missing && line.hint === 'options') {
        all.push({ key: 'options', of: 'name', icon: Tags, text: t('salesQuotes.line.manyOptions'), action: <ChooseMenu line={line} currency={currency} onPatch={patch} label={t('salesQuotes.line.choose')} /> });
    } else if (missing && (told || line.hint === 'missing')) {
        all.push({ key: 'missing', of: 'numbers', icon: CircleAlert, text: t(line.hint === 'missing' ? 'salesQuotes.line.notInCatalog' : 'salesQuotes.line.missingPrice') });
    }
    if (line.hint === 'similar') {
        all.push({ key: 'similar', of: 'name', icon: Tags, text: t('salesQuotes.line.similar', { count: line.similar }), action: <ChooseMenu line={line} currency={currency} onPatch={patch} label={t('salesQuotes.line.seeSimilar')} /> });
    }
    if (line.gone) {
        all.push({ key: 'gone', of: 'name', icon: PackageX, text: t('salesQuotes.line.gone') });
    } else if (isMoved(line)) {
        const now = line.now;
        all.push({
            key: 'moved',
            of: 'numbers',
            icon: Tags,
            text: t('salesQuotes.line.moved', { price: money(now) }),
            action: (
                <Button type="button" variant="link" size="sm" className="igr:h-auto igr:py-0 igr:text-caption" onClick={() => patch({ price: now })}>
                    {t('salesQuotes.line.useNow')}
                </Button>
            ),
        });
    }
    if (isOver(line)) all.push({ key: 'over', of: 'numbers', icon: CircleAlert, text: t('salesQuotes.line.discountOver') });
    const notes = about === undefined ? all : all.filter((note) => note.of === about);
    if (notes.length === 0) return null;
    return (
        <ul id={id} className="igr:space-y-1">
            {notes.map(({ key, bad, icon: Icon = CircleAlert, text, action }) => (
                <li key={key} className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-caption', bad ? 'igr:text-destructive' : 'igr:text-warning')}>
                    <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    <span className="igr:min-w-0">{text}</span>
                    {action}
                </li>
            ))}
        </ul>
    );
}

/** El detalle de un renglón: lo que incluye, las medidas, el color. */
export function DetailField({ line, acts, marks, className }: Pick<LineProps, 'line' | 'acts'> & { marks: FieldMarks; className?: string }) {
    const { t } = useTranslation();
    return (
        <Textarea
            {...marks}
            data-col="detail"
            rows={1}
            maxLength={MAX_DETAIL}
            autoCapitalize="sentences"
            value={line.detail}
            onChange={(e) => acts.patch(line.key, { detail: e.target.value })}
            placeholder={t('salesQuotes.line.detailPlaceholder')}
            className={cn('igr:field-sizing-content igr:max-h-48 igr:min-h-9 igr:py-1.5 igr:text-support', className)}
        />
    );
}

/** «Empieza marcado», en uno opcional. */
export function ChosenField({ line, acts }: Pick<LineProps, 'line' | 'acts'>) {
    const { t } = useTranslation();
    return (
        <label className="igr:inline-flex igr:cursor-pointer igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground igr:pointer-coarse:min-h-10">
            <Checkbox checked={line.chosen} onChange={(e) => acts.patch(line.key, { chosen: e.target.checked })} />
            {t('salesQuotes.line.chosen')}
        </label>
    );
}
