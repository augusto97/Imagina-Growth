import { Search, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/input';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { useDebounced } from '@/hooks/useDebounced';
import { useSuggestions } from '@/hooks/useSuggestions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type CatalogProduct, useCatalogSearch } from './api';

/** Buscador de productos del catálogo del sitio (por nombre, SKU o ID), también con el teclado (`useSuggestions`). */
export function ProductPicker({
    site,
    value,
    onChange,
    label,
    id,
}: {
    site: string | null;
    value: Pick<CatalogProduct, 'id' | 'name'> | null;
    onChange: (product: CatalogProduct | null) => void;
    label: string;
    /** El de su `Label`, si se ve: el nombre lo pone ella. */
    id?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [q, setQ] = useState('');
    // Al elegir o quitar, el foco pasa a lo que quedó en su lugar.
    const [used, setUsed] = useState(false);
    const term = useDebounced(q.trim(), 250);
    const results = useCatalogSearch(workspace.id, site, term);
    const products = results.data?.data ?? [];
    const change = (product: CatalogProduct | null) => {
        setUsed(true);
        setQ('');
        onChange(product);
    };
    // Mientras llegan los de lo último que se escribió, Enter no elige uno de la búsqueda anterior.
    const list = useSuggestions({ count: term === q.trim() && !results.isPlaceholderData ? products.length : 0, onPick: (i) => change(products[i] ?? null) });

    if (value !== null) {
        return (
            <div className="igr:flex igr:h-8 igr:items-center igr:justify-between igr:gap-2 igr:rounded-md igr:border igr:bg-background igr:px-2.5 igr:text-support">
                <span className="igr:truncate">
                    {value.name} <span className="igr:text-muted-foreground">· {value.id}</span>
                </span>
                <button
                    type="button"
                    autoFocus={used}
                    onClick={() => change(null)}
                    aria-label={t('onsiteCommerce.picker.clear')}
                    className={cn('igr:rounded-sm igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring', TOUCH_AROUND)}
                >
                    <X className="igr:size-3.5" />
                </button>
            </div>
        );
    }

    return (
        <div className="igr:relative">
            <Search aria-hidden className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" />
            <Input
                {...list.field}
                id={id}
                aria-label={id === undefined ? label : undefined}
                autoFocus={used}
                placeholder={t('onsiteCommerce.picker.placeholder')}
                className="igr:pl-8"
                value={q}
                onChange={(e) => setQ(e.target.value)}
            />
            {list.open ? (
                <ul {...list.list} aria-label={label} className="igr:absolute igr:z-20 igr:mt-1 igr:max-h-64 igr:w-full igr:overflow-auto igr:rounded-md igr:border igr:bg-popover igr:p-1 igr:shadow-md">
                    {products.length === 0 ? (
                        <li className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{results.isFetching ? t('common.loading') : t('onsiteCommerce.picker.empty')}</li>
                    ) : (
                        products.map((p, i) => (
                            <li
                                key={p.id}
                                {...list.option(i)}
                                className="igr:flex igr:cursor-pointer igr:items-center igr:justify-between igr:gap-2 igr:rounded igr:px-2 igr:py-1.5 igr:text-support igr:aria-selected:bg-accent igr:pointer-coarse:min-h-10"
                            >
                                <span className="igr:truncate">{p.name}</span>
                                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">
                                    {p.in_stock ? t('onsiteCommerce.picker.sold', { count: p.sold_90d }) : t('onsiteCommerce.stock.out')}
                                </span>
                            </li>
                        ))
                    )}
                </ul>
            ) : null}
        </div>
    );
}
