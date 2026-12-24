import { CircleCheck, Clock, FileEdit, Info, Lightbulb, type LucideIcon, TrendingDown, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useFlowSuggestions } from './api';
import { SuggestionSheet } from './SuggestionSheet';
import type { FlowDetail, FlowSuggestion, SuggestionNote } from './types';
import { useDecide } from './useDecide';

/** Las que se muestran sin pedir más: lo que salió mal llega primero. */
const SHOWN = 2;

/**
 * La mejora de la semana, arriba de la lista de automatizaciones (0.89.0, docs/diseno/se-mantiene-solo.md §4): de cuál es, qué pasa hoy y qué
 * cambiaría, con el antes y después a un toque. Debajo, cómo les fue a las que ya se aplicaron. Sin ninguna no sale nada.
 */
export function SuggestionBoard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { data } = useFlowSuggestions(workspace.id, useCan('manageMarketing'));
    const navigate = useNavigate();
    const [seeing, setSeeing] = useState<string | null>(null);
    const [all, setAll] = useState(false);
    const suggestion = data?.suggestion ?? null;
    const notes = data?.notes ?? [];
    const visible = all ? notes : notes.slice(0, SHOWN);

    return (
        <>
            {suggestion || notes.length > 0 ? (
                <Card role="region" aria-label={t('flowSuggestion.title')} className="igr:divide-y">
                    {suggestion ? <Weekly suggestion={suggestion} onSee={() => setSeeing(suggestion.id)} /> : null}
                    {visible.length > 0 ? (
                        <ul className="igr:divide-y">
                            {visible.map((note) => (
                                <li key={note.id} className="igr:p-4">
                                    <NoteLine note={note} named />
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    {visible.length < notes.length ? (
                        <div className="igr:px-4 igr:py-2">
                            <Button variant="ghost" size="sm" className="igr:-ml-2" onClick={() => setAll(true)}>
                                {t('flowSuggestion.more', { count: notes.length - visible.length })}
                            </Button>
                        </div>
                    ) : null}
                </Card>
            ) : null}
            <SuggestionSheet
                id={seeing}
                onClose={() => setSeeing(null)}
                onDecided={(decision, flowId, step) => decision === 'draft' && void navigate(`/w/${workspace.id}/flujos/${flowId}${step === null ? '' : `?paso=${encodeURIComponent(step)}`}`)}
            />
        </>
    );
}

function Weekly({ suggestion: s, onSee }: { suggestion: FlowSuggestion; onSee: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const decide = useDecide();
    return (
        <div className="igr:flex igr:flex-col igr:gap-4 igr:p-4 igr:md:flex-row igr:md:items-center">
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:gap-3">
                <IconTile icon={Lightbulb} tone="brand" />
                <div className="igr:min-w-0 igr:space-y-1">
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {t('flowSuggestion.for')}{' '}
                        <Link to={`/w/${workspace.id}/flujos/${s.flow.id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                            {s.flow.name}
                        </Link>
                    </p>
                    <h2 className="igr:text-heading igr:font-semibold">{s.title}</h2>
                    <p>{s.why}</p>
                    <p className="igr:text-muted-foreground">{s.change}</p>
                </div>
            </div>
            <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2 igr:max-md:pl-12">
                <Button onClick={onSee}>{t('flowSuggestion.see')}</Button>
                <Button variant="ghost" loading={decide.isPending} onClick={() => decide.mutate({ id: s.id, flowId: s.flow.id, decision: 'dismiss' })}>
                    {t('flowSuggestion.no')}
                </Button>
            </div>
        </div>
    );
}

/** El dibujo de cada nota; siempre va con las palabras al lado. */
function lookOf({ status, verdict }: SuggestionNote): { icon: LucideIcon; color: string } {
    if (verdict === 'better') return { icon: CircleCheck, color: 'igr:text-success-icon' };
    if (verdict === 'worse') return { icon: TrendingDown, color: 'igr:text-destructive-icon' };
    if (verdict === 'problem') return { icon: TriangleAlert, color: 'igr:text-warning-icon' };
    if (status === 'waiting') return { icon: Clock, color: 'igr:text-info-icon' };
    return { icon: status === 'drafted' ? FileEdit : Info, color: 'igr:text-muted-foreground' };
}

interface NoteProps {
    note: SuggestionNote;
    /** Con el enlace a su automatización: en la lista. */
    named?: boolean;
    /** Hay cambios sin guardar en el lienzo: no se ofrece lo que los pisaría. */
    busy?: boolean;
    /** Cambió la automatización que se está viendo. */
    onChanged?: OnChanged | undefined;
}

/** Una mejora que ya se decidió: qué pasó, qué conviene y lo que se puede hacer. */
function NoteLine({ note, named = false, ...rest }: NoteProps) {
    const { workspace } = useWorkspace();
    const look = lookOf(note);
    return (
        <div className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:text-support">
            <look.icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', look.color)} aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                <p className="igr:font-semibold">
                    {note.title}
                    {named ? (
                        <span className="igr:font-normal igr:text-muted-foreground">
                            {' · '}
                            <Link to={`/w/${workspace.id}/flujos/${note.flow.id}`} className="igr:hover:underline">
                                {note.flow.name}
                            </Link>
                        </span>
                    ) : null}
                </p>
                <p>
                    {note.text}
                    {note.advice ? <span className="igr:font-medium"> {note.advice}</span> : null}
                </p>
                {note.span ? <p className="igr:text-caption igr:text-muted-foreground">{note.span}</p> : null}
            </div>
            <NoteActions note={note} named={named} {...rest} />
        </div>
    );
}

function NoteActions({ note, named = false, busy = false, onChanged }: NoteProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const decide = useDecide((decision) => {
        if (decision === 'revert' || decision === 'keep' || (decision === 'dismiss' && note.status === 'drafted')) onChanged?.();
    });
    const [asking, setAsking] = useState(false);
    const run = (decision: 'revert' | 'keep' | 'dismiss' | 'close') => () => decide.mutate({ id: note.id, flowId: note.flow.id, decision });
    const pending = (decision: string) => decide.isPending && decide.variables.decision === decision;
    // La prueba de asuntos termina con uno de los dos; lo demás se cierra con «Entendido».
    const subjects = note.actions.includes('keep');
    const allowed = busy ? note.actions.filter((decision) => decision === 'dismiss') : note.actions;
    const actions: { decision: 'revert' | 'keep' | 'dismiss' | 'close'; label: string; ask?: boolean }[] = allowed.map((decision) => {
        if (decision === 'dismiss') return note.status === 'drafted' ? { decision, label: t('flowSuggestion.discard'), ask: true } : { decision, label: t('flowSuggestion.cancel') };
        if (decision === 'keep') return { decision, label: t('flowSuggestion.keep') };
        return { decision, label: t(subjects ? 'flowSuggestion.keepOld' : 'flowSuggestion.revert') };
    });
    if (!subjects && (note.status === 'applied' || note.status === 'expired')) {
        const seen = { decision: 'close' as const, label: t('flowSuggestion.close') };
        if (note.verdict === 'worse') actions.push(seen);
        else actions.unshift(seen);
    }
    const draft = named && note.status === 'drafted';

    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:max-sm:w-full igr:max-sm:pl-7">
            {draft ? (
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspace.id}/flujos/${note.flow.id}`}>{t('flowSuggestion.openDraft')}</Link>
                </Button>
            ) : null}
            {allowed.length < note.actions.length ? <span className="igr:text-muted-foreground">{t('flowSuggestion.busy')}</span> : null}
            {actions.map(({ decision, label, ask }, i) => (
                <Button key={decision} size="sm" variant={i === 0 && !draft ? 'outline' : 'ghost'} loading={pending(decision) && !ask} disabled={decide.isPending} onClick={ask ? () => setAsking(true) : run(decision)}>
                    {label}
                </Button>
            ))}
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('flowSuggestion.confirm.title')}
                description={t('flowSuggestion.confirm.body')}
                confirmLabel={t('flowSuggestion.confirm.yes')}
                tone="danger"
                loading={pending('dismiss')}
                onConfirm={run('dismiss')}
            />
        </div>
    );
}

/** `step`: el paso por donde empezar a ajustar. */
type OnChanged = (step?: string) => void;

/**
 * Lo mismo dentro de su automatización, en una franja debajo del estado. `?mejora=` (de «Para hoy») abre el antes y después. Con cambios sin
 * guardar en el lienzo (`busy`) no se ofrece nada que los pise.
 */
export function SuggestionStrips({ flow, busy = false, card = false, onChanged }: { flow: FlowDetail; busy?: boolean; card?: boolean; onChanged?: OnChanged }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { data } = useFlowSuggestions(workspace.id, canManage);
    const [params, setParams] = useSearchParams();
    const asked = params.get('mejora');
    const [answered, setAnswered] = useState<URLSearchParams | null>(null);
    const [seeing, setSeeing] = useState<string | null>(null);
    if (asked !== null && answered !== params) {
        setAnswered(params);
        setSeeing(canManage ? asked : null);
    }
    useEffect(() => {
        if (asked !== null) {
            setParams(
                (p) => {
                    p.delete('mejora');
                    return p;
                },
                { replace: true },
            );
        }
    }, [asked, setParams]);

    const suggestion = data?.suggestion?.flow.id === flow.id ? data.suggestion : null;
    const notes = data?.notes.filter((note) => note.flow.id === flow.id) ?? [];
    const box = card ? 'igr:rounded-xl igr:border igr:p-3.5' : 'igr:border-b igr:px-4 igr:py-2.5';

    return (
        <>
            {suggestion || notes.length > 0 ? (
                <section aria-label={t('flowSuggestion.title')} className={cn('igr:shrink-0', card && 'igr:space-y-3')}>
                    {suggestion ? (
                        <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:border-primary/15 igr:bg-brand-soft igr:text-support', box)}>
                            <Lightbulb className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                            <p className="igr:min-w-0 igr:flex-1 igr:font-medium">{t('flowSuggestion.strip', { title: suggestion.title })}</p>
                            {busy ? (
                                <span className="igr:text-muted-foreground">{t('flowSuggestion.busy')}</span>
                            ) : (
                                <Button size="sm" variant="outline" className={card ? 'igr:ml-7' : undefined} onClick={() => setSeeing(suggestion.id)}>
                                    {t('flowSuggestion.see')}
                                </Button>
                            )}
                        </div>
                    ) : null}
                    {notes.map((note) => (
                        <div key={note.id} className={cn('igr:bg-muted/50', box)}>
                            <NoteLine note={note} busy={busy} onChanged={onChanged} />
                        </div>
                    ))}
                </section>
            ) : null}
            <SuggestionSheet id={seeing} onClose={() => setSeeing(null)} onDecided={(decision, _, step) => decision !== 'dismiss' && onChanged?.(decision === 'draft' && step !== null ? step : undefined)} />
        </>
    );
}
