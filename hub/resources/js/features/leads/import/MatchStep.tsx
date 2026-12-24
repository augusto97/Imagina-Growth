import { ArrowRight } from 'lucide-react';
import { type ReactNode, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { EmptyState } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type Here, type ImportChange, type LeadImport, type Match, useChangeImport } from './api';
import { hasMatches, stepOfGap } from './logic';
import { goToGap, WizardBar } from './WizardBar';

/** Lo que se cambió en este paso: por su lugar en cada lista. */
type Picked = Record<'stages' | 'statuses' | 'owners' | 'reasons', Record<number, string>>;
const NOTHING: Picked = { stages: {}, statuses: {}, owners: {}, reasons: {} };

/** Lo elegido, como lo espera el servidor: una lista por cosa, solo con lo que cambió. */
function changes(match: Match, picked: Picked): ImportChange {
    const change: ImportChange = {};
    const list = <T, R>(items: T[], chosen: Record<number, string>, make: (item: T, to: string) => R): R[] =>
        Object.entries(chosen).flatMap(([i, to]) => {
            const item = items[Number(i)];
            return item === undefined ? [] : [make(item, to)];
        });
    const stages = list(match.stages, picked.stages, (s, to) => ({ pipeline: s.pipeline, name: s.name, to }));
    const statuses = list(match.statuses, picked.statuses, (s, to) => ({ name: s.name, to }));
    const owners = list(match.owners, picked.owners, (o, to) => ({ name: o.name, to: to === '' ? null : to }));
    const reasons = list(match.reasons, picked.reasons, (r, to) => ({ name: r.name, to: to === '' ? null : to }));
    if (stages.length > 0) change.stages = stages;
    if (statuses.length > 0) change.statuses = statuses;
    if (owners.length > 0) change.owners = owners;
    if (reasons.length > 0) change.reasons = reasons;
    return change;
}

/** Con qué va cada etapa, estado, responsable y motivo del archivo. Todo llega propuesto: se cambia lo que no convenza. */
export function MatchStep({ job, onBack, onNext }: { job: LeadImport; onBack: () => void; onNext: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canInvite = useCan('manageMembers');
    const change = useChangeImport(workspace.id, job.id);
    const [picked, setPicked] = useState(NOTHING);
    const box = useRef<HTMLDivElement>(null);
    const { match, here } = job;
    const dirty = picked !== NOTHING;
    const save = async (more: ImportChange = {}): Promise<LeadImport> => {
        if (match === null || (!dirty && Object.keys(more).length === 0)) return job;
        const saved = await change.mutateAsync({ ...changes(match, picked), ...more });
        setPicked(NOTHING);
        return saved;
    };
    useUnsaved(dirty, () => save(), { within: ['paso'] });
    if (match === null || here === null) return null;

    const fail = (error: unknown) => toast.error(errorMessage(error, t));
    // Lo que falta en otro paso lo dice el último, que lleva a arreglarlo.
    const next = () => void save().then((saved) => (saved.missing.some((g) => stepOfGap(g.what) === 'etapas') ? goToGap(box.current) : onNext()), fail);
    const pick = (list: keyof Picked, i: number, to: string) => setPicked({ ...picked, [list]: { ...picked[list], [i]: to } });
    const count = (n: number) => t('leadsImport.match.count', { count: n, formatted: formatNumber(n, workspace.locale) });
    const some = hasMatches(match);

    return (
        <div ref={box}>
            <div className={cn('igr:grid igr:items-start igr:gap-4', some && 'igr:lg:grid-cols-[minmax(0,1fr)_340px]')}>
                <div className="igr:min-w-0 igr:space-y-4">
                    {some ? (
                        <StagesCard
                            match={match}
                            here={here}
                            picked={picked.stages}
                            full={job.missing.filter((g) => g.what === 'full').map((g) => g.message)}
                            busy={change.isPending}
                            count={count}
                            onPick={(i, to) => pick('stages', i, to)}
                            // Cambiar de embudo cambia las etapas que se pueden elegir: se guarda ya y se vuelven a proponer.
                            onPipeline={(name, to) => void save({ pipelines: [{ name, to }] }).catch(fail)}
                        />
                    ) : (
                        <Card>
                            <EmptyState size="compact" illustration="search" title={t('leadsImport.match.nothing')} description={t('leadsImport.match.nothingHelp')} />
                        </Card>
                    )}

                    {match.statuses.length > 0 ? (
                        <PairCard title={t('leadsImport.match.statuses')}>
                            {match.statuses.map((status, i) => (
                                <PairRow key={status.name} name={status.name} hint={count(status.rows)} label={t('leadsImport.match.statusFor', { name: status.name })} value={picked.statuses[i] ?? status.to} onChange={(to) => pick('statuses', i, to)}>
                                    {(['open', 'won', 'lost', 'skip'] as const).map((to) => (
                                        <option key={to} value={to}>
                                            {t(`leadsImport.match.statusTo.${to}`)}
                                        </option>
                                    ))}
                                </PairRow>
                            ))}
                        </PairCard>
                    ) : null}

                    {match.owners.length > 0 ? (
                        <PairCard
                            title={t('leadsImport.match.owners')}
                            help={t('leadsImport.match.ownersHelp')}
                            foot={
                                canInvite ? (
                                    <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">
                                        {t('leadsImport.match.invite')}{' '}
                                        <Link to={`/w/${workspace.id}/equipo`} className="igr:font-medium igr:text-primary igr:hover:underline">
                                            {t('leadsImport.match.inviteGo')}
                                        </Link>
                                    </p>
                                ) : null
                            }
                        >
                            {match.owners.map((owner, i) => (
                                <PairRow key={owner.name} name={owner.name} hint={count(owner.rows)} label={t('leadsImport.match.ownerFor', { name: owner.name })} value={picked.owners[i] ?? owner.to ?? ''} onChange={(to) => pick('owners', i, to)}>
                                    <option value="">{t('leadsImport.match.nobody')}</option>
                                    {here.team.map((user) => (
                                        <option key={user.id} value={user.id}>
                                            {user.name}
                                        </option>
                                    ))}
                                </PairRow>
                            ))}
                        </PairCard>
                    ) : null}

                    {match.reasons.length > 0 && here.reasons.length > 0 ? (
                        <PairCard title={t('leadsImport.match.reasons')} help={t('leadsImport.match.reasonsHelp')}>
                            {match.reasons.map((reason, i) => (
                                <PairRow key={reason.name} name={reason.name} hint={count(reason.rows)} label={t('leadsImport.match.reasonFor', { name: reason.name })} value={picked.reasons[i] ?? reason.to ?? ''} onChange={(to) => pick('reasons', i, to)}>
                                    <option value="">{t('leadsImport.match.keepReason')}</option>
                                    {here.reasons.map((r) => (
                                        <option key={r} value={r}>
                                            {r}
                                        </option>
                                    ))}
                                </PairRow>
                            ))}
                        </PairCard>
                    ) : null}
                </div>
                {some ? (
                    <Card className="igr:max-lg:order-first igr:lg:sticky igr:lg:top-4">
                        <CardHeading title={t('leadsImport.match.tip')} description={t('leadsImport.match.tipHelp')} />
                    </Card>
                ) : null}
            </div>
            <WizardBar onBack={onBack}>
                <Button loading={change.isPending} onClick={next}>
                    {t('common.continue')}
                    <ArrowRight aria-hidden />
                </Button>
            </WizardBar>
        </div>
    );
}

/** Cada embudo del archivo con sus etapas: a cuál de aquí va cada una, o si se crea. */
function StagesCard({
    match,
    here,
    picked,
    full,
    busy,
    count,
    onPick,
    onPipeline,
}: {
    match: Match;
    here: Here;
    picked: Record<number, string>;
    full: string[];
    busy: boolean;
    count: (n: number) => string;
    onPick: (index: number, to: string) => void;
    onPipeline: (name: string, to: string) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('leadsImport.match.stages')} description={t('leadsImport.match.stagesHelp')} />
            {full.length > 0 ? (
                <div data-gap className="igr:px-4 igr:pb-3 igr:text-support igr:text-destructive igr:sm:px-5">
                    {full.map((message) => (
                        <p key={message}>{message}</p>
                    ))}
                </div>
            ) : null}
            {match.pipelines.map((pipe) => {
                const stages = match.stages.map((stage, i) => ({ stage, i })).filter(({ stage }) => stage.pipeline === pipe.name);
                const target = here.pipelines.find((p) => p.id === pipe.to);
                return (
                    <section key={pipe.name} aria-label={pipe.name === '' ? t('leadsImport.match.stages') : t('leadsImport.match.pipeline', { name: pipe.name })}>
                        <PairRow
                            strong
                            name={pipe.name === '' ? t('leadsImport.match.pipelineToOnly') : t('leadsImport.match.pipeline', { name: pipe.name })}
                            hint={count(pipe.rows)}
                            label={pipe.name === '' ? t('leadsImport.match.pipelineToOnly') : t('leadsImport.match.pipelineTo', { name: pipe.name })}
                            value={pipe.to}
                            disabled={busy}
                            onChange={(to) => onPipeline(pipe.name, to)}
                        >
                            {here.pipelines.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {t('leadsImport.match.pipelineHere', { name: p.name })}
                                </option>
                            ))}
                            <option value="new">{t(pipe.name === '' ? 'leadsImport.match.pipelineNewUnnamed' : 'leadsImport.match.pipelineNew')}</option>
                        </PairRow>
                        {stages.length === 0 ? <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('leadsImport.match.closedOnly')}</p> : null}
                        <ul className={CARD_ROWS}>
                            {stages.map(({ stage, i }) => {
                                const name = stage.name === '' ? t('leadsImport.match.unnamed') : stage.name;
                                const to = picked[i] ?? stage.to;
                                const closes = ['won', 'lost'].includes(target?.stages.find((s) => s.key === to)?.kind ?? to);
                                return (
                                    <li key={i}>
                                        <PairRow
                                            name={name}
                                            // «47 abiertas» en una etapa que las da por ganadas se contradice.
                                            hint={closes ? count(stage.open) : t('leadsImport.match.open', { count: stage.open, formatted: formatNumber(stage.open, workspace.locale) })}
                                            label={t('leadsImport.match.stageFor', { name })}
                                            value={to}
                                            onChange={(value) => onPick(i, value)}
                                        >
                                            {target ? (
                                                target.stages.map((s) => (
                                                    <option key={s.key} value={s.key}>
                                                        {s.label}
                                                    </option>
                                                ))
                                            ) : (
                                                <>
                                                    <option value="won">{t('leadsImport.match.won')}</option>
                                                    <option value="lost">{t('leadsImport.match.lost')}</option>
                                                </>
                                            )}
                                            <option value="create">{t('leadsImport.match.create')}</option>
                                            <option value="skip">{t('leadsImport.match.skip')}</option>
                                        </PairRow>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                );
            })}
        </Card>
    );
}

/** Lo que se ve de una lista larga antes de «Ver más»: hay archivos con cien motivos escritos a mano. */
const SHOWN = 12;

function PairCard({ title, help, foot, children }: { title: string; help?: string; foot?: ReactNode; children: ReactNode[] }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    const shown = all || children.length <= SHOWN + 2 ? children : children.slice(0, SHOWN);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={title} description={help} />
            <div className={CARD_ROWS}>
                {shown}
                {shown.length < children.length ? (
                    <div className="igr:px-4 igr:py-2 igr:sm:px-5">
                        <Button variant="ghost" size="sm" onClick={() => setAll(true)}>
                            {t('leadsImport.match.more', { count: children.length - shown.length })}
                        </Button>
                    </div>
                ) : null}
            </div>
            {foot}
        </Card>
    );
}

/** «Lo que dice el archivo» → «lo que es aquí». En el celular, uno debajo del otro. */
function PairRow({ name, hint, label, value, disabled, strong = false, onChange, children }: { name: string; hint: string; label: string; value: string; disabled?: boolean; strong?: boolean; onChange: (to: string) => void; children: ReactNode }) {
    return (
        <div className={cn('igr:grid igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:sm:grid-cols-[minmax(0,1fr)_240px] igr:sm:px-5', strong && 'igr:border-t igr:bg-muted/40')}>
            <p className="igr:min-w-0 igr:text-support">
                <span className={cn('igr:break-words', strong ? 'igr:font-semibold' : 'igr:font-medium')}>{name}</span> <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{hint}</span>
            </p>
            <Select aria-label={label} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
                {children}
            </Select>
        </div>
    );
}
