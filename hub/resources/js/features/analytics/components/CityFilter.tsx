import { X } from 'lucide-react';
import { useId, useState, type KeyboardEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/input';
import { TOUCH_ICON } from '@/components/ui/touch';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useCities } from '../api';

/**
 * La ciudad se elige de una lista con las que tienen pedidos (0.76.0), sin importar tildes ni mayúsculas: escrita a mano,
 * «bogota» dejaba los tableros en cero. Las visitas usan la misma ciudad, pero aproximada: se dice al pie de la lista.
 */
export function CityFilter({ id, value, onChange, stacked = false }: { id: string; value: string; onChange: (city: string) => void; stacked?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    /** Lo que se está escribiendo; null cuando no se busca y se ve la ciudad elegida. */
    const [typed, setTyped] = useState<string | null>(null);
    const [active, setActive] = useState(0);
    const open = typed !== null;
    const cities = useCities(workspace.id, useDebounced((typed ?? '').trim(), 250), open);
    const options = cities.data ?? [];
    const listId = useId();

    const pick = (city: string) => {
        setTyped(null);
        setActive(0);
        if (city !== value) {
            onChange(city);
        }
    };
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setTyped((v) => v ?? '');
            setActive((i) => (open ? Math.min(i + 1, options.length - 1) : 0));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter' && open) {
            e.preventDefault();
            const option = options[active];
            if (option) {
                pick(option.city);
            }
        } else if (e.key === 'Escape' && open) {
            e.stopPropagation();
            setTyped(null);
        }
    };

    return (
        <div className={cn('igr:relative', stacked ? undefined : 'igr:w-44')}>
            <Input
                id={id}
                role="combobox"
                aria-label={t('analytics.filters.city')}
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={open && options[active] ? `${listId}-${active}` : undefined}
                autoComplete="off"
                className={value !== '' ? 'igr:pr-9 igr:pointer-coarse:pr-10' : undefined}
                placeholder={open ? t('analytics.filters.citySearch') : t('analytics.filters.allCities')}
                value={typed ?? value}
                onFocus={() => setTyped('')}
                onChange={(e) => {
                    setTyped(e.target.value);
                    setActive(0);
                }}
                onBlur={() => setTyped(null)}
                onKeyDown={onKeyDown}
            />
            {value !== '' && !open ? (
                <button
                    type="button"
                    className={cn('igr:absolute igr:top-0 igr:right-0 igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-md igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring', TOUCH_ICON)}
                    aria-label={t('analytics.filters.allCities')}
                    onClick={() => pick('')}
                >
                    <X className="igr:size-3.5" aria-hidden />
                </button>
            ) : null}
            {open ? (
                <div className={cn('igr:mt-1 igr:rounded-md igr:border igr:bg-popover igr:shadow-lg', stacked ? undefined : 'igr:absolute igr:right-0 igr:z-20 igr:w-64')}>
                    <ul id={listId} role="listbox" aria-label={t('analytics.filters.city')} className="igr:max-h-60 igr:overflow-auto igr:p-1">
                        {options.map((c, i) => (
                            <li
                                key={c.city}
                                id={`${listId}-${i}`}
                                role="option"
                                aria-selected={i === active}
                                className={cn('igr:flex igr:min-h-8 igr:cursor-pointer igr:items-center igr:justify-between igr:gap-2 igr:rounded igr:px-2 igr:text-support igr:max-md:min-h-10', i === active && 'igr:bg-accent')}
                                // Antes de que el campo pierda el foco: si no, la lista se cierra sin elegir.
                                onMouseDown={(e) => {
                                    e.preventDefault();
                                    pick(c.city);
                                    (document.activeElement as HTMLElement | null)?.blur();
                                }}
                                onMouseEnter={() => setActive(i)}
                            >
                                <span className="igr:truncate">{c.city}</span>
                                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('analytics.filters.cityOrders', { count: c.orders, n: formatNumber(c.orders, workspace.locale) })}</span>
                            </li>
                        ))}
                    </ul>
                    {options.length === 0 ? (
                        <p className="igr:px-3 igr:pb-2 igr:text-caption igr:text-muted-foreground" role="status">
                            {cities.isPending ? t('common.loading') : blockedByError(cities) ? t('analytics.filters.cityError') : t('analytics.filters.cityNone')}
                        </p>
                    ) : null}
                    <p className="igr:border-t igr:px-3 igr:py-2 igr:text-caption igr:text-muted-foreground">{t('analytics.filters.cityNote')}</p>
                </div>
            ) : null}
        </div>
    );
}
