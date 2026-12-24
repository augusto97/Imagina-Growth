import { ArrowLeftRight, Bot, Clock, type LucideIcon, UserRoundX, UsersRound } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button, type ButtonProps } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { aiUnavailableNotice } from '@/features/agent/aiUnavailable';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useMyStatus, useSetMyStatus } from '../myStatus';
import { type ClockContext, statusText } from '../teamStatus';
import { useShare, useUndoTransfer } from './api';
import { type Figure, type InboxNow, type NowAction, nowActions, type NowPerson, type Transfer, transferText, waitedFor, waitedText, waitLimit, working } from './now';

/**
 * Lo primero de «Ahora» (0.88.0): si hay que hacer algo, qué es y el botón que lo hace; si no, que todo está en orden. Cuatro líneas como
 * mucho, con lo del cliente primero (`nowActions`).
 */
export function ActionsCard({ now, clock, onShow, onHandOver }: { now: InboxNow; clock: ClockContext; onShow: (figure: Figure) => void; onHandOver: (person: NowPerson) => void }) {
    const { t } = useTranslation();
    const actions = nowActions(now);
    const time = waitLimit(now.minutes, t);
    if (actions.length === 0) {
        return (
            <Callout tone="success" title={t('inboxNow.act.calm')}>
                {now.waiting.total === 0 ? t('inboxNow.act.calmNone') : t('inboxNow.act.calmSome', { count: now.waiting.total, time })}
            </Callout>
        );
    }
    return (
        <Card role="region" aria-label={t('inboxNow.act.title')} className="igr:overflow-hidden">
            <ul className="igr:divide-y">
                {actions.map((action, i) => (
                    <li key={action.kind === 'away' || action.kind === 'gone' ? action.person.id : action.kind}>
                        <Action action={action} first={i === 0} now={now} time={time} clock={clock} onShow={onShow} onHandOver={onHandOver} />
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function Action({
    action,
    first,
    now,
    time,
    clock,
    onShow,
    onHandOver,
}: {
    action: NowAction;
    first: boolean;
    now: InboxNow;
    time: string;
    clock: ClockContext;
    onShow: (figure: Figure) => void;
    onHandOver: (person: NowPerson) => void;
}) {
    const { t } = useTranslation();
    // Un solo botón principal: el de lo primero.
    const variant = first ? 'default' : 'outline';
    const oldest = (since: string | null, count: number) => {
        const waited = waitedFor(since, clock.now);
        return waited === '' ? null : t('inboxNow.act.oldest', { count, time: waited });
    };
    switch (action.kind) {
        case 'late':
            return (
                <Line icon={Clock} title={t('inboxNow.act.late', { count: action.count, time })} detail={oldest(now.waiting.since, action.count)}>
                    <Button size="sm" variant={variant} onClick={() => onShow({ of: 'late', minutes: now.minutes })}>
                        {t('inboxNow.act.see', { count: action.count })}
                    </Button>
                </Line>
            );
        case 'ownerless':
            return (
                <Line icon={UserRoundX} title={t(action.nobody ? 'inboxNow.act.nobody' : 'inboxNow.act.ownerless', { count: action.count })} detail={oldest(now.ownerless.since, action.count)}>
                    {action.nobody ? <NobodyButtons count={action.count} variant={variant} onShow={onShow} /> : <ShareButton variant={variant} />}
                </Line>
            );
        case 'ai':
            return <AiLine reason={action.reason} variant={variant} />;
        case 'away':
        case 'gone': {
            const p = action.person;
            const gone = action.kind === 'gone';
            const title = gone ? t('inboxNow.act.gone', { count: p.open, name: p.name }) : p.me ? t('inboxNow.act.awayMine', { count: p.late, time }) : t('inboxNow.act.away', { count: p.late, name: p.name, time });
            return (
                <Line icon={UsersRound} title={title} detail={gone ? t('inboxNow.act.goneHelp', { count: p.open }) : statusText(p, clock)}>
                    <Button size="sm" variant={variant} onClick={() => onHandOver(p)}>
                        {t(p.me ? 'inboxNow.people.handOverMine' : 'inboxNow.act.handOver')}
                    </Button>
                </Line>
            );
        }
    }
}

function Line({ icon: Icon, title, detail, children }: { icon: LucideIcon; title: string; detail?: ReactNode; children?: ReactNode }) {
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2.5 igr:px-4 igr:py-3.5 igr:sm:px-5">
            <Icon className="igr:size-5 igr:shrink-0 igr:self-start igr:text-warning-icon igr:sm:self-center" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:text-body igr:font-semibold igr:text-pretty igr:text-foreground">{title}</p>
                {detail ? <p className="igr:text-support igr:text-pretty igr:text-muted-foreground">{detail}</p> : null}
            </div>
            {children ? <div className="igr:flex igr:flex-wrap igr:gap-2 igr:max-sm:w-full igr:max-sm:pl-8">{children}</div> : null}
        </div>
    );
}

/** «Repartir ahora» los que esperan sin dueño: con las reglas de siempre, también con el reparto automático apagado. */
export function ShareButton({ team = null, variant = 'outline', label, children }: { team?: string | null; variant?: ButtonProps['variant']; label?: string; children?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const share = useShare(workspace.id);
    return (
        <Button size="sm" variant={variant} loading={share.isPending} aria-label={label} onClick={() => share.mutate(team)}>
            {children ?? t('inboxNow.act.share')}
        </Button>
    );
}

/** Sin nadie disponible no hay a quién repartir: quien mira puede atenderlos o ver cuáles son. */
function NobodyButtons({ count, variant, onShow }: { count: number; variant: ButtonProps['variant']; onShow: (figure: Figure) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const mine = useMyStatus(workspace.id);
    const change = useSetMyStatus(workspace.id);
    const offer = mine?.agent === true && mine.status !== 'available';
    return (
        <>
            {offer ? (
                <Button size="sm" variant={variant} loading={change.isPending} onClick={() => change.mutate({ status: 'available' })}>
                    {t('inbox.nobody.enable')}
                </Button>
            ) : null}
            <Button size="sm" variant={offer ? 'outline' : variant} onClick={() => onShow({ of: 'ownerless' })}>
                {t('inboxNow.act.see', { count })}
            </Button>
        </>
    );
}

/** El porqué y dónde se arregla, con las palabras de la pantalla del agente. */
function AiLine({ reason, variant }: { reason: string | null; variant: ButtonProps['variant'] }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const notice = aiUnavailableNotice(reason, me.user.is_platform_admin, useCan('manageWorkspace'));
    return (
        <Line icon={Bot} title={t('inboxNow.act.ai')} detail={[t(notice.body), notice.ask ? t(notice.ask) : ''].filter(Boolean).join(' ')}>
            {notice.action ? (
                <Button asChild size="sm" variant={variant}>
                    <Link to={`/w/${workspace.id}/${notice.action.to}`}>{t(notice.action.label)}</Link>
                </Button>
            ) : null}
        </Line>
    );
}

/** Los traspasos que corren y los de los últimos diez minutos: por dónde van, qué no se movió y «Deshacer». Los ven todos los que ven «Ahora». */
export function TransfersCard({ transfers, clock }: { transfers: Transfer[]; clock: ClockContext }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undo = useUndoTransfer(workspace.id);
    if (transfers.length === 0) return null;
    return (
        <Card role="region" aria-label={t('inboxNow.transfer.title')} className="igr:overflow-hidden">
            <ul className="igr:divide-y">
                {transfers.map((x) => {
                    const { title, detail } = transferText(x, t);
                    const by = x.by === null ? '' : x.at === null ? x.by.name : t('inboxNow.transfer.by', { name: x.by.name, ago: waitedText(x.at, clock.now, t) });
                    return (
                        <li key={x.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:px-4 igr:py-3 igr:sm:px-5">
                            <ArrowLeftRight className="igr:size-4 igr:shrink-0 igr:self-start igr:translate-y-0.5 igr:text-muted-foreground" aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                                <p role="status" className="igr:text-support igr:font-medium igr:text-pretty igr:text-foreground">
                                    {title}
                                </p>
                                <p className="igr:text-caption igr:text-pretty igr:text-muted-foreground igr:tabular-nums">{working(x) ? detail : [by, detail].filter(Boolean).join('. ')}</p>
                                {working(x) ? <Progress value={x.position / Math.max(1, x.status === 'undoing' ? x.moved : x.total)} label={title} className="igr:mt-1.5 igr:max-w-sm" /> : null}
                            </div>
                            {x.can_undo ? (
                                <Button size="sm" variant="outline" className="igr:max-sm:ml-7" loading={undo.isPending && undo.variables === x.id} onClick={() => undo.mutate(x.id)}>
                                    {t('inboxNow.transfer.undo')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}
