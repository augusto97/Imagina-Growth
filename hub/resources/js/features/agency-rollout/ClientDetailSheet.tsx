import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Fold, InlineFold } from '@/components/ui/fold';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useClientDetail, useJoinCopies, useSide } from './api';
import { ChangeRows } from './ChangeRows';
import { type Choice, choicesFor, STATE_TONE, STATES } from './model';
import { OpenThere } from './OpenThere';
import type { ChangedPart, ClientDetail, ClientUnit, Outcome, RolloutClient, TemplateHead } from './types';

interface Shared {
    template: TemplateHead;
    client: RolloutClient;
    onChoose: (unit: string, choice: Choice) => void;
    onPublish: () => void;
    publishing: boolean;
}

/** Los estados que se pueden comparar de cerca; los demás se explican con una frase. */
const COMPARES: ClientUnit['state'][] = ['update', 'changed', 'missing', 'current', 'detached'];

/**
 * Un cliente mirado de cerca (0.94.0): qué trae la mejora, qué cambió él y cómo quedaría de cada forma. Lo que se elige aquí vale para cuando se
 * lleve; unirla o dejar que siga por su lado se hace al momento.
 */
export function ClientDetailSheet({
    template,
    client,
    choices,
    onChoose,
    onPublish,
    publishing,
    others,
    onSame,
    next,
    onNext,
    onClose,
}: Omit<Shared, 'client'> & {
    client: RolloutClient | null;
    choices: Record<string, Choice>;
    /** Cuántos quedan por mirar que también la cambiaron. */
    others: number;
    onSame: () => void;
    next: RolloutClient | null;
    onNext: () => void;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const kit = template.kind === 'kit';
    const units = [...(client?.units ?? [])].sort((a, b) => STATES.indexOf(a.state) - STATES.indexOf(b.state));
    const shared = client ? { template, client, onChoose, onPublish, publishing } : null;
    const same = client !== null && client.state === 'changed' && others > 0;
    // Al abrir y al pasar al siguiente, el foco va a lo que hay que leer, no a los botones del pie.
    const body = useRef<HTMLDivElement>(null);
    const id = client?.id;
    useEffect(() => {
        if (id !== undefined) body.current?.focus({ preventScroll: true });
    }, [id]);
    return (
        <Sheet open={client !== null} onOpenChange={(open) => (open ? undefined : onClose())}>
            <SheetContent
                side="right"
                className="igr:w-full igr:sm:max-w-xl"
                dirty={false}
                onOpenAutoFocus={(e) => {
                    e.preventDefault();
                    body.current?.focus({ preventScroll: true });
                }}
            >
                <SheetHeader>
                    <SheetTitle>{client?.name}</SheetTitle>
                    <SheetDescription>{t('agencyRollout.sheet.description', { name: template.name })}</SheetDescription>
                </SheetHeader>
                <SheetBody ref={body} tabIndex={-1} className={cn('igr:outline-none', kit && 'igr:px-0 igr:py-0')} key={client?.id}>
                    {shared === null ? null : kit ? (
                        <div className="igr:divide-y">
                            {units.map((unit, i) => (
                                <Piece key={unit.unit} {...shared} unit={unit} choice={choices[unit.unit]} open={i === 0 && unit.state !== 'current'} />
                            ))}
                        </div>
                    ) : (
                        units.map((unit) => <Unit key={unit.unit} {...shared} unit={unit} choice={choices[unit.unit]} />)
                    )}
                </SheetBody>
                <SheetFooter>
                    {same ? (
                        <Button variant="outline" onClick={onSame} className="igr:mr-auto igr:max-sm:w-full">
                            {t('agencyRollout.sheet.same', { count: others })}
                        </Button>
                    ) : null}
                    {next !== null ? (
                        <Button onClick={onNext} className="igr:max-sm:w-full">
                            {t('agencyRollout.sheet.next')}
                        </Button>
                    ) : (
                        <Button variant={client && client.units.some((u) => choicesFor(u).length > 0) ? 'default' : 'outline'} onClick={onClose}>
                            {t(client && client.units.some((u) => choicesFor(u).length > 0) ? 'agencyRollout.sheet.done' : 'common.close')}
                        </Button>
                    )}
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

/** Una parte del kit: su nombre y cómo está. Se compara al abrirla: con diez piezas, abrir el cliente no las mira todas. */
function Piece({ open, ...props }: Shared & { unit: ClientUnit; choice: Choice | undefined; open: boolean }) {
    const { t } = useTranslation();
    const { unit, choice } = props;
    const [seen, setSeen] = useState(open);
    return (
        <Fold
            defaultOpen={open}
            onOpen={() => setSeen(true)}
            label={
                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <span className="igr:break-words">{unit.name}</span>
                    <Badge variant={STATE_TONE[unit.state]}>{t(`agencyRollout.states.${unit.state}`)}</Badge>
                </span>
            }
            hint={choice === undefined ? t(`agency.templates.kinds.${unit.kind}`) : `${t(`agency.templates.kinds.${unit.kind}`)} · ${t(`agencyRollout.choices.${choice}.title`)}`}
        >
            <div className="igr:px-4 igr:pt-1 igr:pb-5 igr:sm:px-5">{seen ? <Unit {...props} /> : null}</div>
        </Fold>
    );
}

function Unit({ template, client, unit, choice, onChoose, onPublish, publishing }: Shared & { unit: ClientUnit; choice: Choice | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const compares = COMPARES.includes(unit.state);
    const detail = useClientDetail(workspace.id, template.id, client.id, unit.unit, compares);
    const join = useJoinCopies(workspace.id, template.id);
    const side = useSide(workspace.id);
    const fails = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    const attach = () => side.mutate({ template: template.id, client: client.id, unit: unit.unit, away: false }, { onSuccess: () => toast.success(t('agencyRollout.sheet.attached', { client: client.name })), onError: fails });
    const joinIt = (piece: string) =>
        join.mutate([{ id: client.id, unit: unit.unit, piece }], {
            onSuccess: ({ failed }) => (failed[0] ? toast.error(t('errors.title'), failed[0].error) : toast.success(t('agencyRollout.lookalike.joined', { count: 1 }))),
            onError: fails,
        });

    const there = unit.piece === null ? null : <OpenThere client={client} kind={unit.kind} piece={unit.piece} variant="outline" />;

    if (unit.state === 'blocked') {
        return (
            <p className="igr:text-support">
                {unit.why}. <span className="igr:text-muted-foreground">{t('agencyRollout.sheet.blocked')}</span>
            </p>
        );
    }
    if (unit.state === 'lookalike' && unit.maybe) {
        const { id, name } = unit.maybe;
        return (
            <div className="igr:space-y-3">
                <p className="igr:text-support">{t(unit.version === template.version ? 'agencyRollout.sheet.sameNow' : 'agencyRollout.sheet.sameThen', { name: name || unit.name, version: unit.version })}</p>
                <Button variant="soft" loading={join.isPending} onClick={() => joinIt(id)}>
                    {t('agencyRollout.lookalike.join')}
                </Button>
            </div>
        );
    }
    if (unit.state === 'draft' || unit.state === 'waiting') {
        return (
            <div className="igr:space-y-3">
                <p className="igr:text-support">{t(`agencyRollout.sheet.${unit.state}`)}</p>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {unit.state === 'draft' && unit.rollout !== null ? (
                        <Button variant="soft" size="sm" loading={publishing} onClick={onPublish}>
                            {t('agencyRollout.act.publish')}
                        </Button>
                    ) : null}
                    {there}
                </div>
            </div>
        );
    }
    if (!compares) {
        return <p className="igr:text-support igr:text-muted-foreground">{t(`agencyRollout.happens.${unit.state}`)}</p>;
    }
    if (blockedByError(detail)) {
        return <ErrorState error={detail.error} onRetry={() => void detail.refetch()} />;
    }
    if (!detail.data) {
        return (
            <div className="igr:space-y-3" aria-busy>
                <Skeleton className="igr:h-5 igr:w-2/3" />
                <Skeleton className="igr:h-24 igr:w-full" />
                <Skeleton className="igr:h-24 igr:w-full" />
            </div>
        );
    }
    const d = detail.data;
    const lookalike = unit.state === 'missing' ? unit.maybe : null;
    return (
        <div className="igr:space-y-6">
            <p className="igr:text-support igr:text-muted-foreground">{intro(t, unit, d, client)}</p>
            {lookalike ? (
                <Callout
                    tone="info"
                    title={t('agencyRollout.sheet.maybeTitle', { name: lookalike.name })}
                    action={
                        <Button size="sm" variant="outline" loading={join.isPending} onClick={() => joinIt(lookalike.id)}>
                            {t('agencyRollout.sheet.maybeJoin')}
                        </Button>
                    }
                >
                    {t('agencyRollout.sheet.maybeHelp')}
                </Callout>
            ) : null}
            {d.mine.length > 0 ? (
                <Part title={t('agencyRollout.sheet.mine', { client: client.name })}>
                    <ChangeRows rows={d.mine} />
                </Part>
            ) : null}
            {unit.state !== 'missing' && unit.state !== 'current' ? (
                <Part title={t(d.mine.length > 0 ? 'agencyRollout.sheet.brings' : 'agencyRollout.sheet.changes')}>
                    {d.brings.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('agencyRollout.sheet.bringsNothing')}</p> : d.mine.length > 0 ? <Brings rows={d.brings} /> : <ChangeRows rows={d.brings} />}
                </Part>
            ) : null}
            {d.kept.length > 0 && unit.state === 'changed' && choice !== 'replace' ? (
                <Callout tone="warning" title={t('agencyRollout.sheet.keptTitle')}>
                    <ul className="igr:list-disc igr:pl-4">
                        {d.kept.map((row) => (
                            <li key={row.key}>{row.text}</li>
                        ))}
                    </ul>
                    <p className="igr:mt-1">{t('agencyRollout.sheet.keptHelp')}</p>
                </Callout>
            ) : null}
            {choice !== undefined ? <Choices unit={unit} detail={d} client={client} choice={choice} onChoose={(c) => onChoose(unit.unit, c)} /> : null}
            {unit.state === 'missing' ? (
                <InlineFold label={t('agencyRollout.sheet.all')}>
                    <ChangeRows rows={d.brings} className="igr:mt-3" />
                </InlineFold>
            ) : null}
            {d.uses !== null && unit.state !== 'current' && unit.state !== 'detached' ? <Uses detail={d} choice={choice} /> : null}
            {unit.state === 'detached' ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button variant="soft" size="sm" loading={side.isPending} onClick={attach}>
                        {t('agencyRollout.act.attach')}
                    </Button>
                    {there}
                </div>
            ) : unit.version !== null || unit.own ? (
                <div className="igr:border-t igr:pt-4">
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {there}
                        <Button
                            variant="ghost"
                            size="sm"
                            loading={side.isPending}
                            onClick={() =>
                                side.mutate(
                                    { template: template.id, client: client.id, unit: unit.unit, away: true },
                                    { onSuccess: () => toast.success(t('agencyRollout.sheet.detached', { client: client.name })), onError: fails },
                                )
                            }
                        >
                            {t('agencyRollout.sheet.detach')}
                        </Button>
                    </div>
                    <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('agencyRollout.sheet.detachHelp')}</p>
                </div>
            ) : null}
        </div>
    );
}

function intro(t: ReturnType<typeof useTranslation>['t'], unit: ClientUnit, d: ClientDetail, client: RolloutClient): string {
    if (unit.state === 'missing') return t(unit.deleted ? 'agencyRollout.sheet.introDeleted' : 'agencyRollout.sheet.introMissing');
    if (unit.state === 'detached') return t('agencyRollout.sheet.introDetached', { client: client.name });
    if (unit.state === 'current') return t(d.mine.length > 0 ? 'agencyRollout.sheet.introCurrentChanged' : 'agencyRollout.sheet.introCurrent');
    if (unit.own) return t('agencyRollout.sheet.introOwn');
    return unit.state === 'update' ? t('agencyRollout.sheet.introUpdate', { version: d.version }) : t('agencyRollout.sheet.introChanged', { version: d.version, count: d.mine.length });
}

function Part({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section>
            <h3 className="igr:mb-3 igr:text-body igr:font-semibold igr:break-words">{title}</h3>
            {children}
        </section>
    );
}

/** Lo que trae la mejora es lo mismo para todos y ya se leyó arriba: aquí en una línea cada cosa, y el antes y el después si lo piden. */
function Brings({ rows }: { rows: ChangedPart[] }) {
    const { t } = useTranslation();
    return (
        <>
            <ul className="igr:list-disc igr:space-y-1 igr:pl-4 igr:text-support igr:marker:text-muted-foreground">
                {rows.map((row) => (
                    <li key={`${row.unit ?? ''}|${row.key}`}>{row.text}</li>
                ))}
            </ul>
            <InlineFold label={t('agencyRollout.changes.see')} className="igr:mt-2">
                <ChangeRows rows={rows} className="igr:mt-3" />
            </InlineFold>
        </>
    );
}

/** Qué se hace en este cliente, y cómo quedaría con lo que se eligió. */
function Choices({ unit, detail: d, client, choice, onChoose }: { unit: ClientUnit; detail: ClientDetail; client: RolloutClient; choice: Choice; onChoose: (choice: Choice) => void }) {
    const { t } = useTranslation();
    const side = (c: Choice): Outcome | null => (c === 'merge' || c === 'update' ? d.merge : c === 'replace' ? d.replace : null);
    const outcome = side(choice);
    // Lo que venía elegido no se puede en este cliente: se deja como está, y la persona ve por qué antes de decidir otra cosa.
    const cannotNow = outcome?.ok === false;
    useEffect(() => {
        if (cannotNow) onChoose('leave');
    }, [cannotNow, onChoose]);
    return (
        <fieldset className="igr:space-y-2.5">
            <legend className="igr:mb-3 igr:text-body igr:font-semibold">{t('agencyRollout.sheet.what', { client: client.name })}</legend>
            {choicesFor(unit).map((c) => {
                const cannot = side(c)?.ok === false ? (side(c)?.why ?? t('agencyRollout.sheet.cannot')) : null;
                return (
                    <ChoiceCard
                        key={c}
                        size="sm"
                        name={`${client.id}|${unit.unit}`}
                        value={c}
                        checked={choice === c && cannot === null}
                        disabled={cannot !== null}
                        onChange={() => onChoose(c)}
                        title={t(`agencyRollout.choices.${c}.title`)}
                        description={cannot ?? t(`agencyRollout.choices.${c}.help`)}
                        badge={c === 'merge' && cannot === null ? <Badge variant="brand">{t('agencyRollout.sheet.suggested')}</Badge> : undefined}
                    />
                );
            })}
            {outcome?.ok ? (
                <>
                    {outcome.notes.length > 0 ? (
                        <ul className="igr:space-y-1 igr:pt-1 igr:text-support igr:text-muted-foreground">
                            {outcome.notes.map((note) => (
                                <li key={note}>{note}</li>
                            ))}
                        </ul>
                    ) : null}
                    {unit.state === 'changed' ? (
                        <InlineFold label={t('agencyRollout.sheet.result')} className="igr:pt-1">
                            {outcome.changes.length > 0 ? <ChangeRows rows={outcome.changes} className="igr:mt-3" /> : <p className="igr:mt-1 igr:text-muted-foreground">{t('agencyRollout.sheet.resultNothing')}</p>}
                        </InlineFold>
                    ) : null}
                </>
            ) : null}
        </fieldset>
    );
}

/** Un grupo se usa en otras cosas: cuáles, y cuántas personas tendría. */
function Uses({ detail: d, choice }: { detail: ClientDetail; choice: Choice | undefined }) {
    const { t, i18n } = useTranslation();
    const n = (value: number) => formatNumber(value, i18n.language);
    const after = choice === 'replace' ? d.people?.replace : d.people?.merge;
    if (d.kind === 'template') {
        return (
            <Callout tone="warning" title={t('agencyRollout.sheet.usesMessage')}>
                {t('agencyRollout.sheet.usesMessageHelp')}
            </Callout>
        );
    }
    return (
        <Callout tone="warning" title={t('agencyRollout.sheet.usesTitle', { what: d.uses })}>
            {d.people && after !== null && after !== undefined ? <p>{t('agencyRollout.sheet.people', { count: after, now: n(d.people.now), after: n(after) })}</p> : <p>{t('agencyRollout.sheet.peopleUnknown')}</p>}
            {d.used_in && d.used_in.length > 0 ? (
                <InlineFold label={t('agencyRollout.sheet.usesList')} className="igr:mt-1">
                    <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                        {d.used_in.map((u, i) => (
                            <li key={i}>{u.name}</li>
                        ))}
                    </ul>
                </InlineFold>
            ) : null}
        </Callout>
    );
}
