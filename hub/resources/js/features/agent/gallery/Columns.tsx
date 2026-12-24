import { Search } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Checkbox, Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { cn } from '@/lib/cn';
import { toggleSay, toggleSearch } from './model';
import type { KnownColumn, SaidColumn } from './types';

/* Las columnas de una hoja o de la tabla de otra app (0.90.0): cómo se ven y cuáles puede decir el agente. Las que se llenan están en `Fill.tsx`. */

/** El título con su letra si hay otra que se llama igual. */
export function useColumnName(): (c: { title: string; of: number; letter?: string | null }) => string {
    const { t } = useTranslation();
    return (c) => (c.of > 1 && c.letter ? t('actionGallery.columns.twin', { title: c.title, letter: c.letter }) : c.title);
}

export interface PreviewColumn {
    key: string;
    name: string;
    /** El agente no la ve: sale tachada. */
    off?: boolean;
    /** Por ella busca. */
    search?: boolean;
}

/** Las primeras filas, como están. Lo tachado es lo que el agente no sabe. */
export function PreviewTable({ label, columns, rows }: { label: string; columns: readonly PreviewColumn[]; rows: readonly (readonly string[])[] }) {
    const { t } = useTranslation();
    if (columns.length === 0) return null;
    return (
        <div className="igr:overflow-hidden igr:rounded-xl igr:border">
            <Table aria-label={label}>
                <THead>
                    <TR>
                        {columns.map((c) => (
                            <TH key={c.key} className={cn('igr:whitespace-nowrap', c.off && 'igr:line-through igr:opacity-70')}>
                                {c.search ? <Search className="igr:mr-1 igr:inline igr:size-3 igr:text-primary" aria-hidden /> : null}
                                {c.name}{' '}
                                {c.off || c.search ? <span className="igr:sr-only">{t(c.off ? 'actionGallery.preview.off' : 'actionGallery.preview.search')}</span> : null}
                            </TH>
                        ))}
                    </TR>
                </THead>
                <TBody>
                    {rows.map((cells, i) => (
                        <TR key={i}>
                            {columns.map((c, j) => (
                                <TD key={c.key} title={cells[j]} className={cn('igr:max-w-44 igr:truncate', c.off && 'igr:text-muted-foreground igr:line-through igr:opacity-70')}>
                                    {cells[j]}
                                </TD>
                            ))}
                        </TR>
                    ))}
                </TBody>
            </Table>
        </div>
    );
}

/** Más de estas no caben de un vistazo: las demás, al tocar «Ver todas». */
const CHIPS = 8;

/** Por cuál busca y cuáles puede decir. Lo que no se marca no sale nunca de la hoja, aunque el cliente lo pida. */
export function SayColumns({
    known,
    said,
    max,
    onChange,
    problem,
}: {
    known: readonly KnownColumn[];
    said: readonly SaidColumn[];
    max: number;
    onChange: (said: SaidColumn[]) => void;
    problem: string | undefined;
}) {
    const { t } = useTranslation();
    const name = useColumnName();
    const [all, setAll] = useState(false);
    const chosen = (c: KnownColumn) => said.find((x) => x.title === c.title && x.n === c.n);
    const by = said.filter((c) => c.search).length;
    // Las que sirven para buscar van primero: con muchas columnas, las demás esperan detrás de un botón.
    const likely = [...known].sort((a, b) => rank(a, chosen(a)?.search) - rank(b, chosen(b)?.search));
    const shown = all || known.length <= CHIPS + 2 ? likely : likely.slice(0, CHIPS);
    const risky = known.filter((c) => c.say === 'private' && chosen(c) !== undefined);
    return (
        <>
            <fieldset className="igr:min-w-0 igr:space-y-2">
                <legend className="igr:text-support igr:font-semibold igr:text-foreground">{t(max === 1 ? 'actionGallery.say.byOne' : 'actionGallery.say.by')}</legend>
                <p className="igr:text-caption igr:text-muted-foreground">{t(max === 1 ? 'actionGallery.say.byOneHelp' : 'actionGallery.say.byHelp', { max })}</p>
                <ChipGroup label={t('actionGallery.say.by')}>
                    {shown.map((c) => {
                        const on = chosen(c)?.search === true;
                        return (
                            <Chip key={`${c.title}#${String(c.n)}`} pressed={on} icon={on ? Search : undefined} disabled={!on && max > 1 && by >= max} onClick={() => onChange(toggleSearch(said, c, known, max))}>
                                {name(c)}
                            </Chip>
                        );
                    })}
                    {shown.length < known.length ? (
                        <Button type="button" size="sm" variant="ghost" onClick={() => setAll(true)}>
                            {t('actionGallery.say.all', { count: known.length })}
                        </Button>
                    ) : null}
                </ChipGroup>
                <FieldError message={problem} />
            </fieldset>
            <fieldset className="igr:min-w-0 igr:space-y-2">
                <legend className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.say.what')}</legend>
                <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.say.whatHelp')}</p>
                <ul className="igr:grid igr:gap-x-3 igr:gap-y-1 igr:sm:grid-cols-2">
                    {known.map((c) => {
                        const now = chosen(c);
                        return (
                            <li key={`${c.title}#${String(c.n)}`}>
                                <label className={cn('igr:flex igr:min-h-11 igr:items-start igr:gap-2.5 igr:rounded-lg igr:px-2 igr:py-2 igr:transition-colors', now?.search ? 'igr:cursor-default' : 'igr:cursor-pointer igr:hover:bg-muted/50')}>
                                    {/* Por la que busca siempre se dice: el cliente la nombró. */}
                                    <Checkbox className="igr:mt-0.5" checked={now !== undefined} disabled={now?.search === true} onChange={() => onChange(toggleSay(said, c, known))} />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-support igr:font-medium igr:break-words igr:text-foreground">{name(c)}</span>
                                        <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">
                                            {now?.search ? t('actionGallery.say.searchedBy') : c.example !== '' ? t('actionGallery.columns.example', { value: c.example }) : t('actionGallery.columns.noExample')}
                                        </span>
                                    </span>
                                    {c.say === 'private' ? <span className="igr:shrink-0 igr:text-caption igr:font-medium igr:text-warning">{t('actionGallery.say.private')}</span> : null}
                                </label>
                            </li>
                        );
                    })}
                </ul>
            </fieldset>
            {risky.length > 0 ? <Callout tone="warning">{t('actionGallery.say.risky', { count: risky.length, list: risky.map((c) => `«${name(c)}»`).join(', ') })}</Callout> : null}
        </>
    );
}

const RANK = { name: 1, code: 2, say: 3, private: 5 } as const;
const rank = (c: KnownColumn, chosen: boolean | undefined): number => (chosen ? 0 : c.say === null ? 4 : RANK[c.say]);

/**
 * Una columna elegida que ya no está en la hoja: se cambia por la que ahora hace lo mismo o se quita, sin volver a empezar. Con más de una, cada
 * una con su lista. `app`: en la tabla de otra app no siempre se sabe (una columna vacía en las primeras filas no se ve), así que avisa y no impide.
 */
export function GoneColumns<T extends { title: string }>({ gone, known, onReplace, onRemove, app }: { gone: readonly T[]; known: readonly KnownColumn[]; onReplace: (gone: T, to: KnownColumn) => void; onRemove: (gone: T) => void; app?: string }) {
    const { t } = useTranslation();
    if (gone.length === 0) return null;
    const list = gone.map((c) => `«${c.title}»`).join(', ');
    return (
        <Callout tone={app === undefined ? 'danger' : 'warning'} title={app === undefined ? t('actionGallery.gone.title', { count: gone.length, list }) : t('actionGallery.gone.unseen', { count: gone.length, list, app })}>
            <p>{t(app === undefined ? 'actionGallery.gone.help' : 'actionGallery.gone.unseenHelp')}</p>
            <ul className="igr:mt-2 igr:space-y-2">
                {gone.map((c, i) => (
                    <li key={`${c.title}-${String(i)}`}>
                        <GoneRow title={c.title} known={known} onReplace={(to) => onReplace(c, to)} onRemove={() => onRemove(c)} />
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

function GoneRow({ title, known, onReplace, onRemove }: { title: string; known: readonly KnownColumn[]; onReplace: (to: KnownColumn) => void; onRemove: () => void }) {
    const { t } = useTranslation();
    const name = useColumnName();
    const id = useId();
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
            <label htmlFor={id} className="igr:min-w-0 igr:text-support igr:font-medium igr:break-words igr:text-foreground">
                {t('actionGallery.gone.instead', { title })}
            </label>
            <Select
                id={id}
                value=""
                className="igr:w-auto igr:max-w-full igr:min-w-44 igr:flex-1"
                onChange={(e) => {
                    const to = known[Number(e.target.value)];
                    if (to) onReplace(to);
                }}
            >
                <option value="">{t('actionGallery.gone.pick')}</option>
                {known.map((c, i) => (
                    <option key={`${c.title}#${String(c.n)}`} value={i}>
                        {name(c)}
                    </option>
                ))}
            </Select>
            <Button type="button" size="sm" variant="ghost" onClick={onRemove}>
                {t('actionGallery.gone.remove')}
            </Button>
        </div>
    );
}
