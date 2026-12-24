import { Plus, Trash2 } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { cn } from '@/lib/cn';
import { ACTION_LIMITS, FIELD_TYPES, type FieldType } from '../actions';
import { useColumnName } from './Columns';
import { askedList, changeAsked, changeFree, changeSource, freeColumn, GALLERY_LIMITS, renameFree, START_COLUMNS, startColumns, STARTS } from './model';
import type { AskedDraft, FilledColumn, KnownColumn, Source } from './types';

/*
 * Qué va en cada columna al anotar o al mandar datos a otra app (0.90.0): lo que pregunta el agente y lo que pone la app. `FillColumns`, las que ya
 * existen; `FreeColumns`, las que escribe la persona (una pestaña vacía o los datos que recibe un Zap).
 */

export type ProblemAt = (path: string) => string | undefined;

/** Qué va ahí: lo pregunta el agente, lo pone la app o nada. */
function SourceSelect({ id, label, value, sources, empty, onChange }: { id: string; label: string; value: Source | null; sources: readonly Source[]; empty: boolean; onChange: (source: Source | null) => void }) {
    const { t } = useTranslation();
    return (
        <Select id={id} aria-label={label} value={value ?? ''} onChange={(e) => onChange(e.target.value === '' ? null : (e.target.value as Source))}>
            {empty ? <option value="">{t('actionGallery.sources.none')}</option> : null}
            {sources.map((s) => (
                <option key={s} value={s}>
                    {t(`actionGallery.sources.${s}`)}
                </option>
            ))}
        </Select>
    );
}

/** Cómo pregunta ese dato: casi siempre sirve como viene, así que va plegado. */
export function AskedDetails({ field, asks, at, problemAt, onChange }: { field: AskedDraft; asks: readonly FieldType[]; at: string; problemAt: ProblemAt; onChange: (patch: Partial<AskedDraft>) => void }) {
    const { t } = useTranslation();
    const wrong = [problemAt(`${at}.label`), problemAt(`${at}.options`), problemAt(`${at}.description`)].some((x) => x !== undefined);
    const sum = [t(`agent.actions.types.${field.type}`), t(field.required ? 'actionGallery.asked.required' : 'actionGallery.asked.optional')].join(' · ');
    // Con algo por arreglar se abre; al corregirlo se queda como estaba, para no cerrarse mientras se escribe.
    const [opened, setOpened] = useState(wrong);
    if (wrong && !opened) setOpened(true);
    return (
        <InlineFold
            defaultOpen={opened}
            label={
                <span className="igr:text-caption igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{t('actionGallery.asked.how', { name: field.label === '' ? t('actionGallery.asked.thisOne') : field.label })}</span> {sum}
                </span>
            }
        >
            <AskedForm field={field} asks={asks} at={at} problemAt={problemAt} onChange={onChange} />
        </InlineFold>
    );
}

export function AskedForm({ field, asks, at, problemAt, onChange }: { field: AskedDraft; asks: readonly FieldType[]; at: string; problemAt: ProblemAt; onChange: (patch: Partial<AskedDraft>) => void }) {
    const { t } = useTranslation();
    const types = asks.length === 0 ? FIELD_TYPES : asks;
    return (
        <div className="igr:mt-2 igr:space-y-3 igr:rounded-lg igr:bg-muted/40 igr:p-3">
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,1fr)_10rem]">
                <Field label={t('actionGallery.asked.label')} hint={t('actionGallery.asked.labelHelp')} error={problemAt(`${at}.label`)}>
                    {(a) => <Input {...a} value={field.label} maxLength={ACTION_LIMITS.fieldLabel} onChange={(e) => onChange({ label: e.target.value })} />}
                </Field>
                <Field label={t('actionGallery.asked.type')}>
                    {(a) => (
                        <Select {...a} value={field.type} onChange={(e) => onChange({ type: e.target.value as FieldType, example: '' })}>
                            {types.map((x) => (
                                <option key={x} value={x}>
                                    {t(`agent.actions.types.${x}`)}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>
            {field.type === 'enum' ? (
                <Field label={t('actionGallery.asked.options')} hint={t('agent.actions.help.options', { max: ACTION_LIMITS.options })} error={problemAt(`${at}.options`)}>
                    {(a) => <Input {...a} value={field.options} placeholder={t('agent.actions.placeholders.options')} onChange={(e) => onChange({ options: e.target.value })} />}
                </Field>
            ) : null}
            <Field label={t('actionGallery.asked.help')} hint={t('actionGallery.asked.helpHint')} error={problemAt(`${at}.description`)} optional>
                {(a) => <Textarea {...a} rows={2} className="igr:min-h-0" value={field.description} placeholder={t('actionGallery.asked.helpPlaceholder')} onChange={(e) => onChange({ description: e.target.value })} />}
            </Field>
            <label className="igr:flex igr:items-start igr:gap-2.5 igr:text-support">
                <Checkbox className="igr:mt-0.5" checked={field.required} onChange={(e) => onChange({ required: e.target.checked })} />
                <span>
                    <span className="igr:font-medium igr:text-foreground">{t('actionGallery.asked.needed')}</span>
                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('actionGallery.asked.neededHelp')}</span>
                </span>
            </label>
            {field.type === 'boolean' ? null : (
                <label className="igr:flex igr:items-start igr:gap-2.5 igr:text-support">
                    <Checkbox className="igr:mt-0.5" checked={field.from_customer} onChange={(e) => onChange({ from_customer: e.target.checked })} />
                    <span>
                        <span className="igr:font-medium igr:text-foreground">{t('actionGallery.asked.said')}</span>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('actionGallery.asked.saidHelp')}</span>
                    </span>
                </label>
            )}
        </div>
    );
}

const ROW = 'igr:grid igr:gap-x-4 igr:gap-y-2 igr:px-3.5 igr:py-3 igr:sm:grid-cols-[minmax(0,1fr)_15rem] igr:sm:items-center';

/** Todas las columnas que ya existen, en su orden, y qué va en cada una. La que queda en «Nada» la llena el negocio. */
export function FillColumns({
    known,
    filled,
    onChange,
    problemAt,
    closed,
}: {
    known: readonly KnownColumn[];
    filled: readonly FilledColumn[];
    onChange: (filled: FilledColumn[]) => void;
    problemAt: ProblemAt;
    /** Qué decir de las que esa app no deja llenar. */
    closed?: string;
}) {
    const { t } = useTranslation();
    const name = useColumnName();
    const base = useId();
    const open = known.filter((c) => c.sources.length > 0);
    const shut = known.filter((c) => c.sources.length === 0);
    return (
        <fieldset className="igr:min-w-0 igr:space-y-2">
            <legend className="igr:sr-only">{t('actionGallery.fill.legend')}</legend>
            <FieldError message={problemAt('columns')} />
            <ul className="igr:divide-y igr:rounded-xl igr:border igr:bg-card">
                {open.map((c, i) => {
                    const at = filled.findIndex((x) => x.title === c.title && x.n === c.n);
                    const now = filled[at];
                    const id = `${base}-${String(i)}`;
                    return (
                        <li key={`${c.title}#${String(c.n)}`}>
                            <div className={ROW}>
                                <label htmlFor={id} className="igr:min-w-0">
                                    <span className={cn('igr:block igr:text-support igr:font-medium igr:break-words', now ? 'igr:text-foreground' : 'igr:text-muted-foreground')}>{name(c)}</span>
                                    {c.example !== '' ? <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{t('actionGallery.columns.example', { value: c.example })}</span> : null}
                                </label>
                                <SourceSelect id={id} label={t('actionGallery.fill.goes', { title: name(c) })} value={now?.source ?? null} sources={c.sources} empty onChange={(s) => onChange(changeSource(filled, c, s, known))} />
                                {now?.field ? (
                                    <div className="igr:sm:col-span-2">
                                        <AskedDetails field={now.field} asks={c.asks} at={`columns.${String(at)}.field`} problemAt={problemAt} onChange={(patch) => onChange(changeAsked(filled, now.id, patch))} />
                                    </div>
                                ) : null}
                            </div>
                        </li>
                    );
                })}
            </ul>
            {shut.length > 0 && closed !== undefined ? (
                <p className="igr:text-caption igr:text-muted-foreground">
                    {closed} {shut.map((c) => name(c)).join(', ')}.
                </p>
            ) : null}
        </fieldset>
    );
}

/** Las columnas que escribe la persona: su nombre y qué va en cada una. */
export function FreeColumns({
    filled,
    onChange,
    sources,
    asks,
    problemAt,
    max,
    words,
    starts = false,
    only,
}: {
    filled: readonly FilledColumn[];
    onChange: (filled: FilledColumn[]) => void;
    sources: readonly Source[];
    asks: readonly FieldType[];
    problemAt: ProblemAt;
    max: number;
    /** Cómo se nombran: columnas de una hoja, de la tabla de otra app o datos que recibe. */
    words: 'sheet' | 'table' | 'app';
    /** ¿Ofrecer un ejemplo para empezar? */
    starts?: boolean;
    /** Cuáles se escriben aquí, si las demás salen aparte. */
    only?: (column: FilledColumn) => boolean;
}) {
    const { t } = useTranslation();
    const base = useId();
    const [added, setAdded] = useState<number | null>(null);
    const add = () => {
        const next = freeColumn(filled, '');
        setAdded(next.id);
        onChange([...filled, next]);
    };
    if (starts && filled.length === 0) {
        return (
            <fieldset className="igr:min-w-0 igr:space-y-2">
                <legend className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.start.title')}</legend>
                <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.start.help')}</p>
                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                    {STARTS.map((s) => (
                        <button
                            key={s}
                            type="button"
                            onClick={() => onChange(startColumns(s, (word) => t(`actionGallery.start.columns.${word}`)))}
                            className="igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:text-left igr:shadow-xs igr:transition-colors igr:hover:border-primary/40 igr:hover:bg-muted/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                        >
                            <span className="igr:block igr:text-support igr:font-semibold igr:text-foreground">{t(`actionGallery.start.names.${s}`)}</span>
                            <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{START_COLUMNS[s].map((c) => t(`actionGallery.start.columns.${c.word}`)).join(' · ')}</span>
                        </button>
                    ))}
                </div>
                <Button type="button" size="sm" variant="ghost" onClick={add}>
                    <Plus aria-hidden />
                    {t('actionGallery.start.blank')}
                </Button>
                <FieldError message={problemAt('columns')} />
            </fieldset>
        );
    }
    const full = filled.length >= max;
    return (
        <fieldset className="igr:min-w-0 igr:space-y-2">
            <legend className="igr:sr-only">{t('actionGallery.fill.legend')}</legend>
            {only ? null : <FieldError message={problemAt('columns')} />}
            <ul className={cn('igr:divide-y igr:rounded-xl igr:border igr:bg-card', filled.some((c) => only?.(c) ?? true) ? null : 'igr:hidden')}>
                {filled.map((c, i) => {
                    if (only && !only(c)) return null;
                    const at = `columns.${String(i)}`;
                    const id = `${base}-${String(c.id)}`;
                    const wrong = problemAt(`${at}.title`);
                    const title = c.title.trim() === '' ? t('actionGallery.fill.unnamed', { n: i + 1 }) : c.title;
                    return (
                        <li key={c.id} className="igr:space-y-2 igr:px-3.5 igr:py-3">
                            <div className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-start igr:gap-2 igr:sm:grid-cols-[minmax(0,1fr)_14rem_auto]">
                                <div className="igr:min-w-0">
                                    <Input
                                        id={id}
                                        aria-label={t(`actionGallery.fill.name.${words}`, { n: i + 1 })}
                                        aria-invalid={wrong ? true : undefined}
                                        aria-describedby={wrong ? `${id}-error` : undefined}
                                        autoFocus={c.id === added}
                                        value={c.title}
                                        maxLength={GALLERY_LIMITS.columnTitle}
                                        placeholder={t(`actionGallery.fill.placeholder.${words}`)}
                                        onChange={(e) => onChange(renameFree(filled, c.id, e.target.value))}
                                    />
                                    <FieldError id={`${id}-error`} htmlFor={id} message={wrong} />
                                </div>
                                <Button type="button" variant="ghost" size="icon" className="igr:text-muted-foreground igr:sm:order-last" aria-label={t('actionGallery.fill.remove', { title })} onClick={() => onChange(filled.filter((x) => x.id !== c.id))}>
                                    <Trash2 aria-hidden />
                                </Button>
                                <div className="igr:col-span-2 igr:sm:col-span-1">
                                    <SourceSelect id={`${id}-source`} label={t('actionGallery.fill.goes', { title })} value={c.source} sources={sources} empty={false} onChange={(s) => (s === null ? undefined : onChange(changeFree(filled, c.id, s)))} />
                                </div>
                            </div>
                            {c.field ? <AskedDetails field={c.field} asks={asks} at={`${at}.field`} problemAt={problemAt} onChange={(patch) => onChange(changeAsked(filled, c.id, patch))} /> : null}
                        </li>
                    );
                })}
            </ul>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button type="button" size="sm" variant="outline" disabled={full} onClick={add}>
                    <Plus aria-hidden />
                    {t(`actionGallery.fill.add.${words}`)}
                </Button>
                {starts ? (
                    <Button type="button" size="sm" variant="ghost" onClick={() => onChange([])}>
                        {t('actionGallery.start.again')}
                    </Button>
                ) : null}
                <span className="igr:ml-auto igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('actionGallery.fill.asked', { count: askedList(filled).length, max: ACTION_LIMITS.fields })}</span>
            </div>
        </fieldset>
    );
}
