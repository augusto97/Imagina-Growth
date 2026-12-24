import { FileSearch, MessagesSquare } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type ActionRun, type AgentAction, errorKey, runTone } from './actions';
import { useActionRun, useActionRuns } from './actionsApi';

/*
 * El historial de una acción (0.22.0): las últimas ejecuciones con su fecha, el chat, el resultado y el tiempo, sin datos
 * del cliente en la lista. El detalle (lo que entró y lo que salió) es solo para quien gestiona la bandeja.
 */

export function ActionHistory({ action, onClose }: { action: Pick<AgentAction, 'id' | 'name'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSeeDetail = useCan('manageInbox');
    const runs = useActionRuns(workspace.id, action.id);
    const [open, setOpen] = useState<string | null>(null);
    const rows = runs.data?.pages.flatMap((p) => p.runs) ?? [];

    return (
        <Sheet open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{t('agent.actions.history.title', { name: action.name })}</SheetTitle>
                    <SheetDescription>{t('agent.actions.history.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-3">
                    <StaleLine query={runs} />
                    {blockedByError(runs) ? <ErrorState error={runs.error} onRetry={() => void runs.refetch()} /> : null}
                    {runs.isPending ? (
                        <div className="igr:space-y-2">
                            <Skeleton className="igr:h-14 igr:rounded-lg" />
                            <Skeleton className="igr:h-14 igr:rounded-lg" />
                        </div>
                    ) : null}
                    {runs.isSuccess && rows.length === 0 ? <p className="igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.actions.history.empty')}</p> : null}
                    {rows.length > 0 ? (
                        <ul className="igr:divide-y igr:rounded-xl igr:border">
                            {rows.map((run) => (
                                <RunRow key={run.id} run={run} canSeeDetail={canSeeDetail} onOpen={() => setOpen(run.id)} />
                            ))}
                        </ul>
                    ) : null}
                    {runs.hasNextPage ? (
                        <Button type="button" variant="outline" size="sm" className="igr:w-full" loading={runs.isFetchingNextPage} onClick={() => void runs.fetchNextPage()}>
                            {t('agent.actions.history.more')}
                        </Button>
                    ) : null}
                </SheetBody>
            </SheetContent>
            {canSeeDetail ? <RunDialog run={open} onClose={() => setOpen(null)} /> : null}
        </Sheet>
    );
}

/** Decir que no lo puede hacer el cliente o alguien del equipo (0.90.0). */
const runLabel = (run: Pick<ActionRun, 'status' | 'decided_by'>) => `agent.actions.runStatus.${run.status === 'declined' && run.decided_by ? 'declinedTeam' : run.status}`;

function RunRow({ run, canSeeDetail, onOpen }: { run: ActionRun; canSeeDetail: boolean; onOpen: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5 igr:px-3 igr:py-2.5">
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    <Badge variant={runTone(run.status)}>{t(runLabel(run))}</Badge>
                    {run.is_test ? <Badge variant="outline">{t('agent.actions.history.test')}</Badge> : null}
                    <span className="igr:text-caption igr:text-muted-foreground">{formatDateTime(run.created_at, workspace.locale, workspace.timezone)}</span>
                </p>
                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {[
                        run.decided_by ? t('agent.actions.history.decidedBy', { name: run.decided_by }) : null,
                        run.ms !== null ? t('agent.actions.test.ms', { ms: formatNumber(run.ms, workspace.locale) }) : null,
                        run.http_status !== null ? t('agent.actions.test.status', { code: run.http_status }) : null,
                        run.error ? t(`agent.actions.errors.${errorKey(run.error)}`) : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
            </div>
            <div className="igr:flex igr:shrink-0 igr:gap-1">
                {run.conversation_id ? (
                    <Button asChild size="sm" variant="ghost">
                        <Link to={`/w/${workspace.id}/bandeja/${run.conversation_id}`}>
                            <MessagesSquare aria-hidden />
                            {t('agent.actions.history.chat')}
                        </Link>
                    </Button>
                ) : null}
                {canSeeDetail ? (
                    <Button type="button" size="sm" variant="ghost" onClick={onOpen}>
                        <FileSearch aria-hidden />
                        {t('agent.actions.history.detail')}
                    </Button>
                ) : null}
            </div>
        </li>
    );
}

function Json({ value }: { value: unknown }) {
    const { t } = useTranslation();
    if (value === null || value === undefined) return <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.history.nothing')}</p>;
    return <pre className="igr:max-h-56 igr:overflow-auto igr:rounded-lg igr:bg-muted/50 igr:p-2 igr:font-mono igr:text-caption igr:break-words igr:whitespace-pre-wrap">{typeof value === 'string' ? value : JSON.stringify(value, null, 2)}</pre>;
}

function RunDialog({ run, onClose }: { run: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const detail = useActionRun(workspace.id, run);
    return (
        <Dialog open={run !== null} onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agent.actions.history.detailTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.actions.history.detailHelp')}</DialogDescription>
                </DialogHeader>
                <StaleLine query={detail} />
                {blockedByError(detail) ? <ErrorState error={detail.error} /> : null}
                {detail.isPending ? <Skeleton className="igr:h-32 igr:rounded-lg" /> : null}
                {detail.data ? (
                    <div className="igr:space-y-3 igr:text-support">
                        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                            <Badge variant={runTone(detail.data.status)}>{t(runLabel(detail.data))}</Badge>
                            <span className="igr:text-caption igr:text-muted-foreground">{formatDateTime(detail.data.created_at, workspace.locale, workspace.timezone)}</span>
                            {detail.data.decided_by ? <span className="igr:text-caption igr:text-muted-foreground">· {t('agent.actions.history.decidedBy', { name: detail.data.decided_by })}</span> : null}
                        </p>
                        <div>
                            <p className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agent.actions.history.input')}</p>
                            <Json value={detail.data.input} />
                        </div>
                        <div>
                            <p className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agent.actions.history.output')}</p>
                            <Json value={detail.data.output} />
                        </div>
                    </div>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}
