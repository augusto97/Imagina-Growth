import { ArrowLeft, ArrowRight, ChevronDown, Plus, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { HelpTip } from '@/components/ui/help-tip';
import { HScroll } from '@/components/ui/hscroll';
import { cn } from '@/lib/cn';
import { type ExportPreview, moveColumn, type PreviewColumn } from './exports';

const CELL = 'igr:border-r igr:border-b igr:px-2.5 igr:last:border-r-0';
const isFigure = (column: PreviewColumn) => column.kind === 'number' || column.kind === 'money';

/**
 * La hoja antes de que exista (0.90.0): sus títulos y las últimas filas de verdad. Cada título es un botón para moverlo o quitarlo; en una
 * hoja que ya se llena no se mueve nada (`fixedOrder`): el orden lo cambia la persona allá.
 */
export function SheetTable({ preview, columns, onChange, fixedOrder = false }: { preview: ExportPreview; columns: readonly string[]; onChange: (columns: string[]) => void; fixedOrder?: boolean }) {
    const { t } = useTranslation();
    const at = new Map(preview.columns.map((c, i) => [c.key, i]));
    const shown = columns.flatMap((key) => preview.columns[at.get(key) ?? -1] ?? []);
    const others = preview.columns.filter((c) => !columns.includes(c.key));
    return (
        <div className="igr:space-y-2">
            <HScroll wrapperClassName="igr:overflow-hidden igr:rounded-lg igr:border igr:bg-card">
                <table className="igr:w-max igr:min-w-full igr:border-separate igr:border-spacing-0 igr:text-support">
                    <caption className="igr:sr-only">{t('sheets.save.how.caption')}</caption>
                    <thead className="igr:bg-muted/70 igr:text-left">
                        <tr>
                            <RowNumber n={1} />
                            <th scope="col" className={cn(CELL, 'igr:font-medium igr:whitespace-nowrap')}>
                                <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                    {t('sheets.save.how.code')}
                                    <HelpTip content={t('sheets.save.how.codeHelp')} label={t('sheets.save.how.code')} />
                                </span>
                            </th>
                            {shown.map((column, i) => (
                                <th key={column.key} scope="col" className={cn(CELL, 'igr:p-0 igr:font-medium')}>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <button
                                                type="button"
                                                aria-label={t(fixedOrder ? 'sheets.save.how.columnRemove' : 'sheets.save.how.column', { title: column.title })}
                                                className="igr:flex igr:h-9 igr:w-full igr:items-center igr:justify-between igr:gap-1.5 igr:px-2.5 igr:whitespace-nowrap igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset igr:pointer-coarse:h-10"
                                            >
                                                {column.title}
                                                <ChevronDown className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                            </button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="start">
                                            {!fixedOrder && i > 0 ? (
                                                <DropdownMenuItem onSelect={() => onChange(moveColumn(columns, column.key, -1))}>
                                                    <ArrowLeft aria-hidden />
                                                    {t('sheets.save.how.left')}
                                                </DropdownMenuItem>
                                            ) : null}
                                            {!fixedOrder && i < shown.length - 1 ? (
                                                <DropdownMenuItem onSelect={() => onChange(moveColumn(columns, column.key, 1))}>
                                                    <ArrowRight aria-hidden />
                                                    {t('sheets.save.how.right')}
                                                </DropdownMenuItem>
                                            ) : null}
                                            <DropdownMenuItem onSelect={() => onChange(columns.filter((key) => key !== column.key))}>
                                                <X aria-hidden />
                                                {t('sheets.save.how.remove')}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {preview.rows.map((row, r) => (
                            <tr key={preview.codes[r] ?? r} className="igr:last:[&>*]:border-b-0">
                                <RowNumber n={r + 2} />
                                {/* El código es largo y no le dice nada a nadie: recortado, lo que se ve son los datos. */}
                                <td className={cn(CELL, 'igr:py-2 igr:text-muted-foreground')}>
                                    <span className="igr:block igr:w-20 igr:truncate" title={preview.codes[r]}>
                                        {preview.codes[r]}
                                    </span>
                                </td>
                                {shown.map((column) => (
                                    <td key={column.key} className={cn(CELL, 'igr:py-2', isFigure(column) && 'igr:text-right igr:tabular-nums')}>
                                        <span className="igr:block igr:max-w-52 igr:truncate" title={row[at.get(column.key) ?? -1]}>
                                            {row[at.get(column.key) ?? -1]}
                                        </span>
                                    </td>
                                ))}
                            </tr>
                        ))}
                        {preview.rows.length === 0 ? (
                            <tr>
                                <RowNumber n={2} last />
                                <td colSpan={shown.length + 1} className="igr:px-2.5 igr:py-3 igr:text-muted-foreground">
                                    {/* En el celular la tabla es más ancha que la pantalla: el aviso se lee sin correrla. */}
                                    <span className="igr:block igr:max-w-[calc(100vw-9.5rem)] igr:sm:max-w-none">{t('sheets.save.how.empty')}</span>
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </HScroll>
            {others.length > 0 ? (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button type="button" size="sm" variant="ghost" className="igr:-ml-1">
                            <Plus aria-hidden />
                            {t('sheets.save.how.add')}
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start">
                        {others.map((column) => (
                            <DropdownMenuItem key={column.key} onSelect={() => onChange([...columns, column.key])}>
                                {column.title}
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            ) : (
                <p className="igr:text-caption igr:text-muted-foreground">{t('sheets.save.how.allIn')}</p>
            )}
        </div>
    );
}

/** El número de la fila, como en una hoja. */
function RowNumber({ n, last = false }: { n: number; last?: boolean }) {
    return (
        <td aria-hidden className={cn('igr:w-9 igr:border-r igr:border-b igr:bg-muted/70 igr:px-2 igr:text-center igr:text-caption igr:text-muted-foreground igr:tabular-nums', last && 'igr:border-b-0')}>
            {n}
        </td>
    );
}
