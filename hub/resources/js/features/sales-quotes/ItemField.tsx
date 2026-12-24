import { ChevronDown, ChevronLeft, Package, Wrench } from 'lucide-react';
import { type ClipboardEvent, type KeyboardEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useDebounced } from '@/hooks/useDebounced';
import { useSuggestions } from '@/hooks/useSuggestions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { useFoundItems, useItemOptions } from './api';
import { type LineDraft, MAX_NAME, pick, rename, startsLike } from './form';
import type { FoundItem } from './types';

/** Lo que tarda en buscar al escribir. */
const SEARCH_MS = 200;

export interface FieldMarks {
    id?: string;
    'aria-label'?: string;
    'aria-invalid'?: true;
    'aria-describedby'?: string;
}

/**
 * Qué es el renglón (0.92.0): se escribe a mano o se elige del catálogo y de los servicios de la agenda, con el precio de hoy. Como en una hoja
 * de cálculo, lo que empieza como lo escrito llega resaltado y Enter lo elige; Tab, Escape o la flecha de arriba se quedan con lo escrito, y lo
 * que solo se parece hay que elegirlo. Un producto con variaciones pregunta cuál en la misma lista.
 */
export function ItemField({
    line,
    currency,
    onPatch,
    onPicked,
    onPasteRows,
    className,
    ...props
}: FieldMarks & {
    line: LineDraft;
    currency: string;
    onPatch: (patch: Partial<LineDraft>) => void;
    /** Ya se eligió con su precio: lo que sigue es la cantidad. */
    onPicked?: () => void;
    /** Lo que se pega. Devuelve `true` si eran varias filas y ya quedaron. */
    onPasteRows?: (text: string) => boolean;
    className?: string;
    placeholder?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [looking, setLooking] = useState(false);
    // El producto con variaciones del que se está eligiendo una.
    const [parent, setParent] = useState<FoundItem | null>(null);
    const q = useDebounced(line.name.trim(), SEARCH_MS);
    const found = useFoundItems(workspace.id, q, currency, looking && parent === null);
    const options = useItemOptions(workspace.id, looking && parent !== null ? parent.id : null, currency);
    const from = parent === null ? found : options;
    const items = from.data ?? [];
    // Mientras llegan los de lo último que se escribió, se ven apagados y Enter no elige uno de la búsqueda anterior.
    const stale = parent === null && (found.isPlaceholderData || q !== line.name.trim());
    const stop = () => {
        setLooking(false);
        setParent(null);
    };
    const list = useSuggestions({
        free: true,
        first: parent !== null ? 0 : items.findIndex((item) => startsLike(item.name, line.name)),
        // Elegir un producto con variaciones no la cierra: muestra cuáles hay.
        stay: true,
        count: stale ? 0 : items.length,
        ready: looking && (items.length > 0 || parent !== null),
        onPick: (i) => {
            const item = items[i];
            if (item === undefined) return;
            if (item.options) return setParent(item);
            onPatch(pick(item, parent));
            stop();
            onPicked?.();
        },
    });
    // En el último renglón la lista queda debajo de lo que se ve: se trae a la vista entera, y lo que se está escribiendo no se esconde.
    const box = useRef<HTMLDivElement>(null);
    const count = items.length;
    useEffect(() => {
        const at = list.open ? box.current : null;
        if (typeof at?.scrollIntoView !== 'function') return;
        at.scrollIntoView({ block: 'nearest' });
        at.parentElement?.querySelector('input')?.scrollIntoView({ block: 'nearest' });
    }, [count, list.open, parent]);

    return (
        <div className={cn('igr:relative igr:min-w-0', className)}>
            <Input
                {...props}
                {...list.field}
                data-col="name"
                maxLength={MAX_NAME}
                autoCapitalize="sentences"
                enterKeyHint="next"
                value={line.name}
                onChange={(e) => {
                    setParent(null);
                    setLooking(true);
                    onPatch(rename(line, e.target.value));
                }}
                onKeyDown={(e: KeyboardEvent<HTMLInputElement>) => {
                    if (e.altKey || e.nativeEvent.isComposing) return;
                    // En uno vacío, la flecha muestra lo que más se vende y los servicios; con algo escrito pasa al renglón de abajo.
                    if (!list.open && !(e.key === 'ArrowDown' && line.name === '')) return;
                    setLooking(true);
                    list.field.onKeyDown(e);
                }}
                onPaste={(e: ClipboardEvent<HTMLInputElement>) => {
                    if (onPasteRows?.(e.clipboardData.getData('text/plain'))) e.preventDefault();
                }}
                onBlur={() => {
                    list.field.onBlur();
                    stop();
                }}
            />
            {list.open ? (
                <div ref={box} className="igr:absolute igr:top-full igr:left-0 igr:z-30 igr:scroll-mb-3 igr:mt-1 igr:w-full igr:min-w-72 igr:max-w-[calc(100vw-2.5rem)] igr:overflow-hidden igr:rounded-xl igr:border igr:bg-popover igr:text-popover-foreground igr:shadow-lg">
                    {parent !== null ? (
                        <button
                            type="button"
                            tabIndex={-1}
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => setParent(null)}
                            className="igr:flex igr:w-full igr:items-center igr:gap-1.5 igr:border-b igr:px-2.5 igr:py-2 igr:text-left igr:text-caption igr:font-medium igr:text-muted-foreground igr:hover:text-foreground igr:pointer-coarse:min-h-10"
                        >
                            <ChevronLeft className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            <span className="igr:min-w-0 igr:truncate">{t('salesQuotes.line.which', { name: parent.name })}</span>
                        </button>
                    ) : null}
                    {parent !== null && items.length === 0 ? (
                        <p className="igr:px-2.5 igr:py-3 igr:text-support igr:text-muted-foreground">{options.isLoading ? t('common.loading') : t('salesQuotes.line.noOptions')}</p>
                    ) : (
                        <ul
                            {...list.list}
                            aria-label={parent === null ? t('salesQuotes.line.found') : t('salesQuotes.line.which', { name: parent.name })}
                            aria-busy={stale || undefined}
                            className={cn('igr:max-h-72 igr:overflow-y-auto igr:overscroll-contain igr:p-1 igr:transition-opacity igr:duration-150', stale && 'igr:opacity-60')}
                        >
                            {items.map((item, i) => (
                                <li
                                    key={item.id}
                                    {...list.option(i)}
                                    className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2.5 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-support igr:aria-selected:bg-accent igr:pointer-coarse:min-h-11"
                                >
                                    <Found item={item} currency={currency} short={parent !== null} />
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            ) : null}
        </div>
    );
}

/** Elegir cuál era: las variaciones del producto que se encontró, o los otros que se parecen a lo que pidió. */
export function ChooseMenu({ line, currency, onPatch, label }: { line: LineDraft; currency: string; onPatch: (patch: Partial<LineDraft>) => void; label: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const known: FoundItem | null = line.hint === 'options' && line.product_id !== null ? { kind: 'product', id: line.product_id, name: line.name, option: null, price: null, was: null, from: null, image: null, in_stock: true, options: true } : null;
    const [picked, setPicked] = useState<FoundItem | null>(null);
    const parent = picked ?? known;
    const found = useFoundItems(workspace.id, line.search !== '' ? line.search : line.name, currency, open && parent === null);
    const options = useItemOptions(workspace.id, open && parent !== null ? parent.id : null, currency);
    const from = parent === null ? found : options;
    return (
        <DropdownMenu
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                if (!next) setPicked(null);
            }}
        >
            <DropdownMenuTrigger asChild>
                <Button type="button" variant="link" size="sm" className="igr:h-auto igr:gap-0.5 igr:py-0 igr:text-caption">
                    {label}
                    <ChevronDown className="igr:size-3.5" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-80 igr:max-w-[calc(100vw-2rem)]">
                {parent !== null ? <DropdownMenuLabel>{t('salesQuotes.line.which', { name: parent.name })}</DropdownMenuLabel> : null}
                {(from.data ?? []).length === 0 ? (
                    <p role="status" className="igr:px-2 igr:py-1.5 igr:text-support igr:text-muted-foreground">
                        {from.isLoading ? t('common.loading') : t('salesQuotes.line.noOptions')}
                    </p>
                ) : (
                    from.data?.map((item) => (
                        <DropdownMenuItem
                            key={item.id}
                            className="igr:gap-2.5"
                            onSelect={(e) => {
                                if (item.options) {
                                    e.preventDefault();
                                    return setPicked(item);
                                }
                                onPatch(pick(item, parent));
                            }}
                        >
                            <Found item={item} currency={currency} short={parent !== null} />
                        </DropdownMenuItem>
                    ))
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Un producto o un servicio en la lista: la foto, el nombre y lo que vale hoy. `short`: solo lo que distingue a la variación. */
function Found({ item, currency, short }: { item: FoundItem; currency: string; short: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (value: string) => formatMoney(value, currency, workspace.locale);
    const Icon = item.kind === 'service' ? Wrench : Package;
    return (
        <>
            {item.image !== null ? (
                <img src={item.image} alt="" loading="lazy" className="igr:size-8 igr:shrink-0 igr:rounded-md igr:border igr:bg-white igr:object-cover" />
            ) : (
                <span className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-secondary igr:text-muted-foreground" aria-hidden>
                    <Icon className="igr:size-4" />
                </span>
            )}
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:line-clamp-2 igr:break-words">{short ? (item.option ?? item.name) : item.name}</span>
                {item.in_stock ? null : <span className="igr:block igr:text-caption igr:text-warning">{t('salesQuotes.line.outOfStock')}</span>}
            </span>
            {item.options ? (
                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{item.from !== null ? t('salesQuotes.line.from', { price: money(item.from) }) : t('salesQuotes.line.pickOne')}</span>
            ) : item.price === null ? (
                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('salesQuotes.line.noPrice')}</span>
            ) : (
                <span className="igr:shrink-0 igr:text-right igr:tabular-nums">
                    {item.was !== null ? <s className="igr:block igr:text-caption igr:text-muted-foreground">{money(item.was)}</s> : null}
                    <span className="igr:font-medium">{money(item.price)}</span>
                </span>
            )}
        </>
    );
}
