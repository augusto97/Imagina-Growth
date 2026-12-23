import { CloudUpload, Eye, FlaskConical, History, RotateCcw, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Callout } from '@/components/ui/callout';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import { type AgentLookup, MAIN_AGENT } from './agents';
import { changeSideText } from './changeText';
import { useAgents } from './agentsApi';
import { type DraftSummary } from './procedures';
import { useAgentConfig, useDiscardConfig, usePublishConfig } from './proceduresApi';
import { runActive, undoMinutesLeft } from './quality';
import { useRunTests, useTests, useUndoVersion, useVersions } from './qualityApi';
import { RunDialog } from './TestCases';

/*
 * Borrador y publicar (0.17.0, #32): lo que se cambia en el estudio (secciones, procedimientos, ficha y «Cómo atiende»)
 * queda en el borrador; el agente sigue con lo publicado hasta «Publicar». Sin cambios pendientes, esta barra no aparece.
 */

/**
 * La barra de lo que falta publicar: ver los cambios (antes y después), probarlos con los casos de prueba (0.18.0: lo
 * publicado y el borrador lado a lado; con «Probar siempre antes de publicar», «Publicar» corre los casos primero),
 * descartarlos o publicarlos. Sin cambios pendientes y recién publicado, ofrece «Deshacer».
 */
export function PublishBar({ draft, dirty, onDiscarded }: { draft: DraftSummary | undefined; dirty: boolean; onDiscarded?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const publish = usePublishConfig(workspace.id);
    const discard = useDiscardConfig(workspace.id);
    const pending = (draft?.pending ?? 0) > 0;
    const tests = useTests(workspace.id, pending);
    const run = useRunTests(workspace.id);
    const [runId, setRunId] = useState<string | null>(null);
    const [changes, setChanges] = useState(false);
    const [confirm, setConfirm] = useState(false);
    if (!draft) return null;
    if (!pending) return <UndoStrip draft={draft} />;

    const doPublish = () =>
        publish.mutate(undefined, {
            onSuccess: (r) => {
                setChanges(false);
                setRunId(null);
                toast.success(t('agent.publish.published', { number: r.version.number }), t('agent.publish.undoHint'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    const cases = tests.data ? tests.data.cases.filter((c) => c.status === 'active').length : 0;
    const maxCases = tests.data?.limits.max_cases ?? cases;
    const canTest = cases > 0 && Boolean(tests.data?.ai_available) && !runActive(tests.data?.last_run);
    const testFirst = canTest && Boolean(tests.data?.settings.test_before_publish);
    const startTests = (purpose: 'manual' | 'before_publish') =>
        run.mutate({ target: 'compare', purpose }, { onSuccess: (r) => setRunId(r.run.id), onError: (e) => toast.error(errorMessage(e, t)) });
    const onPublish = () => (testFirst ? startTests('before_publish') : doPublish());
    return (
        <section
            aria-label={t('agent.publish.label')}
            className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:px-4 igr:py-3 igr:shadow-xs"
        >
            <span className="igr:relative igr:flex igr:size-2.5" aria-hidden>
                <span className="igr:absolute igr:inline-flex igr:size-full igr:animate-ping igr:rounded-full igr:bg-warning-icon igr:motion-reduce:animate-none" />
                <span className="igr:relative igr:inline-flex igr:size-2.5 igr:rounded-full igr:bg-warning-icon" />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium">{t('agent.publish.pending', { count: draft.pending })}</p>
                <p className="igr:text-support igr:text-muted-foreground">
                    {dirty ? t('agent.publish.saveFirst') : t('agent.publish.help')}
                    {draft.version !== null && draft.published_at ? ` ${t('agent.publish.lastVersion', { number: draft.version, date: formatDateTime(draft.published_at, workspace.locale) })}` : ''}
                </p>
            </div>
            <div className="igr:flex igr:w-full igr:flex-wrap igr:gap-2 igr:sm:w-auto">
                <Button type="button" size="sm" variant="ghost" onClick={() => setChanges(true)}>
                    <Eye aria-hidden />
                    {t('agent.publish.see')}
                </Button>
                <Button type="button" size="sm" variant="outline" onClick={() => setConfirm(true)} disabled={discard.isPending}>
                    <RotateCcw aria-hidden />
                    {t('agent.publish.discard')}
                </Button>
                {canTest && !testFirst ? (
                    <Button type="button" size="sm" variant="outline" onClick={() => startTests('manual')} loading={run.isPending} disabled={dirty || run.isPending}>
                        <FlaskConical aria-hidden />
                        {cases > maxCases ? t('agent.tests.runSome', { run: maxCases, total: cases }) : t('agent.publish.test', { count: cases })}
                    </Button>
                ) : null}
                <Button type="button" size="sm" onClick={onPublish} loading={publish.isPending || run.isPending} disabled={dirty || publish.isPending || run.isPending}>
                    {testFirst ? <FlaskConical aria-hidden /> : <CloudUpload aria-hidden />}
                    {testFirst ? t('agent.publish.testAndPublish') : t('agent.publish.publish')}
                </Button>
            </div>
            <ChangesDialog open={changes} onOpenChange={setChanges} onPublish={onPublish} publishing={publish.isPending || run.isPending} dirty={dirty} />
            <RunDialog
                runId={runId}
                onOpenChange={(o) => (o ? null : setRunId(null))}
                footer={(d) =>
                    runActive(d.run) ? null : (
                        <div className="igr:space-y-3 igr:border-t igr:pt-3">
                            {d.run.regressions > 0 ? <Callout tone="danger">{t('agent.publish.regressions', { count: d.run.regressions })}</Callout> : null}
                            {d.run.regressions === 0 && d.run.failed + d.run.errors > 0 ? <Callout tone="warning">{t('agent.publish.someFail')}</Callout> : null}
                            {/* Que nadie publique creyendo que se probó todo (0.78.0). */}
                            {d.run.cases_total < cases ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.publish.partial', { run: d.run.cases_total, total: cases })}</p> : null}
                            <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                                <Button type="button" variant="ghost" onClick={() => setRunId(null)}>
                                    {t('agent.publish.keepEditing')}
                                </Button>
                                <Button type="button" variant={d.run.regressions > 0 ? 'outline' : 'default'} onClick={doPublish} loading={publish.isPending} disabled={dirty}>
                                    <CloudUpload aria-hidden />
                                    {d.run.regressions > 0 ? t('agent.publish.publishAnyway') : t('agent.publish.publish')}
                                </Button>
                            </div>
                        </div>
                    )
                }
            />
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                tone="danger"
                title={t('agent.publish.discardTitle')}
                description={t('agent.publish.discardBody', { count: draft.pending })}
                confirmLabel={t('agent.publish.discard')}
                loading={discard.isPending}
                onConfirm={() =>
                    discard.mutate(undefined, {
                        onSuccess: () => {
                            setConfirm(false);
                            onDiscarded?.();
                            toast.success(t('agent.publish.discarded'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </section>
    );
}

/**
 * «Deshacer» la publicación recién hecha (0.18.0): solo la última, en sus primeros minutos y sin cambios pendientes. El
 * estudio se vuelve a montar al publicar, así que esto sale de los datos (la versión vigente y si aún se puede).
 */
function UndoStrip({ draft }: { draft: DraftSummary }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const recent = draft.published_at !== null && undoMinutesLeft(draft.published_at, 60) > 0;
    const versions = useVersions(workspace.id, recent);
    const undo = useUndoVersion(workspace.id);
    const [confirm, setConfirm] = useState(false);
    const current = versions.data?.versions.find((v) => v.current && v.can_undo);
    if (!current || !versions.data?.can_manage) return null;
    const left = undoMinutesLeft(current.published_at, versions.data.undo_minutes);
    if (left === 0) return null;
    return (
        <section aria-label={t('agent.publish.undoLabel')} className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:border-success-line igr:bg-success-soft igr:px-4 igr:py-3">
            <p className="igr:min-w-0 igr:flex-1 igr:text-support">
                <span className="igr:font-medium">{t('agent.publish.justPublished', { number: current.number })}</span>{' '}
                <span className="igr:text-muted-foreground">{t('agent.publish.undoLeft', { count: left })}</span>
            </p>
            <Button type="button" size="sm" variant="outline" onClick={() => setConfirm(true)}>
                <Undo2 aria-hidden />
                {t('agent.publish.undo')}
            </Button>
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                tone="danger"
                title={t('agent.history.undoTitle', { number: current.number })}
                description={t('agent.history.undoBody')}
                confirmLabel={t('agent.history.undoConfirm')}
                loading={undo.isPending}
                onConfirm={() =>
                    undo.mutate(current.id, {
                        onSuccess: (r) => {
                            setConfirm(false);
                            toast.success(t('agent.history.undone', { number: r.version.number }));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </section>
    );
}

/** Una parte de los ajustes como se llama en la pantalla (`handoff_rules` o `handoff_rules.on_sale` → «Avisos y traspasos»). */
export function settingName(t: ReturnType<typeof useTranslation>['t'], field: string): string {
    const key = field.split('.')[0] ?? field;
    return t(`agent.publish.fields.${key}`, { defaultValue: key });
}

/** El nombre de un cambio: el de la sección o el procedimiento, o el de la parte de «Cómo atiende» o la ficha. */
export function changeName(t: ReturnType<typeof useTranslation>['t'], c: { kind: string; key: string; name?: string | null }): string {
    if (c.name) return c.name;
    if (c.kind === 'routing') return t('agent.agents.rules.title');
    if (c.kind === 'setting') return settingName(t, c.key);
    if (c.kind === 'profile') return t(`agent.knowledge.profile.labels.store.${c.key}`, { defaultValue: c.key });
    return c.key;
}

/** «Ver cambios»: lo publicado y lo del borrador lado a lado, y las últimas versiones con quién las publicó. */
export function ChangesDialog({ open, onOpenChange, onPublish, publishing, dirty }: { open: boolean; onOpenChange: (o: boolean) => void; onPublish: () => void; publishing: boolean; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const config = useAgentConfig(workspace.id, open);
    // Los agentes y las reglas (0.23.0) se leen en frases, con los nombres de cada agente.
    const agents = useAgents(workspace.id, 'draft', open);
    const lookup: AgentLookup = { agents: agents.data?.agents ?? [], accounts: agents.data?.accounts ?? [], main: { key: MAIN_AGENT, name: t('agent.agents.main'), avatar: null } };
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{t('agent.publish.changesTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.publish.changesHelp')}</DialogDescription>
                </DialogHeader>
                {config.isPending ? <Skeleton className="igr:h-48 igr:rounded-xl" /> : null}
                <StaleLine query={config} />
                {blockedByError(config) ? <ErrorState error={config.error} onRetry={() => void config.refetch()} /> : null}
                {config.data ? (
                    <div className="igr:max-h-[60vh] igr:space-y-3 igr:overflow-y-auto igr:pr-1">
                        {config.data.changes.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.publish.none')}</p> : null}
                        {config.data.changes.map((c) => (
                            <article key={`${c.kind}-${c.key}`} className="igr:rounded-lg igr:border igr:p-3">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                    <Badge variant="secondary">{t(`agent.publish.kind.${c.kind}`, { defaultValue: c.kind })}</Badge>
                                    {changeName(t, c)}
                                    <Badge variant={c.change === 'removed' ? 'destructive' : c.change === 'added' ? 'success' : 'warning'}>{t(`agent.publish.change.${c.change}`)}</Badge>
                                </p>
                                <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                    <ChangeSide label={t('agent.publish.before')} text={changeSideText(t, c, c.before, lookup)} />
                                    <ChangeSide label={t('agent.publish.after')} text={changeSideText(t, c, c.after, lookup)} highlight />
                                </div>
                            </article>
                        ))}
                        {config.data.versions.length > 0 ? (
                            <div className="igr:border-t igr:pt-3">
                                <p className="igr:mb-1.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                                    <History className="igr:size-3.5" aria-hidden />
                                    {t('agent.publish.versions')}
                                </p>
                                <ul className="igr:space-y-1 igr:text-caption igr:text-muted-foreground">
                                    {config.data.versions.map((v) => (
                                        <li key={v.id}>
                                            {t(v.published_by ? 'agent.publish.versionBy' : 'agent.publish.versionLine', {
                                                number: v.number,
                                                date: formatDateTime(v.published_at, workspace.locale),
                                                name: v.published_by ?? '',
                                                count: v.changes,
                                            })}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                    </div>
                ) : null}
                {config.data && config.data.can_manage && config.data.changes.length > 0 ? (
                    <div className="igr:flex igr:justify-end">
                        <Button type="button" onClick={onPublish} loading={publishing} disabled={dirty || publishing}>
                            <CloudUpload aria-hidden />
                            {t('agent.publish.publish')}
                        </Button>
                    </div>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

export function ChangeSide({ label, text, highlight }: { label: string; text: string; highlight?: boolean }) {
    const { t } = useTranslation();
    return (
        <div className={highlight ? 'igr:rounded-md igr:bg-success-soft igr:p-2' : 'igr:rounded-md igr:bg-muted/40 igr:p-2'}>
            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{label}</p>
            <p className="igr:mt-1 igr:line-clamp-[12] igr:whitespace-pre-wrap igr:break-words igr:text-caption">
                {text !== '' ? text : <span className="igr:italic igr:text-muted-foreground">{t('agent.publish.empty')}</span>}
            </p>
        </div>
    );
}
