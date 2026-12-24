import { CircleCheck, Eye, FlaskConical, PencilLine, Search, SquareArrowOutUpRight, Undo2 } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useTryNote, useTrySearch, useUnnote } from './api';
import { AgentSays, ChatLook, CustomerSays } from './ChatLook';
import { saidRow, troubleOf } from './model';
import { Outcome } from './Outcome';
import { ProblemNote } from './ProblemNote';
import type { AskedDraft, SheetNote, SheetSearch, Trouble } from './types';
import { useSamples, ValueFields } from './Values';

/*
 * La prueba de una acción de hojas (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4), ahí mismo y con lo que se ve en pantalla, sin guardar
 * primero. Lo que ya se probó con otra hoja u otras columnas (`print`) no se muestra: sería de otra cosa.
 */

interface TestProps {
    payload: Record<string, unknown>;
    print: string;
    /** ¿Está completo lo de antes? Si falta algo, lleva allá. */
    ready: () => boolean;
    /** Salió bien con esto: ya se puede activar. */
    onProven: (print: string) => void;
    /** El botón que arregla lo que pasó: el paso donde se cambia. */
    onFix: (trouble: Trouble) => void;
    /** Algo del borrador no sirve: se señala en su paso. */
    onRefused: (error: unknown) => void;
}

/** «Cemento gris»: qué encuentra y qué le diría al cliente. Lo arma el código con los datos de la hoja, sin gastar en IA. */
export function SearchTest({ payload, print, ready, onProven, onFix, onRefused, example, by }: TestProps & { /** Algo que sí está en la hoja. */ example: string; /** Por cuál de las que puede decir se nombra una fila (`namedBy`). */ by: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTrySearch(workspace.id);
    const [query, setQuery] = useState('');
    const [seen, setSeen] = useState<{ print: string; query: string; result: SheetSearch } | null>(null);
    const [wrong, setWrong] = useState<string>();
    const now = seen?.print === print ? seen : null;

    const run = (what: string) => {
        if (!ready()) return;
        setWrong(undefined);
        if (what.trim() === '') {
            setWrong(t('actionGallery.search.missing'));
            return;
        }
        test.mutate(
            { payload, query: what.trim() },
            {
                onSuccess: (result) => {
                    setSeen({ print, query: what.trim(), result });
                    if (result.ok) onProven(print);
                },
                onError: (e) => {
                    const field = isApiError(e, 'validation') ? e.fieldErrors.query : undefined;
                    if (field !== undefined) setWrong(field);
                    else onRefused(e);
                },
            },
        );
    };
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        run(query);
    };

    return (
        <section className="igr:space-y-3">
            <form onSubmit={submit} noValidate>
                <Field label={t('actionGallery.search.label')} error={wrong}>
                    {(a) => (
                        <div className="igr:flex igr:gap-2">
                            <Input {...a} type="search" enterKeyHint="search" value={query} placeholder={example === '' ? t('actionGallery.search.placeholder') : example} onChange={(e) => setQuery(e.target.value)} />
                            <Button type="submit" variant="outline" loading={test.isPending}>
                                <Search aria-hidden />
                                {t('actionGallery.search.run')}
                            </Button>
                        </div>
                    )}
                </Field>
            </form>
            {example !== '' && now === null ? (
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="igr:h-auto igr:max-w-full igr:py-1.5 igr:text-left igr:whitespace-normal"
                    disabled={test.isPending}
                    onClick={() => {
                        setQuery(example);
                        run(example);
                    }}
                >
                    {t('actionGallery.search.try', { text: example })}
                </Button>
            ) : null}
            <Outcome of={now}>{now === null ? null : now.result.ok ? <Found query={now.query} result={now.result} by={by} /> : <SearchProblem trouble={now.result.problem} busy={test.isPending} onRetry={() => run(now.query)} onFix={onFix} />}</Outcome>
        </section>
    );
}

function SearchProblem({ trouble, busy, onRetry, onFix }: { trouble: Trouble; busy: boolean; onRetry: () => void; onFix: (trouble: Trouble) => void }) {
    return <ProblemNote trouble={trouble} busy={busy} onFix={() => (trouble.fix === 'retry' ? onRetry() : onFix(trouble))} />;
}

function Found({ query, result, by }: { query: string; result: Extract<SheetSearch, { ok: true }>; by: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = result.rows.map((cells) => saidRow(result.titles, cells, by));
    const [only] = rows;
    // Qué hace el agente con eso: lo mismo que se le indica al buscar de verdad.
    const does = !result.found
        ? t(result.alike.length > 0 ? 'actionGallery.search.does.alike' : 'actionGallery.search.does.none')
        : result.total > rows.length
          ? t('actionGallery.search.does.many', { count: result.total, shown: rows.length, total: formatNumber(result.total, workspace.locale) })
          : t(rows.length > 1 ? 'actionGallery.search.does.several' : 'actionGallery.search.does.one');
    return (
        <div className="igr:space-y-3">
            <ChatLook label={t('actionGallery.search.chat')}>
                <CustomerSays>{query}</CustomerSays>
                <AgentSays>
                    {!result.found ? (
                        <>
                            {t('actionGallery.search.notFound', { text: query })}
                            {result.alike.length > 0 ? (
                                <>
                                    {' '}
                                    {t('actionGallery.search.alike')}
                                    <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                                        {result.alike.map((name) => (
                                            <li key={name}>{name}</li>
                                        ))}
                                    </ul>
                                </>
                            ) : null}
                        </>
                    ) : rows.length === 1 && only ? (
                        <>
                            <p className="igr:font-semibold">{only.name}</p>
                            {only.facts.map((f) => (
                                <p key={f.title}>
                                    {f.title}: {f.value}
                                </p>
                            ))}
                        </>
                    ) : (
                        <ul className="igr:space-y-1.5">
                            {rows.map((r, i) => (
                                <li key={i}>
                                    <span className="igr:font-semibold">{r.name}</span>
                                    {r.facts.map((f) => (
                                        <span key={f.title}>
                                            {' · '}
                                            {f.title}: {f.value}
                                        </span>
                                    ))}
                                </li>
                            ))}
                        </ul>
                    )}
                </AgentSays>
            </ChatLook>
            <p className="igr:text-caption igr:text-muted-foreground">
                {does} {result.found ? t('actionGallery.search.ownWords') : null}
            </p>
            {result.minutes !== null ? <Callout tone="warning">{t('actionGallery.search.old', { count: result.minutes })}</Callout> : null}
            {result.removed ? <Callout tone="warning">{t('actionGallery.search.removed')}</Callout> : null}
            {!result.found && result.cut ? <Callout tone="warning">{t('actionGallery.search.cut')}</Callout> : null}
        </div>
    );
}

/** Cómo queda la fila, sin tocar la hoja; y una de prueba de verdad, marcada, que se quita desde aquí. */
export function NoteTest({ payload, print, ready, onProven, onFix, onRefused, fields, url }: TestProps & { fields: readonly AskedDraft[]; /** La hoja, para ir a mirarla. */ url: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTryNote(workspace.id);
    const unnote = useUnnote(workspace.id);
    const [typed, setTyped] = useState<Record<string, string>>({});
    const { values } = useSamples(fields, typed);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [seen, setSeen] = useState<{ print: string; result: SheetNote } | null>(null);
    const [gone, setGone] = useState<string | null>(null);
    const now = seen?.print === print ? seen.result : null;
    const writing = test.isPending && test.variables.write;

    const run = (write: boolean) => {
        if (!ready()) return;
        setErrors({});
        setGone(null);
        test.mutate(
            { payload, values, write },
            {
                onSuccess: (result) => {
                    setSeen({ print, result });
                    if (write && result.ok) onProven(print);
                },
                onError: (e) => {
                    if (isApiError(e, 'validation') && Object.keys(e.fieldErrors).some((path) => path.startsWith('values.'))) setErrors(e.fieldErrors);
                    else onRefused(e);
                },
            },
        );
    };
    const code = now?.ok ? now.code : null;
    const remove = () => {
        if (code === null) return;
        unnote.mutate(
            { payload, code },
            {
                onSuccess: () => setGone(code),
                onError: (e) => toast.error(troubleOf(e)?.text ?? errorMessage(e, t)),
            },
        );
    };

    return (
        <section className="igr:space-y-3">
            <ValueFields fields={fields} typed={typed} onChange={setTyped} errors={errors} legend={t('actionGallery.note.values')} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button type="button" variant="outline" loading={writing} disabled={test.isPending} onClick={() => run(true)}>
                    <PencilLine aria-hidden />
                    {t('actionGallery.note.write')}
                </Button>
                <Button type="button" variant="ghost" loading={test.isPending && !writing} disabled={test.isPending} onClick={() => run(false)}>
                    <Eye aria-hidden />
                    {t('actionGallery.note.look')}
                </Button>
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.note.help')}</p>
            <Outcome of={now}>
                {now === null ? null : (
                    <>
                        {now.problem ? (
                            <ProblemNote trouble={now.problem} busy={writing} onFix={() => (now.problem?.fix === 'retry' ? run(true) : now.problem ? onFix(now.problem) : undefined)} />
                        ) : code !== null ? (
                            <Callout
                                tone="success"
                                title={t(gone === code ? 'actionGallery.note.goneTitle' : 'actionGallery.note.writtenTitle')}
                                action={
                                    <>
                                        {url !== null ? (
                                            <Button asChild size="sm" variant="outline">
                                                <a href={url} target="_blank" rel="noopener noreferrer">
                                                    <SquareArrowOutUpRight aria-hidden />
                                                    {t('actionGallery.sheet.open')}{' '}
                                                    <span className="igr:sr-only">{t('guides.ui.opensNewTab')}</span>
                                                </a>
                                            </Button>
                                        ) : null}
                                        {gone === code ? null : (
                                            <Button type="button" size="sm" variant="ghost" loading={unnote.isPending} onClick={remove}>
                                                <Undo2 aria-hidden />
                                                {t('actionGallery.note.remove')}
                                            </Button>
                                        )}
                                    </>
                                }
                            >
                                {t(gone === code ? 'actionGallery.note.goneBody' : 'actionGallery.note.writtenBody', { code })}
                            </Callout>
                        ) : null}
                        <NoteLook note={now} written={code !== null} />
                    </>
                )}
            </Outcome>
        </section>
    );
}

function NoteLook({ note, written }: { note: SheetNote; written: boolean }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-3">
            <div className="igr:overflow-hidden igr:rounded-xl igr:border">
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:border-b igr:bg-muted/40 igr:px-3.5 igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground">
                    {written ? <CircleCheck className="igr:size-3.5 igr:text-success-icon" aria-hidden /> : <FlaskConical className="igr:size-3.5" aria-hidden />}
                    {t(written ? 'actionGallery.note.rowWritten' : 'actionGallery.note.rowLook')}
                </p>
                <dl className="igr:divide-y igr:bg-card igr:text-support">
                    {note.row.map((c) => (
                        <div key={c.title} className="igr:grid igr:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] igr:gap-3 igr:px-3.5 igr:py-2">
                            <dt className="igr:break-words igr:text-muted-foreground">{c.title}</dt>
                            <dd className="igr:break-words igr:text-foreground">{c.value === '' ? '—' : c.value}</dd>
                        </div>
                    ))}
                </dl>
            </div>
            {note.asks !== '' ? (
                <ChatLook label={t('actionGallery.note.asksLabel')}>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.note.asksLabel')}</p>
                    <AgentSays>{note.asks}</AgentSays>
                </ChatLook>
            ) : null}
        </div>
    );
}
