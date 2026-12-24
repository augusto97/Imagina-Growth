import { Check, Stamp } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { MissingState } from '@/features/campaigns/MissingState';
import { StepActions } from '@/features/campaigns/WizardParts';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useApproval, useApprovalActions } from './api';
import { AskChangeDialog } from './AskChangeDialog';
import { Comment } from './ApprovalNotice';
import { SeenCampaign } from './SeenCampaign';
import { SendAgainDialog } from './SendAgainDialog';
import type { AnswerResponse, ApprovalRequest, SeenCopy } from './types';

/**
 * Aprobar dentro de la app (0.94.0): lo mismo que la página del enlace, para quien aprueba y tiene cuenta. Quien la pidió ve aquí en qué va
 * cada una. Lo que se aprueba es lo que se ve: al tocar «Aprobar» va su huella y, si alguien la cambió, no queda aprobada.
 */
export function ApprovePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { approvalId = '' } = useParams();
    const canSee = useCan('viewDashboards');
    const approval = useApproval(workspace.id, approvalId);
    const home = canSee ? { to: `/w/${workspace.id}/campanas`, label: t('approvals.page.toCampaigns') } : { to: `/w/${workspace.id}`, label: t('approvals.page.toHome') };

    if (blockedByError(approval)) {
        const gone = isApiError(approval.error, 'not_found') ? 'gone' : isApiError(approval.error, 'forbidden') ? 'other' : null;
        return gone ? (
            <MissingState icon={Stamp} title={t(`approvals.page.${gone}`)} description={t(`approvals.page.${gone}Help`)} backTo={home.to} backLabel={home.label} />
        ) : (
            <ErrorState error={approval.error} onRetry={() => void approval.refetch()} />
        );
    }
    if (approval.isPending) {
        return (
            <div className="igr:space-y-5" aria-busy>
                <Skeleton className="igr:h-9 igr:w-80 igr:max-w-full" />
                <Skeleton className="igr:h-[480px] igr:rounded-xl" />
            </div>
        );
    }
    return (
        <>
            <StaleLine query={approval} />
            <Request request={approval.data} back={canSee ? home : null} />
        </>
    );
}

function Request({ request: r, back }: { request: ApprovalRequest; back: { to: string; label: string } | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { answer } = useApprovalActions(workspace.id);
    const [changing, setChanging] = useState<SeenCopy | null>(null);
    const [again, setAgain] = useState(false);
    const waiting = r.items.filter((i) => i.status === 'waiting');
    const many = r.items.length > 1;
    const when = formatDateTime(r.asked_at, workspace.locale, workspace.timezone);
    const [answered, setAnswered] = useState<string>();
    useNextOne(r.items, answered);

    const told = (out: AnswerResponse, asked: SeenCopy[], done: string) => {
        setAnswered(asked[0]?.id);
        const results = asked.map((i) => out.results[i.id]);
        if (results.includes('changed')) toast.error(t('approvals.page.changed'), t('approvals.page.changedHelp'));
        else if (results.includes('closed')) toast.info(t('approvals.page.closed'));
        else toast.success(done);
    };
    const approve = (items: SeenCopy[]) =>
        answer.mutate(
            { id: r.id, approve: Object.fromEntries(items.map((i) => [i.id, i.fingerprint ?? ''])) },
            { onSuccess: (out) => told(out, items, t('approvals.page.approved', { count: items.length })), onError: (e) => toast.error(errorMessage(e, t)) },
        );
    const busy = (i: SeenCopy) => answer.isPending && 'approve' in answer.variables && i.id in answer.variables.approve;

    const title = r.can_answer
        ? t('approvals.page.title', { count: waiting.length })
        : waiting.length > 0
          ? t('approvals.sent.title', { count: waiting.length, who: r.who })
          : t('approvals.page.answered');
    const only = !many && waiting.length === 1 ? waiting[0] : undefined;

    return (
        <>
            <PageHeader
                title={title}
                breadcrumb={back ? [{ label: back.label, to: back.to }] : false}
                description={r.asked_by ? t(`approvals.page.${r.to_me ? 'askedYou' : 'askedWho'}`, { name: r.asked_by, person: r.person ?? r.who, when, count: r.items.length }) : undefined}
                actions={
                    r.share && !r.can_answer ? (
                        <Button type="button" variant="outline" onClick={() => setAgain(true)}>
                            {t('approvals.notice.again')}
                        </Button>
                    ) : undefined
                }
            />
            <div className="igr:space-y-5">
                {r.items.map((item, i) => (
                    <Item
                        key={item.id}
                        item={item}
                        request={r}
                        place={many ? t('approvals.page.place', { n: i + 1, total: r.items.length }) : null}
                        // Con una sola, los botones van en la barra de abajo: el mensaje puede ser largo y siempre quedan a la mano.
                        actions={
                            many && r.can_answer && item.status === 'waiting' ? (
                                <>
                                    <Button type="button" variant="outline" aria-label={t('approvals.page.changeNamed', { name: nameOf(item) })} onClick={() => setChanging(item)}>
                                        {t('approvals.page.change')}
                                    </Button>
                                    <Button type="button" loading={busy(item)} aria-label={t('approvals.page.approveNamed', { name: nameOf(item) })} onClick={() => approve([item])}>
                                        <Check aria-hidden />
                                        {t('approvals.page.approve')}
                                    </Button>
                                </>
                            ) : null
                        }
                    />
                ))}
            </div>
            {r.can_answer && (only || waiting.length > 1) ? (
                <StepActions note={only ? t(`approvals.page.${nextOf(r, only)}`) : undefined}>
                    {only ? (
                        <>
                            <Button type="button" variant="outline" onClick={() => setChanging(only)}>
                                {t('approvals.page.change')}
                            </Button>
                            <Button type="button" loading={busy(only)} onClick={() => approve([only])}>
                                <Check aria-hidden />
                                {t('approvals.page.approve')}
                            </Button>
                        </>
                    ) : (
                        <Button type="button" loading={answer.isPending && waiting.every(busy)} onClick={() => approve(waiting)}>
                            <Check aria-hidden />
                            {t('approvals.page.approveAll', { count: waiting.length })}
                        </Button>
                    )}
                </StepActions>
            ) : null}
            {changing ? (
                <AskChangeDialog
                    name={many ? nameOf(changing) : null}
                    who={r.asked_by}
                    loading={answer.isPending}
                    error={answer.error ? errorMessage(answer.error, t) : undefined}
                    onClose={() => {
                        answer.reset();
                        setChanging(null);
                    }}
                    onSend={(comment) =>
                        answer.mutate(
                            { id: r.id, change: changing.id, seen: changing.fingerprint ?? '', comment },
                            {
                                onSuccess: (out) => {
                                    told(out, [changing], t('approvals.page.changeSent', { name: r.asked_by ?? '' }));
                                    setChanging(null);
                                },
                            },
                        )
                    }
                />
            ) : null}
            {again ? <SendAgainDialog request={r.id} who={r.who} onClose={() => setAgain(false)} /> : null}
        </>
    );
}

/**
 * Después de responder una se baja a la siguiente que espera o, si no falta ninguna, a la respondida: el botón que se tocó ya no está, y en un
 * celular la que sigue quedaba a la mitad.
 */
function useNextOne(items: SeenCopy[], answered: string | undefined): void {
    const moved = useRef<string>(undefined);
    useEffect(() => {
        const at = items.findIndex((i) => i.id === answered);
        if (at < 0 || moved.current === answered || items[at]?.status === 'waiting') return;
        moved.current = answered;
        const waits = (i: SeenCopy) => i.status === 'waiting';
        const next = items.slice(at).find(waits) ?? items.find(waits) ?? items[at];
        const heading = document.getElementById(headingOf(next?.id ?? ''));
        heading?.focus({ preventScroll: true });
        // jsdom no trae `scrollIntoView`.
        (heading as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'start' });
    }, [items, answered]);
}

const headingOf = (id: string): string => `aprobar-${id}`;

/** El nombre con que el equipo conoce la campaña; si ya se borró, las primeras palabras del mensaje. */
const nameOf = (item: SeenCopy): string => item.campaign?.name ?? item.title;

/** Qué va a pasar al tocar «Aprobar». */
const nextOf = (r: ApprovalRequest, item: SeenCopy): string => (r.on_approve === 'notify' ? 'thenNotify' : item.dated ? 'thenSend' : 'thenNow');

function Item({ item, request: r, place, actions }: { item: SeenCopy; request: ApprovalRequest; place: string | null; actions: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSee = useCan('viewDashboards');
    const waiting = item.status === 'waiting';
    const seen = <SeenCampaign copy={item} business={workspace.name} wide />;
    return (
        <Card role="region" className="igr:overflow-hidden" aria-labelledby={headingOf(item.id)}>
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-x-4 igr:gap-y-1 igr:px-4 igr:pt-4 igr:sm:px-5">
                <div className="igr:min-w-0">
                    {place ? <p className="igr:text-caption igr:text-muted-foreground">{place}</p> : null}
                    <h2 id={headingOf(item.id)} tabIndex={-1} className="igr:scroll-mt-20 igr:text-heading igr:font-semibold igr:break-words igr:outline-none">
                        {nameOf(item)}
                    </h2>
                </div>
                {canSee && item.campaign ? (
                    <Link to={`/w/${workspace.id}/campanas/${item.campaign.id}${item.campaign.status === 'draft' ? '/editar?paso=review' : ''}`} className="igr:rounded-sm igr:text-support igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none">
                        {t('approvals.page.open')}
                    </Link>
                ) : null}
            </div>
            {waiting ? (
                <div className="igr:px-4 igr:py-4 igr:sm:px-5">{seen}</div>
            ) : (
                <>
                    <div className="igr:px-4 igr:pt-2 igr:pb-4 igr:text-support igr:sm:px-5">
                        <Answered item={item} />
                    </div>
                    <Fold label={t('approvals.page.see')} className="igr:border-t">
                        <div className="igr:px-4 igr:pb-5 igr:sm:px-5">{seen}</div>
                    </Fold>
                </>
            )}
            {actions ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:px-4 igr:py-3 igr:sm:px-5">
                    <p className="igr:mr-auto igr:text-support igr:text-muted-foreground">{t(`approvals.page.${nextOf(r, item)}`)}</p>
                    {actions}
                </div>
            ) : null}
        </Card>
    );
}

/** Qué pasó con la que ya no espera respuesta. */
function Answered({ item: i }: { item: SeenCopy }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = formatDateTime(i.answered_at, workspace.locale, workspace.timezone);
    if (i.status === 'approved') {
        return (
            <>
                <p className="igr:font-semibold igr:text-success">{t('approvals.proof.status.approved', { name: i.answered_name ?? '' })}</p>
                <p className="igr:text-muted-foreground">
                    {when}. {t(`approvals.page.outcome.${i.outcome ?? 'settling'}`)}
                </p>
            </>
        );
    }
    if (i.status === 'changes') {
        return (
            <>
                <p className="igr:font-semibold igr:text-warning">{t('approvals.proof.status.changes', { name: i.answered_name ?? '' })}</p>
                <Comment text={i.comment} />
                <p className="igr:text-muted-foreground">{when}</p>
            </>
        );
    }
    return <p className="igr:text-muted-foreground">{i.status === 'outdated' && i.changed ? t('approvals.page.outdatedWhat', { what: i.changed }) : t(`approvals.page.${i.status === 'outdated' || i.status === 'expired' ? i.status : 'cancelled'}`)}</p>;
}
