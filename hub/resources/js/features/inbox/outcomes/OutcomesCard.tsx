import { ArrowDown, ArrowUp, Check, Plus, RotateCcw, X } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Fold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { BOARD_COLORS } from '@/features/boards/logic';
import type { BoardColor } from '@/features/boards/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { serverProblems } from '@/lib/forms';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { SettingsFooter } from '../SettingsFooter';
import { useOutcomeSettings, useSaveOutcomes } from './api';
import { OutcomeDot } from './OutcomeDot';
import { addRow, bodyOf, draftChanged, draftOf, type DraftRow, isKept, moveRow, orderedRows, type OutcomesDraft, patchRow, removeRow, restoreRow } from './settingsDraft';
import type { CloseMode, OutcomeSettings } from './types';

const MODES: readonly CloseMode[] = ['ask', 'skip', 'required'];
/** Los de fábrica que la app propone sola a partir de los datos: se dice cuándo, porque sigue pasando aunque les cambien el nombre. */
const PROPOSED_BY_DATA: readonly string[] = ['sold', 'quoted', 'no_reply'];

/** A donde llega «Cambiar esta lista» desde el chat. */
export const OUTCOMES_CARD = 'al-cerrar';

/**
 * «Al cerrar un chat» (0.88.0, docs/diseno/equipo-en-orden.md §4): si se pregunta cómo terminó y con qué lista. Un resultado que ya se usó
 * no se borra: queda en «Archivados», con sus cifras.
 */
export function OutcomesCard() {
    const { workspace } = useWorkspace();
    const settings = useOutcomeSettings(workspace.id);
    if (blockedByError(settings)) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    if (settings.isPending) return <Skeleton className="igr:h-96" />;
    // La clave reinicia el borrador cuando cambia lo guardado (por ejemplo, después de guardar).
    return <OutcomesForm key={JSON.stringify(settings.data)} saved={settings.data} />;
}

function OutcomesForm({ saved }: { saved: OutcomeSettings }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveOutcomes(workspace.id);
    const [draft, setDraft] = useState<OutcomesDraft>(() => draftOf(saved));
    const [added, setAdded] = useState(0);
    const mode = useId();
    // Lo que se acaba de mover, agregar o quitar: el foco lo sigue y el lector de pantalla lo dice.
    const [said, setSaid] = useState('');
    const next = useRef<string | null>(null);
    const list = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (next.current === null) return;
        const [wanted, instead] = next.current.split('|').map((name) => list.current?.querySelector<HTMLElement>(`[data-spot="${name}"]:not(:disabled)`));
        next.current = null;
        (wanted ?? instead)?.focus();
    });

    const active = draft.rows.filter((r) => !r.archived);
    const archived = draft.rows.filter((r) => r.archived);
    const full = active.length >= saved.limits.active;
    const nameOf = (row: DraftRow) => row.name.trim() || row.factoryName || t('closeChat.settings.newName');
    const change = (to: OutcomesDraft) => {
        setDraft(to);
        // Corregido lo que el hub no aceptó, su error se va; al guardar vuelve a revisar todo.
        if (save.isError) save.reset();
    };
    const problems = serverProblems(save.error, orderedRows(draft).map((_, i) => `outcomes.${i}.name`), t('errors.generic'));

    const move = (row: DraftRow, step: -1 | 1) => {
        const to = moveRow(draft, row.uid, step);
        change(to);
        next.current = step === -1 ? `up-${row.uid}|down-${row.uid}` : `down-${row.uid}|up-${row.uid}`;
        setSaid(t('closeChat.settings.moved', { name: nameOf(row), n: to.rows.findIndex((r) => r.uid === row.uid) + 1, total: active.length }));
    };
    const remove = (row: DraftRow, i: number) => {
        change(removeRow(draft, row.uid));
        const neighbor = active[i + 1] ?? active[i - 1];
        next.current = neighbor ? `remove-${neighbor.uid}|name-${neighbor.uid}` : 'add';
        setSaid(t(isKept(row) ? 'closeChat.settings.nowArchived' : 'closeChat.settings.removed', { name: nameOf(row) }));
    };
    const sold = active.find((r) => r.key === 'sold');

    return (
        <Card id={OUTCOMES_CARD} className="igr:scroll-mt-4 igr:overflow-hidden">
            <CardHeader>
                <CardTitle>{t('closeChat.settings.title')}</CardTitle>
                <CardDescription>{t('closeChat.settings.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                <div role="radiogroup" aria-label={t('closeChat.settings.title')} className="igr:space-y-2">
                    {MODES.map((m) => (
                        <ChoiceCard
                            key={m}
                            name={mode}
                            value={m}
                            size="sm"
                            checked={draft.mode === m}
                            onChange={() => change({ ...draft, mode: m })}
                            title={t(`closeChat.settings.mode.${m}`)}
                            description={t(`closeChat.settings.modeHelp.${m}`)}
                        />
                    ))}
                </div>
                <div ref={list} className="igr:space-y-2">
                    <p className="igr:text-support igr:font-medium">{t('closeChat.settings.list')}</p>
                    <ol className="igr:space-y-1.5" aria-label={t('closeChat.settings.list')}>
                        {active.map((row, i) => {
                            const name = nameOf(row);
                            const field = `${mode}-${row.uid}`;
                            const problem = problems.field[`outcomes.${i}.name`];
                            const about = row.key !== null && PROPOSED_BY_DATA.includes(row.key);
                            return (
                                <li key={row.uid} className="igr:grid igr:grid-cols-[auto_minmax(0,1fr)_auto] igr:items-center igr:gap-x-1 igr:gap-y-1">
                                    <ColorMenu name={name} color={row.color} onPick={(color) => change(patchRow(draft, row.uid, { color }))} />
                                    <Input
                                        id={field}
                                        data-spot={`name-${row.uid}`}
                                        aria-label={t('closeChat.settings.name', { n: i + 1 })}
                                        aria-invalid={problem !== undefined || undefined}
                                        aria-describedby={[problem ? `${field}-error` : null, about ? `${field}-about` : null].filter(Boolean).join(' ') || undefined}
                                        maxLength={saved.limits.name}
                                        value={row.name}
                                        placeholder={row.factoryName ?? t('closeChat.settings.namePlaceholder')}
                                        onChange={(e) => change(patchRow(draft, row.uid, { name: e.target.value }))}
                                    />
                                    <span className="igr:flex">
                                        <Button type="button" variant="ghost" size="icon" data-spot={`up-${row.uid}`} aria-label={t('closeChat.settings.up', { name })} disabled={i === 0} onClick={() => move(row, -1)}>
                                            <ArrowUp aria-hidden />
                                        </Button>
                                        <Button type="button" variant="ghost" size="icon" data-spot={`down-${row.uid}`} aria-label={t('closeChat.settings.down', { name })} disabled={i === active.length - 1} onClick={() => move(row, 1)}>
                                            <ArrowDown aria-hidden />
                                        </Button>
                                        <Button type="button" variant="ghost" size="icon" data-spot={`remove-${row.uid}`} aria-label={t('closeChat.settings.remove', { name })} disabled={active.length === 1} onClick={() => remove(row, i)}>
                                            <X aria-hidden />
                                        </Button>
                                    </span>
                                    <FieldError id={`${field}-error`} htmlFor={field} message={problem} className="igr:col-span-2 igr:col-start-2" />
                                    {about ? (
                                        <p id={`${field}-about`} className="igr:col-span-2 igr:col-start-2 igr:pb-1.5 igr:text-caption igr:text-muted-foreground">
                                            {t(`closeChat.settings.about.${row.key ?? ''}`)}
                                        </p>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ol>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-spot="add"
                            disabled={full}
                            onClick={() => {
                                const uid = `new-${added}`;
                                setAdded(added + 1);
                                change(addRow(draft, uid));
                                next.current = `name-${uid}`;
                            }}
                        >
                            <Plus aria-hidden />
                            {t('closeChat.settings.add')}
                        </Button>
                        {full ? <p className="igr:text-caption igr:text-muted-foreground">{t('closeChat.settings.full', { max: saved.limits.active })}</p> : null}
                    </div>
                    <p role="status" className="igr:sr-only">
                        {said}
                    </p>
                </div>
                <FieldError message={problems.general} />
                {sold ? <p className="igr:text-caption igr:text-muted-foreground">{t('closeChat.settings.notSales', { name: nameOf(sold) })}</p> : null}
            </CardContent>
            {archived.length > 0 ? (
                <Fold className="igr:border-t" label={t('closeChat.settings.archived', { count: archived.length })} hint={t('closeChat.settings.archivedHelp')}>
                    <ul className="igr:divide-y igr:border-t">
                        {archived.map((row, i) => {
                            const problem = problems.field[`outcomes.${active.length + i}.name`];
                            return (
                                <li key={row.uid} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:px-4 igr:py-2 igr:sm:px-5">
                                    <OutcomeDot color={row.color} />
                                    <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support">{nameOf(row)}</span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        disabled={full}
                                        aria-label={t('closeChat.settings.restoreOf', { name: nameOf(row) })}
                                        onClick={() => {
                                            change(restoreRow(draft, row.uid));
                                            next.current = `name-${row.uid}`;
                                            setSaid(t('closeChat.settings.restored', { name: nameOf(row) }));
                                        }}
                                    >
                                        <RotateCcw aria-hidden />
                                        {t('closeChat.settings.restore')}
                                    </Button>
                                    <FieldError message={problem} className="igr:w-full" />
                                </li>
                            );
                        })}
                    </ul>
                </Fold>
            ) : null}
            <SettingsFooter
                changed={draftChanged(draft, saved)}
                saving={save.isPending}
                label={t('common.save')}
                onDiscard={() => change(draftOf(saved))}
                onSave={() => save.mutate(bodyOf(draft), { onSuccess: () => toast.success(t('closeChat.settings.saved')) })}
            />
        </Card>
    );
}

/** El color de un resultado: los de la paleta, cada uno con su nombre. */
function ColorMenu({ name, color, onPick }: { name: string; color: BoardColor; onPick: (color: BoardColor) => void }) {
    const { t } = useTranslation();
    const label = t('closeChat.settings.color', { name, color: t(`boards.colors.${color}`) });
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button type="button" variant="ghost" size="icon" aria-label={label} title={label}>
                    <OutcomeDot color={color} className="igr:size-3.5" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                {BOARD_COLORS.map((c) => (
                    <DropdownMenuItem key={c} role="menuitemradio" aria-checked={c === color} onSelect={() => onPick(c)}>
                        <OutcomeDot color={c} boxed className="igr:size-3" />
                        <span className="igr:flex-1">{t(`boards.colors.${c}`)}</span>
                        {c === color ? <Check className="igr:text-primary" aria-hidden /> : null}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
