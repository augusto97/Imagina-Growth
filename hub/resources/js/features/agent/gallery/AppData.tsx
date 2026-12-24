import type { UseQueryResult } from '@tanstack/react-query';
import { ArrowRight, Plus, RefreshCw, Search, Trash2 } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { ACTION_LIMITS, FIELD_TYPES, slugKey } from '../actions';
import { useAppOptions } from './api';
import { GoneColumns, PreviewTable, SayColumns } from './Columns';
import { DataText, type DataWord } from './DataText';
import { AskedDetails, FillColumns, FreeColumns, type ProblemAt } from './Fill';
import { addAsked, dropAsked, GALLERY_LIMITS, knownOfApp, moveColumn, pickOption, replaceColumn, sampleOf, split, troubleOf } from './model';
import { ProblemNote } from './ProblemNote';
import { type AppDraft, type AppInput, type AppOption, type AppOptions, type AppTable, type AskedDraft, type GalleryApp, SOURCES, type Trouble } from './types';
import { StepTitle } from './Wizard';

/* Segundo paso de una app de la lista (0.90.0): lo que se elige allá (el tablero, la base), las columnas o los datos, y el mensaje que se arma con ellos. */

type SetDraft = (change: (draft: AppDraft) => AppDraft) => void;

/** Con qué se le pregunta a la otra app: lo mismo para cada lista. `round` cambia con la clave y no la lleva. */
export interface Asking {
    screen: string;
    round: string;
    /** ¿Ya está la clave? */
    enabled: boolean;
    action: string | null;
}

export interface DataProps {
    app: GalleryApp;
    draft: AppDraft;
    setDraft: SetDraft;
    asking: Asking;
    table: UseQueryResult<AppOptions & AppTable>;
    problemAt: ProblemAt;
    onFix: (trouble: Trouble) => void;
    /** Volver al paso de la clave. */
    onConnect: () => void;
    chat: readonly DataWord[];
}

export function DataStep(props: DataProps) {
    const { t } = useTranslation();
    const { app, asking, onConnect } = props;
    const mode = app.columns?.mode ?? 'fields';
    const choices = app.inputs.filter((i) => i.type === 'choice');
    const reads = choices.length > 0 || app.columns?.reads === true;
    return (
        <>
            <StepTitle title={t(`actionGallery.data.${mode}.title`, { app: app.app })} help={t(`actionGallery.data.${mode}.help`, { app: app.app })} />
            {reads && !asking.enabled ? (
                <Callout
                    tone="info"
                    action={
                        <Button type="button" size="sm" variant="outline" onClick={onConnect}>
                            {t('actionGallery.data.toConnect')}
                            <ArrowRight aria-hidden />
                        </Button>
                    }
                >
                    {t('actionGallery.data.noKey', { app: app.app })}
                </Callout>
            ) : (
                <>
                    {choices.map((input) => (
                        <ChoiceField key={input.key} input={input} {...props} />
                    ))}
                    {app.columns !== null ? <ColumnsPart {...props} /> : null}
                </>
            )}
            {app.columns === null ? <FieldsPart {...props} /> : null}
        </>
    );
}

/** Lo que falló al preguntarle a esa app. */
function Asked({ error, busy, onRetry, onFix }: { error: unknown; busy: boolean; onRetry: () => void; onFix: (trouble: Trouble) => void }) {
    const trouble = troubleOf(error);
    if (trouble === null) return <ErrorState error={error} onRetry={onRetry} />;
    // Lo que se arregla en la otra app no cambia nada aquí: hace falta volver a preguntarle.
    const here = trouble.fix === 'choose' || trouble.fix === 'columns' || trouble.fix === 'share' || trouble.fix === 'text';
    return <ProblemNote trouble={here ? { ...trouble, fix: 'retry' } : trouble} busy={busy} onFix={() => (here || trouble.fix === 'retry' ? onRetry() : onFix(trouble))} />;
}

/** Algo que se elige de una lista de esa app: se busca por su nombre si allá hay muchas, y se escribe si la clave no alcanza para traerlas. */
function ChoiceField({ input, app, draft, setDraft, asking, problemAt, onFix }: DataProps & { input: AppInput }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [typed, setTyped] = useState('');
    const [query, setQuery] = useState<string | null>(null);
    const after = input.after === null ? null : (draft.inputs[input.after] ?? '');
    const value = draft.inputs[input.key] ?? '';
    const enabled = asking.enabled && after !== '' && (input.search === null || query !== null);
    const list = useAppOptions(workspace.id, {
        screen: asking.screen,
        input: input.key,
        round: [asking.round, after ?? '', query ?? ''].join('#'),
        enabled,
        body: { template: draft.template, inputs: draft.inputs, ...(query === null ? {} : { query }), ...(asking.action === null ? {} : { action: asking.action }) },
    });
    const label = draft.labels[input.key] ?? null;
    const pick = (option: AppOption | null) => setDraft((d) => pickOption(app, d, input.key, option));
    // Lo elegido sigue en la lista aunque no se haya podido traer otra vez.
    const found = list.data?.options ?? [];
    const options = value === '' || found.some((o) => o.value === value) ? found : [{ value, label: label ?? value, hint: null, with: null }, ...found];
    const besides = app.inputs.filter((i) => i.with === input.key);
    const search = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (typed.trim() !== '') setQuery(typed.trim());
    };

    if (after === '') return null;
    return (
        <div className="igr:space-y-3">
            {input.search !== null ? (
                <form onSubmit={search} noValidate>
                    <Field label={input.search}>
                        {(a) => (
                            <div className="igr:flex igr:gap-2">
                                <Input {...a} type="search" enterKeyHint="search" value={typed} onChange={(e) => setTyped(e.target.value)} />
                                <Button type="submit" variant="outline" loading={list.isFetching}>
                                    <Search aria-hidden />
                                    {t('actionGallery.data.search')}
                                </Button>
                            </div>
                        )}
                    </Field>
                </form>
            ) : null}
            {list.isLoading ? <Skeleton className="igr:h-14 igr:w-full" /> : null}
            {blockedByError(list) ? <Asked error={list.error} busy={list.isFetching} onRetry={() => void list.refetch()} onFix={onFix} /> : null}
            {list.data?.empty ? (
                <Callout
                    tone="warning"
                    action={
                        <Button type="button" size="sm" variant="outline" loading={list.isFetching} onClick={() => void list.refetch()}>
                            {t('actionGallery.fix.retry')}
                        </Button>
                    }
                >
                    {list.data.empty}
                </Callout>
            ) : null}
            {list.data?.manual && input.manual !== null ? (
                <Field label={input.manual.label} hint={input.manual.help} error={problemAt(`inputs.${input.key}`)}>
                    {(a) => (
                        <Input {...a} value={value} autoComplete="off" spellCheck={false} onChange={(e) => pick(e.target.value === '' ? null : { value: e.target.value, label: e.target.value, hint: null, with: Object.fromEntries(besides.map((b) => [b.key, draft.inputs[b.key] ?? ''])) })} />
                    )}
                </Field>
            ) : options.length > 0 ? (
                <Field label={input.label} hint={options.find((o) => o.value === value)?.hint ?? undefined} error={problemAt(`inputs.${input.key}`)}>
                    {(a) => (
                        <div className="igr:flex igr:gap-2">
                            <Select {...a} value={value} onChange={(e) => pick(options.find((o) => o.value === e.target.value) ?? null)}>
                                <option value="">{t('actionGallery.data.pick')}</option>
                                {options.map((o) => (
                                    <option key={o.value} value={o.value}>
                                        {o.hint ? `${o.label} (${o.hint})` : o.label}
                                    </option>
                                ))}
                            </Select>
                            <Button type="button" variant="outline" size="icon" loading={list.isFetching} disabled={!enabled} aria-label={t('actionGallery.data.reread', { app: app.app })} title={t('actionGallery.data.reread', { app: app.app })} onClick={() => void list.refetch()}>
                                <RefreshCw aria-hidden />
                            </Button>
                        </div>
                    )}
                </Field>
            ) : problemAt(`inputs.${input.key}`) !== undefined && !list.isFetching && !list.data?.empty ? (
                <p className="igr:text-support igr:text-destructive" role="alert">
                    {problemAt(`inputs.${input.key}`)}
                </p>
            ) : null}
            {list.data?.manual
                ? besides.map((b) => (
                      <Field key={b.key} label={b.label} hint={b.help ?? undefined} optional={b.optional} error={problemAt(`inputs.${b.key}`)}>
                          {(a) => <Input {...a} value={draft.inputs[b.key] ?? ''} autoComplete="off" spellCheck={false} onChange={(e) => setDraft((d) => ({ ...d, inputs: { ...d.inputs, [b.key]: e.target.value } }))} />}
                      </Field>
                  ))
                : null}
        </div>
    );
}

/** Las columnas: las que puede decir, las que se llenan o los datos que se le mandan. */
function ColumnsPart({ app, draft, setDraft, table, problemAt, onFix }: DataProps) {
    const { t } = useTranslation();
    const rules = app.columns;
    if (rules === null) return null;
    const setFilled = (filled: AppDraft['filled']) => setDraft((d) => ({ ...d, filled }));
    const setSaid = (said: AppDraft['said']) => setDraft((d) => ({ ...d, said }));
    if (!rules.reads) {
        return <FreeColumns filled={draft.filled} onChange={setFilled} sources={SOURCES.filter((s) => s !== 'code')} asks={FIELD_TYPES} problemAt={problemAt} max={GALLERY_LIMITS.appColumns} words="app" />;
    }
    if (blockedByError(table)) return <Asked error={table.error} busy={table.isFetching} onRetry={() => void table.refetch()} onFix={onFix} />;
    // Todavía falta elegir de dónde salen (la base): no hay nada que esperar.
    if (table.data === undefined) return table.isFetching ? <Skeleton className="igr:h-56 igr:w-full igr:rounded-xl" /> : null;
    const again = (
        <Button type="button" size="sm" variant="ghost" loading={table.isFetching} onClick={() => void table.refetch()}>
            <RefreshCw aria-hidden />
            {t('actionGallery.data.reread', { app: app.app })}
        </Button>
    );
    const known = knownOfApp(rules, table.data);
    const any = '*' in rules.types;
    const empty = table.data.empty ? (
        <Callout tone="warning" action={again}>
            {table.data.empty}
        </Callout>
    ) : null;
    if (rules.mode === 'say') {
        if (known.length === 0) return empty;
        const { gone } = split(draft.said, known, true);
        const unread = table.data.columns.filter((c) => !c.usable);
        const chosen = (title: string) => draft.said.find((x) => x.title === title);
        return (
            <>
                <div className="igr:-mb-2 igr:flex igr:justify-end">{again}</div>
                <GoneColumns app={app.app} gone={gone} known={known} onReplace={(c, to) => setSaid(replaceColumn(draft.said, c, to))} onRemove={(c) => setSaid(draft.said.filter((x) => x !== c))} />
                <SayColumns known={known} said={draft.said} max={1} problem={problemAt('columns')} onChange={setSaid} />
                {unread.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.say.unread', { count: unread.length, list: unread.map((c) => c.title).join(', ') })}</p> : null}
                <section className="igr:space-y-2">
                    <h4 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.say.look')}</h4>
                    <PreviewTable
                        label={t('actionGallery.say.look')}
                        columns={table.data.columns.map((c) => ({ key: c.title, name: c.title, off: chosen(c.title) === undefined, search: chosen(c.title)?.search === true }))}
                        rows={table.data.rows}
                    />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.say.never')}</p>
                </section>
            </>
        );
    }
    const seen = split(draft.filled, known, true);
    return (
        <>
            {empty ?? <div className="igr:-mb-2 igr:flex igr:justify-end">{again}</div>}
            {any ? null : <GoneColumns app={app.app} gone={seen.gone} known={known} onReplace={(c, to) => setFilled(moveColumn(draft.filled, c, to, known))} onRemove={(c) => setFilled(draft.filled.filter((x) => x !== c))} />}
            {known.length > 0 ? <FillColumns known={known} filled={draft.filled} onChange={setFilled} problemAt={problemAt} closed={t('actionGallery.fill.closed')} /> : null}
            {any ? (
                <div className="igr:space-y-2">
                    {known.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.fill.unseen', { app: app.app })}</p> : null}
                    <FreeColumns
                        filled={draft.filled}
                        onChange={setFilled}
                        sources={rules.types['*']?.sources ?? SOURCES}
                        asks={rules.types['*']?.asks ?? FIELD_TYPES}
                        problemAt={problemAt}
                        max={GALLERY_LIMITS.appColumns}
                        words="table"
                        only={known.length > 0 ? (c) => !seen.kept.includes(c) : undefined}
                    />
                </div>
            ) : null}
        </>
    );
}

/** Lo que pregunta el agente y el mensaje que se arma con eso. */
function FieldsPart({ app, draft, setDraft, problemAt, chat }: DataProps) {
    const { t } = useTranslation();
    const words: DataWord[] = [...draft.fields.map((f) => ({ key: f.key, label: f.label, sample: sampleOf(f) === '' ? f.label : sampleOf(f) })), ...chat];
    const fixed = (f: AskedDraft) => app.fields.some((x) => x.key === f.key && x.fixed);
    return (
        <>
            <section className="igr:space-y-2">
                <h4 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.asked.title')}</h4>
                <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.asked.titleHelp')}</p>
                {draft.fields.length > 0 ? (
                    <ul className="igr:divide-y igr:rounded-xl igr:border igr:bg-card">
                        {draft.fields.map((f, i) => (
                            <li key={f.key} className="igr:flex igr:items-start igr:gap-2 igr:px-3.5 igr:py-3">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-support igr:font-medium igr:break-words igr:text-foreground">{f.label === '' ? t('actionGallery.asked.thisOne') : f.label}</p>
                                    {f.description !== '' ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{f.description}</p> : null}
                                    <AskedDetails
                                        field={f}
                                        asks={FIELD_TYPES}
                                        at={`fields.${String(i)}`}
                                        problemAt={problemAt}
                                        onChange={(patch) => setDraft((d) => ({ ...d, fields: d.fields.map((x) => (x.key === f.key ? { ...x, ...patch } : x)) }))}
                                    />
                                </div>
                                {fixed(f) ? null : (
                                    <Button type="button" variant="ghost" size="icon" className="igr:-mr-1.5 igr:text-muted-foreground" aria-label={t('actionGallery.asked.remove', { name: f.label })} onClick={() => setDraft((d) => dropAsked(d, f.key))}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                ) : null}
                {app.texts.length > 0 && draft.fields.length < ACTION_LIMITS.fields ? <AddAsked onAdd={(label) => setDraft((d) => addAsked(app, d, label))} taken={draft.fields} /> : null}
            </section>
            {app.texts.map((text) => (
                <DataText
                    key={text.key}
                    label={text.label}
                    optional={text.optional}
                    error={problemAt(`texts.${text.key}`)}
                    value={draft.texts[text.key] ?? ''}
                    lines={text.lines}
                    words={words}
                    onChange={(value) => setDraft((d) => ({ ...d, texts: { ...d.texts, [text.key]: value } }))}
                />
            ))}
        </>
    );
}

function AddAsked({ onAdd, taken }: { onAdd: (label: string) => void; taken: readonly AskedDraft[] }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [label, setLabel] = useState('');
    const again = taken.some((f) => slugKey(f.label) === slugKey(label) && label.trim() !== '');
    if (!open) {
        return (
            <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>
                <Plus aria-hidden />
                {t('actionGallery.asked.add')}
            </Button>
        );
    }
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (label.trim() === '' || again) return;
        onAdd(label);
        setLabel('');
        setOpen(false);
    };
    return (
        <form onSubmit={submit} noValidate>
            <Field label={t('actionGallery.asked.addLabel')} hint={t('actionGallery.asked.addHelp')} error={again ? t('actionGallery.problems.repeated') : undefined}>
                {(a) => (
                    <div className="igr:flex igr:gap-2">
                        <Input {...a} autoFocus value={label} maxLength={ACTION_LIMITS.fieldLabel} placeholder={t('actionGallery.asked.addPlaceholder')} onChange={(e) => setLabel(e.target.value)} />
                        <Button type="submit" variant="outline" disabled={label.trim() === ''}>
                            {t('actionGallery.asked.addButton')}
                        </Button>
                    </div>
                )}
            </Field>
        </form>
    );
}
