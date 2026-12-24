import { GripVertical } from 'lucide-react';
import { memo, type PointerEvent, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { isBlank } from './form';
import { hasNotes, LineNotes, type LineProps, useLineFields } from './lineParts';
import { isNumber, shown } from './numbers';

/** Un renglón en el celular: se lee de un vistazo y se abre abajo para cambiarlo (`LineSheet`). */
export const LineCard = memo(function LineCard({ line, at, net, currency, rate, wrong, server, acts, handle, onOpen }: LineProps & { handle: { onPointerDown: (e: PointerEvent<HTMLElement>) => void }; onOpen: (key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const notes = useId();
    const { money } = useLineFields({ line, currency, acts });
    const n = at + 1;
    const blank = isBlank(line);
    // Aquí no se escribe: lo que falta se dice siempre.
    const noted = hasNotes({ line, wrong, server, told: true });
    const amount = (value: string) => (isNumber(value) ? shown(value, workspace.locale) : value);
    const many = `${amount(line.quantity)}${line.unit !== '' ? ` ${line.unit}` : ''}`;
    const facts = [
        line.price === '' ? `${t('salesQuotes.line.quantity')}: ${many}` : `${many} × ${isNumber(line.price) ? money(line.price) : line.price}`,
        ...(Number(line.discount) > 0 ? [`−${line.discount_type === 'percent' ? `${amount(line.discount)} %` : money(line.discount)}`] : []),
        ...(line.optional ? [t('salesQuotes.line.optional')] : []),
        ...(rate !== null && line.tax_rate !== null && isNumber(line.tax_rate) ? [line.tax_rate === '0' ? t('salesQuotes.line.taxNoneNote') : t('salesQuotes.line.taxShort', { rate: amount(line.tax_rate) })] : []),
    ];
    return (
        <li
            data-line={line.key}
            className="igr:relative igr:bg-popover igr:transition-transform igr:duration-150 igr:data-dragged:z-10 igr:data-dragged:rounded-xl igr:data-dragged:shadow-lg igr:data-dragged:transition-none"
        >
            <div className="igr:flex igr:items-stretch">
                <button
                    type="button"
                    tabIndex={-1}
                    aria-hidden
                    className="igr:flex igr:w-9 igr:shrink-0 igr:cursor-grab igr:touch-none igr:items-center igr:justify-center igr:text-muted-foreground/60 igr:active:cursor-grabbing"
                    {...handle}
                >
                    <GripVertical className="igr:size-4" />
                </button>
                <button
                    type="button"
                    data-col="open"
                    aria-haspopup="dialog"
                    aria-describedby={noted ? notes : undefined}
                    onClick={() => onOpen(line.key)}
                    className="igr:flex igr:min-h-14 igr:min-w-0 igr:flex-1 igr:items-start igr:justify-between igr:gap-3 igr:rounded-md igr:py-2.5 igr:pr-3 igr:text-left igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset"
                >
                    <span className="igr:min-w-0">
                        <span className="igr:sr-only">{t('salesQuotes.line.number', { n })} </span>
                        <span className={cn('igr:line-clamp-2 igr:text-body igr:font-medium igr:break-words', line.name.trim() === '' && 'igr:font-normal igr:text-muted-foreground')}>{line.name.trim() === '' ? t('salesQuotes.line.tapToWrite') : line.name}</span>
                        {blank ? null : <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">{facts.join(' · ')}</span>}
                    </span>
                    {blank ? null : <span className={cn('igr:shrink-0 igr:pt-px igr:text-body igr:font-medium igr:tabular-nums', line.optional && !line.chosen && 'igr:font-normal igr:text-muted-foreground')}>{net === null ? '—' : money(net)}</span>}
                </button>
            </div>
            {noted ? (
                <div className="igr:-mt-1 igr:pr-3 igr:pb-2.5 igr:pl-9">
                    <LineNotes id={notes} line={line} currency={currency} wrong={wrong} server={server} told acts={acts} />
                </div>
            ) : null}
        </li>
    );
});
