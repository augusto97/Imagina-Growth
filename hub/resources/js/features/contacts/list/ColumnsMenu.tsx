import { Check, Columns3, RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import type { Business } from '../business';
import { type ColumnKey, availableColumns, columnMode, toggleColumn, useContactColumns, visibleColumns } from './columns';

/** Las columnas elegidas para este negocio (se recuerdan en el navegador). */
export function useVisibleColumns(business: Business): ColumnKey[] {
    const saved = useContactColumns((s) => s[columnMode(business)]);
    return visibleColumns(business, saved);
}

/** «Columnas» (0.61.0): elegir qué se ve en la tabla; el menú queda abierto para prender o apagar varias. */
export function ColumnsMenu({ business }: { business: Business }) {
    const { t } = useTranslation();
    const mode = columnMode(business);
    const set = useContactColumns((s) => s.set);
    const shown = useVisibleColumns(business);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" aria-label={t('contacts.columns.chooseLabel')}>
                    <Columns3 />
                    <span className="igr:max-lg:sr-only">{t('contacts.columns.choose')}</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:w-56">
                <DropdownMenuLabel>{t('contacts.columns.chooseLabel')}</DropdownMenuLabel>
                {availableColumns(business).map((key) => {
                    const on = shown.includes(key);
                    return (
                        <DropdownMenuItem
                            key={key}
                            role="menuitemcheckbox"
                            aria-checked={on}
                            onSelect={(e) => {
                                e.preventDefault();
                                set(mode, toggleColumn(business, shown, key));
                            }}
                        >
                            <Check className={on ? 'igr:text-primary' : 'igr:opacity-0'} />
                            {t(`contacts.columns.${key}`)}
                        </DropdownMenuItem>
                    );
                })}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={() => set(mode, null)}>
                    <RotateCcw />
                    {t('contacts.columns.reset')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
