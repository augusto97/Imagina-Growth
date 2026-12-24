import { ArrowRight, RefreshCw } from 'lucide-react';
import type { UseMutationResult, UseQueryResult } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import type { SheetPick } from '@/features/sheets/api';
import { SheetChooser } from '@/features/sheets/SheetChooser';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { FIELD_TYPES } from '../actions';
import { GoneColumns, PreviewTable, SayColumns, useColumnName } from './Columns';
import { FillColumns, FreeColumns, type ProblemAt } from './Fill';
import { GALLERY_LIMITS, knownOfTable, moveColumn, replaceColumn, split, troubleOf } from './model';
import { ProblemNote } from './ProblemNote';
import { type SheetDraft, type SheetTable, type SheetUse, SOURCES } from './types';
import { StepTitle } from './Wizard';

/* Los dos primeros pasos de una acción de hojas (0.90.0): qué hoja y qué columnas. El tercero, la prueba, está en `SheetTests.tsx`. */

export interface TableRead {
    query: UseQueryResult<SheetTable>;
    reread: UseMutationResult<SheetTable, Error, void>;
}

type SetDraft = (patch: Partial<SheetDraft>) => void;

const useOf = (type: SheetUse) => (type === 'sheet_lookup' ? 'lookup' : 'append');

const cell = (cells: SheetTable['rows'][number]['cells'], index: number): string => (cells as Record<number, string | undefined>)[index] ?? '';

/** Qué hoja y cómo la vemos: los títulos, las primeras filas y lo que hay que saber de ella. */
export function SheetStep({ draft, onPick, onRow, read, error, round }: { draft: SheetDraft; onPick: (sheet: SheetPick | null) => void; onRow: (row: number) => void; read: TableRead; error: string | undefined; /** Cambia al empezar de cero: el selector también. */ round: number }) {
    const { t } = useTranslation();
    const use = useOf(draft.type);
    return (
        <>
            <StepTitle title={t(`actionGallery.sheet.${use}.title`)} help={t(`actionGallery.sheet.${use}.help`)} />
            <SheetChooser key={round} value={draft.sheet} onChange={onPick} error={error} />
            {draft.sheet === null ? null : <SheetLook draft={draft} read={read} onRow={onRow} />}
        </>
    );
}

function SheetLook({ draft, read, onRow }: { draft: SheetDraft; read: TableRead; onRow: (row: number) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const name = useColumnName();
    const { query, reread } = read;
    const table = query.data;
    const lookup = draft.type === 'sheet_lookup';
    if (blockedByError(query)) return <TableProblem read={read} />;
    if (table === undefined) return <Skeleton className="igr:h-40 igr:w-full igr:rounded-xl" />;
    const again = (
        <Button type="button" size="sm" variant="ghost" loading={reread.isPending} onClick={() => reread.mutate()}>
            <RefreshCw aria-hidden />
            {t('actionGallery.sheet.again')}
        </Button>
    );
    if (table.empty) {
        return (
            <Callout tone={lookup ? 'warning' : 'info'} title={t('actionGallery.sheet.emptyTitle')} action={again}>
                {t(lookup ? 'actionGallery.sheet.emptyLookup' : 'actionGallery.sheet.emptyAppend')}
            </Callout>
        );
    }
    const titled = table.titled || draft.row !== null;
    return (
        <section className="igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-1">
                <h4 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.sheet.look')}</h4>
                {again}
            </div>
            {titled ? null : (
                <Callout tone="warning" title={t('actionGallery.sheet.untitledTitle')}>
                    {t('actionGallery.sheet.untitledBody')}
                </Callout>
            )}
            <PreviewTable
                label={t('actionGallery.sheet.look')}
                columns={table.columns.map((c) => (c.title === '' ? { key: c.letter, name: t('actionGallery.columns.untitled', { letter: c.letter }), off: true } : { key: c.letter, name: name(c) }))}
                rows={table.rows.map((r) => table.columns.map((c) => cell(r.cells, c.index)))}
            />
            <p className="igr:text-caption igr:text-muted-foreground">
                {t('actionGallery.sheet.rows', { count: table.total, total: formatNumber(table.total, workspace.locale) })} {t('actionGallery.sheet.readAt', { when: formatRelative(table.read_at, workspace.locale) })}{' '}
                {lookup ? t('actionGallery.sheet.fresh') : null}
            </p>
            {table.title_rows.length > 1 ? (
                <InlineFold
                    key={String(titled)}
                    defaultOpen={!titled}
                    label={
                        <span className="igr:text-caption igr:text-muted-foreground">
                            {t('actionGallery.sheet.titlesAt', { row: table.header_row + 1 })} <span className="igr:font-medium igr:text-primary">{t('actionGallery.sheet.change')}</span>
                        </span>
                    }
                >
                    <Field label={t('actionGallery.sheet.titlesRow')} className="igr:mt-2">
                        {(a) => (
                            <Select {...a} value={table.header_row} onChange={(e) => onRow(Number(e.target.value))}>
                                {table.title_rows.map((r) => (
                                    <option key={r.row} value={r.row}>
                                        {t('actionGallery.sheet.row', { row: r.row + 1, text: r.text })}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                </InlineFold>
            ) : null}
            {lookup && table.cut ? <Callout tone="warning">{t('actionGallery.sheet.cut')}</Callout> : null}
            {table.wide ? <Callout tone="warning">{t('actionGallery.sheet.wide', { max: GALLERY_LIMITS.sheetColumns })}</Callout> : null}
            {lookup && table.carried > 0 ? <Callout tone="info">{t('actionGallery.sheet.carried', { count: table.carried, total: formatNumber(table.carried, workspace.locale) })}</Callout> : null}
            {lookup ? null : <Callout tone="neutral">{t('actionGallery.sheet.privacy')}</Callout>}
        </section>
    );
}

/** Por qué no se pudo leer, con su botón. */
function TableProblem({ read: { query } }: { read: TableRead }) {
    const { t } = useTranslation();
    const trouble = troubleOf(query.error);
    if (trouble === null) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    // Elegir otra hoja está justo arriba: el botón vuelve a intentarlo, que es lo que falta después de arreglarla en Google.
    const shown = trouble.fix === 'connect' ? trouble : { ...trouble, fix: 'retry' as const };
    return <ProblemNote title={t('sheets.cantOpen')} trouble={shown} busy={query.isFetching} onFix={() => void query.refetch()} />;
}

/** Qué columnas: por cuál busca y cuáles puede decir, o qué va en cada una. */
export function ColumnsStep({ draft, set, read, problemAt, onSheet }: { draft: SheetDraft; set: SetDraft; read: TableRead; problemAt: ProblemAt; /** Volver a elegir la hoja. */ onSheet: () => void }) {
    const { t } = useTranslation();
    const name = useColumnName();
    const { query } = read;
    const table = draft.sheet === null ? undefined : query.data;
    const use = useOf(draft.type);
    const title = <StepTitle title={t(`actionGallery.columns.${use}.title`)} help={t(`actionGallery.columns.${use}.help`)} />;
    if (draft.sheet === null) {
        return (
            <>
                {title}
                <Callout
                    tone="info"
                    action={
                        <Button type="button" size="sm" variant="outline" onClick={onSheet}>
                            {t('actionGallery.columns.pickSheet')}
                            <ArrowRight aria-hidden />
                        </Button>
                    }
                >
                    {t('actionGallery.columns.noSheet')}
                </Callout>
            </>
        );
    }
    if (table === undefined) {
        return (
            <>
                {title}
                {blockedByError(query) ? <TableProblem read={read} /> : <Skeleton className="igr:h-56 igr:w-full igr:rounded-xl" />}
            </>
        );
    }
    const known = knownOfTable(table);
    if (draft.type === 'sheet_lookup') {
        const { gone } = split(draft.said, known);
        const chosen = (c: { title: string; n: number }) => draft.said.find((x) => x.title === c.title && x.n === c.n);
        const shown = table.columns.filter((c) => c.title !== '');
        if (known.length === 0) {
            return (
                <>
                    {title}
                    <Callout tone="warning">{t('actionGallery.sheet.emptyLookup')}</Callout>
                </>
            );
        }
        return (
            <>
                {title}
                <GoneColumns gone={gone} known={known} onReplace={(c, to) => set({ said: replaceColumn(draft.said, c, to) })} onRemove={(c) => set({ said: draft.said.filter((x) => x !== c) })} />
                <SayColumns known={known} said={draft.said} max={GALLERY_LIMITS.search} problem={gone.length > 0 ? undefined : problemAt('columns')} onChange={(said) => set({ said })} />
                <section className="igr:space-y-2">
                    <h4 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.say.look')}</h4>
                    <PreviewTable
                        label={t('actionGallery.say.look')}
                        columns={shown.map((c) => ({ key: c.letter, name: name(c), off: chosen(c) === undefined, search: chosen(c)?.search === true }))}
                        rows={table.rows.map((r) => shown.map((c) => cell(r.cells, c.index)))}
                    />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.say.never')}</p>
                </section>
            </>
        );
    }
    const { gone } = split(draft.filled, known);
    const hasCode = draft.filled.some((c) => c.source === 'code');
    return (
        <>
            {title}
            {table.empty ? (
                <FreeColumns
                    filled={draft.filled}
                    onChange={(filled) => set({ filled })}
                    sources={SOURCES}
                    asks={FIELD_TYPES}
                    problemAt={problemAt}
                    max={GALLERY_LIMITS.sheetColumns}
                    words="sheet"
                    starts
                />
            ) : (
                <>
                    <GoneColumns gone={gone} known={known} onReplace={(c, to) => set({ filled: moveColumn(draft.filled, c, to, known) })} onRemove={(c) => set({ filled: draft.filled.filter((x) => x !== c) })} />
                    <FillColumns known={known} filled={draft.filled} problemAt={(path) => (path === 'columns' && gone.length > 0 ? undefined : problemAt(path))} onChange={(filled) => set({ filled })} />
                </>
            )}
            {draft.filled.length > 0 && !hasCode ? <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.fill.code')}</p> : null}
        </>
    );
}
