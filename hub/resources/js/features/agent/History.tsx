import { History as HistoryIcon, RotateCcw, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import { type StudioSection } from './logic';
import { type AgentLookup, MAIN_AGENT } from './agents';
import { useAgents } from './agentsApi';
import { changeSideText } from './changeText';
import { ChangeSide, changeName } from './Publish';
import { type AgentVersionRow, type VersionChange, undoMinutesLeft } from './quality';
import { useRestoreVersion, useUndoVersion, useVersion, useVersions } from './qualityApi';

/*
 * «Historial» (0.18.0, #35): cada publicación queda como una versión con quién la hizo, cuándo y qué cambió. «Volver a
 * esta versión» la deja en el borrador (para probarla y publicarla); «Deshacer» revierte la última publicación en sus
 * primeros minutos.
 */

/** El historial de versiones: desde la 0.32.0, una parte de «Pruébalo» (antes una sección aparte). */
export function HistorySection({ onGo }: { onGo: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const versions = useVersions(workspace.id);
    const [open, setOpen] = useState<string | null>(null);

    return (
        <>
            <StaleLine query={versions} />
            {blockedByError(versions) ? <ErrorState error={versions.error} onRetry={() => void versions.refetch()} /> : null}
            {versions.isPending ? <Skeleton className="igr:h-64 igr:rounded-xl" /> : null}
            {versions.data && versions.data.versions.length === 0 ? (
                <EmptyState
                    icon={HistoryIcon}
                    title={t('agent.history.emptyTitle')}
                    description={t('agent.history.emptyBody')}
                    steps={[t('agent.history.step1'), t('agent.history.step2'), t('agent.history.step3')]}
                    action={
                        <Button type="button" variant="outline" onClick={() => onGo('conocimiento', 'instrucciones')}>
                            {t('agent.history.goEdit')}
                        </Button>
                    }
                />
            ) : null}
            {versions.data && versions.data.versions.length > 0 ? (
                <div className="igr:space-y-3">
                    {versions.data.draft.pending > 0 ? <Callout tone="warning">{t('agent.history.draftPending', { count: versions.data.draft.pending })}</Callout> : null}
                    <ol className="igr:relative igr:space-y-2 igr:before:absolute igr:before:top-3 igr:before:bottom-3 igr:before:left-[15px] igr:before:w-px igr:before:bg-border" aria-label={t('agent.history.listLabel')}>
                        {versions.data.versions.map((v) => (
                            <VersionItem key={v.id} v={v} undoWindow={versions.data.undo_minutes} canManage={versions.data.can_manage} onOpen={() => setOpen(v.id)} />
                        ))}
                    </ol>
                </div>
            ) : null}
            <VersionSheet id={open} onClose={() => setOpen(null)} canManage={versions.data?.can_manage ?? false} undoWindow={versions.data?.undo_minutes ?? 0} onGo={onGo} />
        </>
    );
}

function VersionItem({ v, undoWindow, canManage, onOpen }: { v: AgentVersionRow; undoWindow: number; canManage: boolean; onOpen: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const names = v.changes.slice(0, 3).map((c) => changeLabel(t, c));
    const more = v.changes.length - names.length;
    return (
        <li className="igr:relative igr:flex igr:gap-3">
            <span
                className={cn(
                    'igr:relative igr:z-[1] igr:mt-3 igr:flex igr:size-[30px] igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:border igr:bg-card igr:text-caption igr:font-semibold igr:tabular-nums',
                    v.current && 'igr:border-primary igr:bg-primary igr:text-primary-foreground',
                )}
                aria-hidden
            >
                {v.number}
            </span>
            <button
                type="button"
                onClick={onOpen}
                className="igr:min-w-0 igr:flex-1 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:text-left igr:shadow-xs igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
            >
                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                    {t('agent.history.version', { number: v.number })}
                    {v.current ? <Badge variant="brand">{t('agent.history.current')}</Badge> : null}
                    {v.source !== 'publish' ? <Badge variant="outline">{t(`agent.history.source.${v.source}`, { number: v.restored_from ?? '' })}</Badge> : null}
                    {v.can_undo && canManage ? <Badge variant="warning">{t('agent.history.undoable', { count: undoMinutesLeft(v.published_at, undoWindow) })}</Badge> : null}
                </span>
                <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">
                    {v.published_by ? t('agent.history.by', { name: v.published_by, when: formatRelative(v.published_at, workspace.locale) }) : formatRelative(v.published_at, workspace.locale)}
                    <span className="igr:sr-only"> ({formatDateTime(v.published_at, workspace.locale)})</span>
                </span>
                {names.length > 0 ? (
                    <span className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                        {names.map((n, i) => (
                            <Badge key={i} variant="secondary" className="igr:max-w-full igr:truncate">
                                {n}
                            </Badge>
                        ))}
                        {more > 0 ? <Badge variant="outline">{t('agent.history.more', { count: more })}</Badge> : null}
                    </span>
                ) : null}
            </button>
        </li>
    );
}

/** El nombre corto de un cambio guardado en la versión («Procedimiento: Devoluciones · cambió»). */
function changeLabel(t: ReturnType<typeof useTranslation>['t'], c: VersionChange): string {
    return `${changeName(t, c)} · ${t(`agent.publish.change.${c.change}`, { defaultValue: c.change })}`;
}

/** El detalle de una versión: lo que cambiaría si vuelves a ella, «Volver a esta versión» y «Deshacer». */
function VersionSheet({ id, onClose, canManage, undoWindow, onGo }: { id: string | null; onClose: () => void; canManage: boolean; undoWindow: number; onGo: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const detail = useVersion(workspace.id, id);
    const restore = useRestoreVersion(workspace.id);
    const undo = useUndoVersion(workspace.id);
    const [confirm, setConfirm] = useState<'restore' | 'undo' | null>(null);
    const v = detail.data?.version;
    const agents = useAgents(workspace.id, 'draft', id !== null);
    const lookup: AgentLookup = { agents: agents.data?.agents ?? [], accounts: agents.data?.accounts ?? [], main: { key: MAIN_AGENT, name: t('agent.agents.main'), avatar: null } };
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    return (
        <Sheet open={id !== null} onOpenChange={(o) => (o ? null : onClose())}>
            <SheetContent side="right" className="igr:sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{v ? t('agent.history.version', { number: v.number }) : t('agent.history.loading')}</SheetTitle>
                    <SheetDescription>{v ? (v.published_by ? t('agent.history.byFull', { name: v.published_by, date: formatDateTime(v.published_at, workspace.locale) }) : formatDateTime(v.published_at, workspace.locale)) : ''}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-3">
                    <StaleLine query={detail} />
                    {blockedByError(detail) ? <ErrorState error={detail.error} onRetry={() => void detail.refetch()} /> : null}
                    {detail.isPending && id !== null ? <Skeleton className="igr:h-48 igr:rounded-xl" /> : null}
                    {detail.data ? (
                        <>
                            <p className="igr:text-support igr:text-muted-foreground">{v?.current ? t('agent.history.isCurrent') : t('agent.history.diffHelp')}</p>
                            {!v?.current && detail.data.diff.length === 0 ? <Callout tone="info">{t('agent.history.same')}</Callout> : null}
                            {!v?.current
                                ? detail.data.diff.map((c) => (
                                      <article key={`${c.kind}-${c.key}`} className="igr:rounded-lg igr:border igr:p-3">
                                          <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                              <Badge variant="secondary">{t(`agent.publish.kind.${c.kind}`)}</Badge>
                                              {changeName(t, c)}
                                          </p>
                                          <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                              <ChangeSide label={t('agent.history.now')} text={changeSideText(t, c, c.before, lookup)} />
                                              <ChangeSide label={t('agent.history.then', { number: v?.number ?? '' })} text={changeSideText(t, c, c.after, lookup)} highlight />
                                          </div>
                                      </article>
                                  ))
                                : v.changes.map((c, i) => (
                                      <p key={i} className="igr:rounded-lg igr:border igr:px-3 igr:py-2 igr:text-support">
                                          {changeLabel(t, c)}
                                      </p>
                                  ))}
                        </>
                    ) : null}
                </SheetBody>
                {v && canManage ? (
                    <SheetFooter className="igr:flex-wrap">
                        {v.can_undo ? (
                            <Button type="button" variant="outline" onClick={() => setConfirm('undo')}>
                                <Undo2 aria-hidden />
                                {t('agent.history.undo', { count: undoMinutesLeft(v.published_at, undoWindow) })}
                            </Button>
                        ) : null}
                        {!v.current ? (
                            <Button type="button" onClick={() => setConfirm('restore')} disabled={detail.data?.diff.length === 0}>
                                <RotateCcw aria-hidden />
                                {t('agent.history.restore')}
                            </Button>
                        ) : null}
                    </SheetFooter>
                ) : null}
                <ConfirmDialog
                    open={confirm === 'restore'}
                    onOpenChange={(o) => setConfirm(o ? 'restore' : null)}
                    title={t('agent.history.restoreTitle', { number: v?.number ?? '' })}
                    description={detail.data && detail.data.draft.pending > 0 ? t('agent.history.restoreOverDraft', { count: detail.data.draft.pending }) : t('agent.history.restoreBody')}
                    confirmLabel={t('agent.history.restore')}
                    loading={restore.isPending}
                    onConfirm={() =>
                        id !== null &&
                        restore.mutate(id, {
                            onSuccess: (r) => {
                                setConfirm(null);
                                onClose();
                                toast.success(t('agent.history.restored', { number: r.number }), t('agent.history.restoredHelp'));
                                onGo('probar', 'casos');
                            },
                            onError: fail,
                        })
                    }
                />
                <ConfirmDialog
                    open={confirm === 'undo'}
                    onOpenChange={(o) => setConfirm(o ? 'undo' : null)}
                    tone="danger"
                    title={t('agent.history.undoTitle', { number: v?.number ?? '' })}
                    description={t('agent.history.undoBody')}
                    confirmLabel={t('agent.history.undoConfirm')}
                    loading={undo.isPending}
                    onConfirm={() =>
                        id !== null &&
                        undo.mutate(id, {
                            onSuccess: (r) => {
                                setConfirm(null);
                                onClose();
                                toast.success(t('agent.history.undone', { number: r.version.number }));
                            },
                            onError: fail,
                        })
                    }
                />
            </SheetContent>
        </Sheet>
    );
}
