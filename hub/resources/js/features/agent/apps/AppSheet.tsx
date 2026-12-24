import { KeyRound, LogIn, PencilLine, RefreshCw, Unplug } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast, useToasts } from '@/stores/toast';
import { errorMessage } from '../../contacts/errors';
import { MAIN_AGENT, withAgent } from '../agents';
import { studioParams } from '../logic';
import { AccessBox, DisconnectBox, RenameBox } from './AppBoxes';
import { AppMark } from './AppMark';
import { type AgentAppDetail, type AppsLimits, type AppTool, currentTool, fixOf, type ToolAction, type ToolPayload } from './apps';
import { useAgentApp, useAppLogin, useCheckApp, useRemoveTool, useSetTool } from './appsApi';
import { type FormTarget, ToolForm } from './ToolForm';
import { FIRST_LIST, ToolList } from './ToolList';

/*
 * Una app conectada (0.90.0, docs/diseno/conexiones-abiertas.md §4): si no funciona, qué pasó y el botón que lo arregla; y lo que sabe hacer, para
 * prenderlo de a una. Elegir cómo se usa cada una se hace en la misma hoja.
 */

const ActionHistory = lazy(() => import('../ActionHistory').then((m) => ({ default: m.ActionHistory })));

interface Props {
    id: string;
    limits: AppsLimits | undefined;
    actionsOn: boolean;
    /** Lo que pasó al volver a entrar con la cuenta, si no se pudo. */
    notice: string | null;
    onNoticeRead: () => void;
    onClose: () => void;
}

export function AppSheet({ id, limits, actionsOn, notice, onNoticeRead, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useAgentApp(workspace.id, id);
    const set = useSetTool(workspace.id, id);
    const remove = useRemoveTool(workspace.id, id);
    const [params, setParams] = useSearchParams();
    const [list, setList] = useState(FIRST_LIST);
    const [target, setTarget] = useState<FormTarget | null>(null);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [history, setHistory] = useState<ToolAction | null>(null);
    const [box, setBox] = useState<'rename' | 'access' | 'disconnect' | null>(null);
    /** La última que se abrió: al volver, la lista queda en ella. */
    const [last, setLast] = useState<string | null>(null);
    const app = query.data;
    const full = limits !== undefined && limits.on >= limits.tools;

    const edit = (tool: AppTool) => {
        const now = tool.action?.change ? currentTool(tool, app?.tools ?? []) : tool;
        if (now === null) return;
        setLast(now.name);
        setTarget({ tool: now, from: now.name !== tool.name && tool.action !== null ? { was: tool.name, action: tool.action } : null });
    };
    const back = () => {
        setTarget(null);
        setDirty(false);
    };
    const tellOn = () => {
        if (app?.status !== 'on') return toast.success(t('agentApps.tool.waiting', { name: app?.name ?? '' }));
        if (!actionsOn) return toast.info(t('agentApps.tool.skillOff'));
        const to = withAgent(studioParams('probar'), params.get('agente') ?? MAIN_AGENT);
        return useToasts.getState().push({ title: t('agentApps.tool.turnedOn'), tone: 'success', action: { label: t('agentApps.tool.tryIt'), onClick: () => setParams(to) } });
    };
    const save = async (payload: ToolPayload) => {
        const wasOn = target?.tool.action?.on === true;
        await set.mutateAsync(payload);
        back();
        if (wasOn) toast.success(t('agentApps.tool.saved'));
        else tellOn();
    };
    const off = (tool: string) =>
        set.mutate(
            { tool, on: false },
            {
                onSuccess: () => {
                    back();
                    toast.success(t('agentApps.tool.turnedOff'));
                },
                onError: (error) => toast.error(errorMessage(error, t)),
            },
        );
    const again = async (tool: AppTool, payload: ToolPayload) => {
        setBusy(tool.name);
        try {
            await set.mutateAsync(payload);
            toast.success(t('agentApps.tool.again'));
        } catch (error) {
            // Algo ya no cuadra (la app la volvió a cambiar, un dato fijo que ya no sirve): se ve y se arregla en su formulario.
            const fresh = isApiError(error) && error.fieldErrors.seen !== undefined ? (await query.refetch()).data : app;
            const now = currentTool(fresh?.tools.find((x) => x.name === tool.name) ?? tool, fresh?.tools ?? []);
            toast.error(errorMessage(error, t));
            if (now !== null) edit({ ...tool, ...(now.name === tool.name ? now : {}) });
        } finally {
            setBusy(null);
        }
    };
    const reload = async (): Promise<AppTool | null> => {
        const fresh = (await query.refetch()).data;
        const now = fresh?.tools.find((x) => x.name === target?.tool.name && !x.gone && x.why === null) ?? null;
        if (now === null) {
            back();
            toast.info(t('agentApps.change.noLonger'));
        }
        return now;
    };

    return (
        <Sheet open onOpenChange={(open) => (open ? undefined : onClose())}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-xl" dirty={dirty}>
                {app !== undefined && target !== null ? (
                    <ToolForm
                        key={target.tool.name}
                        appName={app.name}
                        target={target}
                        saving={set.isPending && set.variables.on}
                        turningOff={set.isPending && !set.variables.on}
                        onSave={save}
                        onOff={() => off(target.tool.name)}
                        onReload={reload}
                        onHistory={setHistory}
                        onDirty={setDirty}
                        onBack={back}
                    />
                ) : (
                    <>
                        <Heading app={app} failed={blockedByError(query)} onBox={setBox} />
                        <SheetBody className="igr:space-y-5">
                            <StaleLine query={query} />
                            {blockedByError(query) ? (
                                isApiError(query.error) && query.error.status === 404 ? (
                                    <EmptyState size="compact" icon={Unplug} title={t('agentApps.app.missing')} description={t('agentApps.app.missingHelp')} />
                                ) : (
                                    <ErrorState error={query.error} onRetry={() => void query.refetch()} />
                                )
                            ) : null}
                            {query.isPending ? (
                                <div className="igr:space-y-3">
                                    <Skeleton className="igr:h-9 igr:rounded-md" />
                                    <Skeleton className="igr:h-20 igr:rounded-xl" />
                                    <Skeleton className="igr:h-20 igr:rounded-xl" />
                                </div>
                            ) : null}
                            {app !== undefined ? (
                                <>
                                    <Trouble app={app} notice={notice} onNoticeRead={onNoticeRead} onAccess={() => setBox('access')} />
                                    {full ? <Callout tone="neutral">{t('agentApps.tool.full', { max: limits.tools })}</Callout> : null}
                                    {app.tools.length === 0 ? (
                                        app.status === 'on' ? (
                                            <Nothing app={app} />
                                        ) : null
                                    ) : (
                                        <ToolList
                                            app={app}
                                            state={list}
                                            onState={setList}
                                            last={last}
                                            full={full}
                                            busy={busy}
                                            onEdit={edit}
                                            onAgain={(tool, payload) => void again(tool, payload)}
                                            onOff={(tool) => off(tool.name)}
                                            onRemove={(tool) => {
                                                setBusy(tool.name);
                                                remove.mutate(tool.action?.id ?? '', {
                                                    onSuccess: () => toast.success(t('agentApps.tool.removed')),
                                                    onError: (error) => toast.error(errorMessage(error, t)),
                                                    onSettled: () => setBusy(null),
                                                });
                                            }}
                                        />
                                    )}
                                </>
                            ) : null}
                        </SheetBody>
                    </>
                )}
            </SheetContent>
            {app !== undefined && box === 'rename' ? <RenameBox app={app} onClose={() => setBox(null)} /> : null}
            {app !== undefined && box === 'access' ? <AccessBox app={app} onClose={() => setBox(null)} /> : null}
            {app !== undefined && box === 'disconnect' ? <DisconnectBox app={app} onClose={() => setBox(null)} onDone={onClose} /> : null}
            <Suspense fallback={null}>{history !== null ? <ActionHistory action={history} onClose={() => setHistory(null)} /> : null}</Suspense>
        </Sheet>
    );
}

function Heading({ app, failed, onBox }: { app: AgentAppDetail | undefined; failed: boolean; onBox: (box: 'rename' | 'access' | 'disconnect') => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    useNow();
    const check = useCheck(app);
    const login = useAppLogin(workspace.id);
    if (app === undefined) {
        return (
            <SheetHeader>
                <SheetTitle>{t('agentApps.title')}</SheetTitle>
                <SheetDescription className={failed ? 'igr:sr-only' : undefined}>{t('common.loading')}</SheetDescription>
            </SheetHeader>
        );
    }
    return (
        <SheetHeader className="igr:flex-row igr:items-center igr:gap-3">
            <AppMark service={app.service} />
            <div className="igr:min-w-0 igr:flex-1">
                <SheetTitle className="igr:truncate">{app.name}</SheetTitle>
                {/* En el celular no cabe en un renglón: se parte en vez de cortarse. */}
                <SheetDescription className="igr:break-words igr:sm:truncate">
                    {[app.host, app.checked_at === null ? null : t('agentApps.app.checked', { when: formatRelative(app.checked_at, workspace.locale) })].filter(Boolean).join(' · ')}
                </SheetDescription>
            </div>
            <MoreMenu label={t('agentApps.app.more', { name: app.name })} size="sm">
                <DropdownMenuItem onSelect={check.run}>
                    <RefreshCw aria-hidden />
                    {t('agentApps.app.check')}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => onBox('rename')}>
                    <PencilLine aria-hidden />
                    {t('agentApps.app.rename')}
                </DropdownMenuItem>
                {app.auth === 'login' ? (
                    <DropdownMenuItem onSelect={() => void login.go({ id: app.id }).catch((error: unknown) => toast.error(errorMessage(error, t)))}>
                        <LogIn aria-hidden />
                        {t('agentApps.app.reloginOther')}
                    </DropdownMenuItem>
                ) : (
                    <DropdownMenuItem onSelect={() => onBox('access')}>
                        <KeyRound aria-hidden />
                        {t(app.service === 'zapier' || app.service === 'notion' ? 'agentApps.app.fixKey' : 'agentApps.app.access')}
                    </DropdownMenuItem>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem className="igr:text-destructive" onSelect={() => onBox('disconnect')}>
                    <Unplug aria-hidden />
                    {t('agentApps.app.disconnect')}
                </DropdownMenuItem>
            </MoreMenu>
        </SheetHeader>
    );
}

/** «Revisar ahora»: contesta bien, o sigue con el mismo problema (lo dice su aviso). */
function useCheck(app: AgentAppDetail | undefined) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const check = useCheckApp(workspace.id, app?.id ?? '');
    const run = () =>
        check.mutate(undefined, {
            onSuccess: (r) => (r.ok ? toast.success(t('agentApps.app.checkedOk', { name: r.app.name })) : toast.error(r.app.problem_text ?? t('agentApps.app.checkedBad', { name: r.app.name }))),
            onError: (error) => toast.error(errorMessage(error, t)),
        });
    return { run, busy: check.isPending };
}

/** Qué le pasa a una que no funciona y el botón que lo arregla. Es el único bloque de color de la hoja. */
function Trouble({ app, notice, onNoticeRead, onAccess }: { app: AgentAppDetail; notice: string | null; onNoticeRead: () => void; onAccess: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const check = useCheck(app);
    const login = useAppLogin(workspace.id);
    if (app.status === 'on') {
        return notice === null ? null : (
            <Callout tone="neutral" onDismiss={onNoticeRead}>
                {notice}
            </Callout>
        );
    }
    const fix = fixOf(app);
    return (
        <Callout
            tone="warning"
            title={notice ?? app.problem_text ?? t(`agentApps.row.${app.status}`)}
            action={
                fix === 'login' ? (
                    <Button type="button" size="sm" loading={login.busy} onClick={() => void login.go({ id: app.id }).catch((error: unknown) => toast.error(errorMessage(error, t)))}>
                        {t('agentApps.app.relogin')}
                    </Button>
                ) : fix === 'check' ? (
                    <Button type="button" size="sm" loading={check.busy} onClick={check.run}>
                        {t('agentApps.app.check')}
                    </Button>
                ) : (
                    <Button type="button" size="sm" onClick={onAccess}>
                        {t(fix === 'key' ? 'agentApps.app.fixKey' : 'agentApps.app.fixLink')}
                    </Button>
                )
            }
        >
            {t(app.status === 'login' ? 'agentApps.app.loginAfter' : 'agentApps.app.downAfter')}
        </Callout>
    );
}

function Nothing({ app }: { app: AgentAppDetail }) {
    const { t } = useTranslation();
    const check = useCheck(app);
    return (
        <EmptyState
            size="compact"
            title={t('agentApps.app.nothing', { name: app.name })}
            description={t('agentApps.app.nothingHelp')}
            action={
                <Button type="button" size="sm" loading={check.busy} onClick={check.run}>
                    <RefreshCw aria-hidden />
                    {t('agentApps.app.check')}
                </Button>
            }
        />
    );
}
