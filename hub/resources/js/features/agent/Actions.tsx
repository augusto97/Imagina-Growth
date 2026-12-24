import { Check, History, PencilLine, Plug, Plus, ShieldCheck, Workflow, X } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { ActionStatusBadge, DownCallout } from './ActionDown';
import { type AgentAction, actionName, errorKey, isActionTool, lastTest, sandboxActionCalls, toolOptions } from './actions';
import { useAgentActions } from './actionsApi';
import { useAppOfAction } from './apps/address';
import { useAgentApps } from './apps/appsApi';
import { AppsSection, ConnectAppButton } from './apps/AppsSection';
import type { OpenAt } from './gallery/ActionStudio';
import { ActionSource, ActionTrouble, FixButton, ReadNow } from './gallery/CardParts';
import { PendingAction } from './gallery/PendingAction';
import { ActionPermission } from './permissions/ActionPermission';
import { StudioCard } from './Studio';
import type { AgentSettings, SandboxResult } from './types';

/*
 * «Cómo atiende» → «Acciones» (0.22.0, docs/diseno/acciones-revisor.md §2): las llamadas a los sistemas del dueño que el
 * agente puede usar en el chat. Aquí van la lista, la habilidad que las prende y apaga, y lo que se ve de ellas en el
 * resto del estudio (procedimientos y «Pruébalo»). Crear o cambiar una (`gallery/`, 0.90.0) y el historial cargan aparte.
 */

const ActionStudio = lazy(() => import('./gallery/ActionStudio').then((m) => ({ default: m.ActionStudio })));
const ActionHistory = lazy(() => import('./ActionHistory').then((m) => ({ default: m.ActionHistory })));

/** ¿La habilidad «Acciones» está prendida? (si el hub todavía no la manda, sí). */
export function actionsSkillOn(s: Pick<AgentSettings, 'skills'>): boolean {
    return s.skills.actions !== false;
}

export function ActionsPart({ s, set }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const list = useAgentActions(workspace.id);
    const [editing, setEditing] = useState<{ action: AgentAction | null; card?: string; at?: OpenAt } | null>(null);
    const [history, setHistory] = useState<AgentAction | null>(null);
    // `?accion=` abre esa acción (0.87.0: el aviso de que está fallando) y `?nueva=`, una nueva: la lista con `1` o, con su clave, una de ella
    // (0.90.0: la vuelta de conectar Google Sheets). Al cerrarla, la dirección queda limpia.
    const [params, setParams] = useSearchParams();
    const linked = params.get('accion');
    const fresh = params.get('nueva');
    const on = actionsSkillOn(s);
    // 0.90.0: lo que se prende de otra app es una acción más, pero se ve y se cambia en su app.
    const apps = useAgentApps(workspace.id);
    useAppOfAction(list.data?.actions);

    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending || apps.isPending) {
        return (
            <div className="igr:space-y-3">
                <Skeleton className="igr:h-24 igr:rounded-xl" />
                <Skeleton className="igr:h-20 igr:rounded-xl" />
            </div>
        );
    }
    const { actions: all, limits, variables } = list.data;
    const actions = all.filter((a) => a.type !== 'mcp');
    const fromApps = all.length > actions.length;
    const noApps = (apps.data?.apps.length ?? 0) === 0;
    const full = limits.used >= limits.max;
    const wanted = linked !== null ? actions.find((a) => a.id === linked) : undefined;
    const opened = editing ?? (wanted ? { action: wanted, at: wanted.down ? ('fix' as const) : undefined } : fresh !== null && canManage && !full ? { action: null, card: fresh === '1' ? undefined : fresh } : null);
    const close = (app?: string) => {
        setEditing(null);
        if (linked === null && fresh === null && app === undefined) return;
        const clean = new URLSearchParams(params);
        clean.delete('accion');
        clean.delete('nueva');
        if (app !== undefined) clean.set('app', app);
        setParams(clean, { replace: true });
    };
    const add = (
        <Button type="button" onClick={() => setEditing({ action: null })} disabled={!canManage || full}>
            <Plus aria-hidden />
            {t('agent.actions.new')}
        </Button>
    );

    return (
        <div className="igr:space-y-4">
            <StaleLine query={list} />
            <StudioCard title={t('agent.actions.title')} description={t('agent.actions.intro')}>
                <Switch
                    checked={on}
                    onCheckedChange={(v) => set({ skills: { ...s.skills, actions: v } })}
                    label={t('agent.actions.skill')}
                    description={t(on ? 'agent.actions.skillOn' : 'agent.actions.skillOff')}
                />
                {actions.length > 0 || !noApps ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {add}
                        {canManage ? <ConnectAppButton /> : null}
                        <span className="igr:ml-auto igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t(fromApps ? 'agentApps.limits' : 'agent.actions.limits', { used: limits.used, max: limits.max })}</span>
                    </div>
                ) : null}
                {full && canManage ? <p className="igr:text-caption igr:text-muted-foreground">{t(fromApps ? 'agentApps.limitsFull' : 'agent.actions.full', { max: limits.max })}</p> : null}
                {!canManage ? <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.onlyAdmins')}</p> : null}
            </StudioCard>
            {canManage && opened === null ? <PendingAction actions={actions} onResume={(action, card) => setEditing({ action, card })} /> : null}

            {actions.length === 0 && noApps ? (
                <EmptyState
                    icon={Plug}
                    title={t('agent.actions.emptyTitle')}
                    description={t('agent.actions.emptyBody')}
                    action={canManage ? add : undefined}
                    secondary={canManage ? <ConnectAppButton /> : undefined}
                    steps={[t('agent.actions.emptyExampleRead'), t('agent.actions.emptyExampleWrite'), t('agent.actions.emptySafe')]}
                />
            ) : null}
            {actions.length > 0 ? (
                <ul className="igr:grid igr:gap-3 igr:xl:grid-cols-2">
                    {actions.map((a) => (
                        <li key={a.id}>
                            <ActionCard a={a} on={on} canManage={canManage} onOpen={(at) => setEditing({ action: a, at })} onHistory={() => setHistory(a)} />
                        </li>
                    ))}
                </ul>
            ) : null}
            <AppsSection actionsOn={on} />
            <Suspense fallback={null}>
                {opened !== null ? (
                    <ActionStudio
                        // Una acción nueva vuelve a empezar; una guardada conserva el editor mientras está abierto.
                        key={opened.action?.id ?? 'new'}
                        action={opened.action}
                        card={opened.card ?? null}
                        at={opened.at}
                        variables={variables}
                        canManage={canManage}
                        onClose={() => close()}
                        onConnectApp={() => close('nueva')}
                    />
                ) : null}
                {history !== null ? <ActionHistory action={history} onClose={() => setHistory(null)} /> : null}
            </Suspense>
        </div>
    );
}

/** La última prueba en una línea: ✓ hace 2 días · 240 ms, o ✕ con el motivo en palabras. */
export function LastTestLine({ a, className }: { a: Pick<AgentAction, 'tested_at' | 'test_result' | 'tested_current'>; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = lastTest(a);
    if (test.state === 'never') return <span className={cn('igr:text-caption igr:text-muted-foreground', className)}>{t('agent.actions.test.never')}</span>;
    const when = formatRelative(test.at, workspace.locale);
    return (
        <span className={cn('igr:inline-flex igr:flex-wrap igr:items-center igr:gap-1 igr:text-caption', test.state === 'ok' ? 'igr:text-success' : 'igr:text-destructive', className)}>
            {test.state === 'ok' ? <Check className="igr:size-3.5" aria-hidden /> : <X className="igr:size-3.5" aria-hidden />}
            <span>
                {test.state === 'ok'
                    ? t('agent.actions.test.okLine', { when, ms: formatNumber(test.ms ?? 0, workspace.locale) })
                    : t('agent.actions.test.failedLine', { when, reason: t(`agent.actions.errors.${test.error}`) })}
            </span>
            {!test.current ? <span className="igr:text-muted-foreground">{t('agent.actions.test.outdated')}</span> : null}
        </span>
    );
}

function ActionCard({ a, on, canManage, onOpen, onHistory }: { a: AgentAction; on: boolean; canManage: boolean; onOpen: (at?: OpenAt) => void; onHistory: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <article className="igr:flex igr:h-full igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
            <button type="button" onClick={() => onOpen()} className="igr:min-w-0 igr:rounded-md igr:text-left igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    <span className="igr:text-body igr:font-semibold igr:break-words">{a.name}</span>
                    <Badge variant={a.kind === 'write' ? 'warning' : 'info'}>{t(`agent.actions.kinds.${a.kind}`)}</Badge>
                    <ActionStatusBadge a={a} />
                </span>
                <span className="igr:mt-1 igr:line-clamp-2 igr:block igr:text-support igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{t('agent.actions.whenShort')}</span> {a.when}
                </span>
            </button>
            <ActionSource a={a} />
            {a.down ? <DownCallout down={a.down} /> : null}
            <ActionTrouble a={a} />
            <ActionPermission a={a} canManage={canManage} note={on ? undefined : t('actionPermission.skillOff')} onNeedsTest={() => onOpen('test')} />
            <dl className="igr:mt-auto igr:grid igr:grid-cols-1 igr:gap-2 igr:rounded-lg igr:bg-muted/40 igr:p-2.5 igr:text-caption igr:sm:grid-cols-2">
                <div className="igr:min-w-0">
                    <dt className="igr:text-muted-foreground">{t('agent.actions.lastTest')}</dt>
                    <dd className="igr:mt-0.5">
                        <LastTestLine a={a} />
                    </dd>
                </div>
                <div className="igr:min-w-0">
                    <dt className="igr:text-muted-foreground">{t('agent.actions.uses30')}</dt>
                    <dd className="igr:mt-0.5 igr:font-semibold igr:tabular-nums">{formatNumber(a.uses_30d, workspace.locale)}</dd>
                </div>
            </dl>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {canManage ? <FixButton a={a} onOpen={onOpen} /> : null}
                <Button type="button" size="sm" variant="outline" onClick={() => onOpen()}>
                    <PencilLine aria-hidden />
                    {t(canManage ? 'agent.actions.edit' : 'agent.actions.view')}
                </Button>
                {canManage ? <ReadNow a={a} /> : null}
                <Button type="button" size="sm" variant="ghost" onClick={onHistory}>
                    <History aria-hidden />
                    {t('agent.actions.history.open')}
                </Button>
            </div>
        </article>
    );
}

/* ---- Las acciones en el resto del estudio ---- */

/**
 * Las herramientas de un procedimiento con las acciones activas (`action_<clave>`) y su nombre en palabras: las de
 * siempre con su texto y las acciones con el nombre que les puso el dueño.
 */
export function useActionTools(base: readonly string[]): { options: string[]; label: (tool: string) => string } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useAgentActions(workspace.id).data?.actions ?? [];
    return {
        options: toolOptions(base, actions),
        label: (tool) => (isActionTool(tool) ? (actionName(tool, actions) ?? tool) : t(`agent.tools.${tool}`, { defaultValue: tool })),
    };
}

/**
 * Lo que hicieron las acciones en una respuesta de «Pruébalo»: «Consultó *Consultar mi envío*», «Pediría confirmar: …
 * (en la prueba no se ejecuta)», y si la respuesta esperaría la aprobación de una persona (`validation.review`).
 */
export function SandboxActionNotes({ last }: { last: Pick<SandboxResult, 'tool_calls' | 'validation'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useAgentActions(workspace.id).data?.actions ?? [];
    const calls = sandboxActionCalls(last.tool_calls, actions);
    const review = last.validation?.review ?? null;
    if (calls.length === 0 && review === null) return null;
    return (
        <div className="igr:mt-2 igr:space-y-1.5">
            {calls.length > 0 ? (
                <ul className="igr:flex igr:flex-wrap igr:gap-1.5" aria-label={t('agent.actions.sandbox.label')}>
                    {calls.map((c, i) => (
                        <li
                            key={`${c.tool}-${String(i)}`}
                            className={cn(
                                'igr:inline-flex igr:max-w-full igr:items-start igr:gap-1 igr:rounded-lg igr:border igr:px-2 igr:py-1 igr:text-caption',
                                c.kind === 'confirm' ? 'igr:border-warning-line igr:bg-warning-soft' : c.ok ? 'igr:bg-card' : 'igr:border-destructive-line igr:bg-destructive-soft',
                            )}
                        >
                            {c.kind === 'confirm' ? <ShieldCheck className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : <Workflow className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />}
                            <span className="igr:min-w-0 igr:break-words">
                                {c.kind === 'confirm' || c.kind === 'simulated'
                                    ? t(`agent.actions.sandbox.${c.kind}`, { name: c.name, summary: c.summary ?? '' })
                                    : c.kind === 'rejected'
                                      ? t('agent.actions.sandbox.rejected', { name: c.name, note: c.note ?? '' })
                                      : c.ok
                                        ? t('agent.actions.sandbox.read', { name: c.name })
                                        : t('agent.actions.sandbox.failed', { name: c.name, reason: t(`agent.actions.errors.${errorKey(c.error)}`) })}
                            </span>
                        </li>
                    ))}
                </ul>
            ) : null}
            {review !== null ? (
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-warning">
                    <ShieldCheck className="igr:size-3.5" aria-hidden />
                    {t('agent.reviewer.sandbox', { topic: review.title ?? t(`agent.reviewer.topics.${review.topic}.title`, { defaultValue: review.topic }) })}
                </p>
            ) : null}
        </div>
    );
}
