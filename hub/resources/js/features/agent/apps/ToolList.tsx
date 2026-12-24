import { Search } from 'lucide-react';
import { type ReactNode, useLayoutEffect, useMemo, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { BoxFold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { Marked } from '../ChangeRow';
import { ActionPermission } from '../permissions/ActionPermission';
import { wordDiff } from '../wordDiff';
import { type AgentAppDetail, againPayload, type AppTool, currentTool, type ToolChangeRow, toolGroups, type ToolPayload, TOOLS_SHOWN } from './apps';

/*
 * Lo que sabe hacer una app (0.90.0, docs/diseno/conexiones-abiertas.md §4), en el orden en que importa: lo que cambió y hay que revisar, lo prendido,
 * lo apagado y, plegado, lo que el agente no puede usar. Una app puede traer cientos: se ven de a poco y se buscan.
 */

/** Con pocas no hace falta buscar. */
const SEARCH_FROM = 9;
const MORE = 40;

export interface ListState {
    query: string;
    shown: number;
}

export const FIRST_LIST: ListState = { query: '', shown: TOOLS_SHOWN };

export function ToolList({ app, state, onState, last, full, busy, onEdit, onAgain, onOff, onRemove }: {
    app: AgentAppDetail;
    state: ListState;
    onState: (state: ListState) => void;
    /** De la que se vuelve: la lista queda en ella, donde haya quedado, y el teclado sigue desde ahí. */
    last: string | null;
    /** Ya no caben más prendidas entre todas las apps. */
    full: boolean;
    /** La que se está guardando. */
    busy: string | null;
    onEdit: (tool: AppTool) => void;
    onAgain: (tool: AppTool, payload: ToolPayload) => void;
    onOff: (tool: AppTool) => void;
    onRemove: (tool: AppTool) => void;
}) {
    const { t } = useTranslation();
    const root = useRef<HTMLDivElement>(null);
    useLayoutEffect(() => {
        const button = last === null ? null : root.current?.querySelector<HTMLElement>(`[data-tool="${CSS.escape(last)}"]`);
        if (!button) return;
        (button as Partial<HTMLElement>).scrollIntoView?.({ block: 'center' });
        button.focus({ preventScroll: true });
    }, [last]);
    const groups = useMemo(() => toolGroups(app.tools, state.query), [app.tools, state.query]);
    const none = Object.values(groups).every((g: AppTool[]) => g.length === 0);
    const left = groups.off.length - state.shown;
    return (
        <div ref={root} className="igr:space-y-6">
            {app.tools.length >= SEARCH_FROM ? (
                <div className="igr:relative">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input type="search" className="igr:pl-9" value={state.query} onChange={(e) => onState({ ...state, query: e.target.value })} aria-label={t('agentApps.app.search', { name: app.name })} placeholder={t('agentApps.app.search', { name: app.name })} />
                </div>
            ) : null}
            {none && state.query.trim() !== '' ? <p className="igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('agentApps.app.noResults', { q: state.query.trim() })}</p> : null}

            {groups.review.length > 0 ? (
                <Group title={t('agentApps.groups.review', { count: groups.review.length })} help={t('agentApps.groups.reviewHelp')} dot>
                    {groups.review.map((tool) => (
                        <ReviewRow key={tool.name} app={app} tool={tool} full={full} busy={busy === tool.name} onEdit={() => onEdit(tool)} onAgain={(p) => onAgain(tool, p)} onOff={() => onOff(tool)} onRemove={() => onRemove(tool)} />
                    ))}
                </Group>
            ) : null}

            {groups.on.length > 0 ? (
                <Group title={t('agentApps.groups.on')}>
                    {groups.on.map((tool) => (
                        <OnRow key={tool.name} tool={tool} appOn={app.status === 'on'} onEdit={() => onEdit(tool)} />
                    ))}
                </Group>
            ) : null}

            {groups.off.length > 0 ? (
                <Group title={t(groups.on.length === 0 && groups.review.length === 0 && state.query.trim() === '' ? 'agentApps.groups.allOff' : 'agentApps.groups.off')} help={t('agentApps.groups.offHelp', { name: app.name })}>
                    {groups.off.slice(0, state.shown).map((tool) => (
                        <OffRow key={tool.name} tool={tool} full={full} onEdit={() => onEdit(tool)} />
                    ))}
                </Group>
            ) : null}
            {left > 0 ? (
                <div className="igr:-mt-3 igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-3 igr:text-support igr:text-muted-foreground">
                    {t('agentApps.app.leftOver', { count: left })}
                    <Button type="button" size="sm" variant="outline" onClick={() => onState({ ...state, shown: state.shown + MORE })}>
                        {t('agentApps.app.showMore')}
                    </Button>
                </div>
            ) : null}
            {!app.tools_complete ? <p className="igr:text-caption igr:text-muted-foreground">{t('agentApps.app.partial', { name: app.name, count: app.tools_count })}</p> : null}

            {groups.unusable.length > 0 ? (
                <BoxFold key={state.query === '' ? 'all' : 'found'} defaultOpen={state.query.trim() !== ''} label={t('agentApps.groups.unusable', { count: groups.unusable.length })} bodyClassName="igr:p-0">
                    <ul className="igr:divide-y">
                        {groups.unusable.map((tool) => (
                            <li key={tool.name} className="igr:p-3 igr:text-support">
                                <p className="igr:font-medium igr:break-words">{tool.title}</p>
                                <p className="igr:text-muted-foreground">{tool.why_text ?? t('agentApps.tool.gone', { name: app.name })}</p>
                            </li>
                        ))}
                    </ul>
                </BoxFold>
            ) : null}
        </div>
    );
}

function Group({ title, help, dot = false, children }: { title: string; help?: string; dot?: boolean; children: ReactNode }) {
    return (
        <section className="igr:space-y-2.5">
            <div>
                <h3 className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                    {dot ? <StatusDot tone="warning" /> : null}
                    {title}
                </h3>
                {help ? <p className="igr:text-support igr:text-muted-foreground">{help}</p> : null}
            </div>
            <ul className="igr:divide-y igr:rounded-xl igr:border igr:bg-card">{children}</ul>
        </section>
    );
}

const ROW = 'igr:flex igr:items-start igr:gap-3 igr:p-3.5';

function OnRow({ tool, appOn, onEdit }: { tool: AppTool; appOn: boolean; onEdit: () => void }) {
    const { t } = useTranslation();
    const action = tool.action;
    if (action === null) return null;
    return (
        <li className="igr:space-y-3 igr:p-3.5">
            <div className="igr:flex igr:items-start igr:gap-3">
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-body igr:font-medium igr:break-words">{action.name}</p>
                    <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">
                        <span className="igr:font-medium igr:text-foreground">{t('agent.actions.whenShort')}</span> {action.when}
                    </p>
                    <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{[t(`agentApps.tool.${action.kind}`), t('agentApps.tool.uses', { count: action.uses_30d })].join(' · ')}</p>
                    {/* Con la app caída ya lo dice su aviso, arriba. */}
                    {action.down !== null && appOn ? (
                        <p className="igr:mt-1.5 igr:flex igr:gap-2 igr:text-support">
                            <span className="igr:mt-1.5">
                                <StatusDot tone="warning" />
                            </span>
                            <span className="igr:min-w-0">{action.down.check}</span>
                        </p>
                    ) : null}
                </div>
                <Button type="button" size="sm" variant="outline" data-tool={tool.name} onClick={onEdit} aria-label={t('agentApps.tool.editNamed', { name: action.name })}>
                    {t('agentApps.tool.edit')}
                </Button>
            </div>
            <ActionPermission a={{ id: action.id, name: action.name, kind: action.kind, mode: action.permission }} canManage />
        </li>
    );
}

function OffRow({ tool, full, onEdit }: { tool: AppTool; full: boolean; onEdit: () => void }) {
    const { t } = useTranslation();
    // La que alguien prendió antes conserva el nombre que le puso.
    const name = tool.action?.name ?? tool.title;
    return (
        <li className={ROW}>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <span className="igr:min-w-0 igr:text-body igr:font-medium igr:break-words">{name}</span>
                    {tool.reads !== null ? <Badge variant="outline">{t(tool.reads ? 'agentApps.tool.read' : 'agentApps.tool.write')}</Badge> : null}
                </p>
                {tool.about !== null ? <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-support igr:break-words igr:text-muted-foreground">«{tool.about}»</p> : null}
            </div>
            <Button type="button" size="sm" variant="soft" data-tool={tool.name} disabled={full} onClick={onEdit} aria-label={t('agentApps.tool.turnOnNamed', { name })}>
                {t('agentApps.tool.turnOn')}
            </Button>
        </li>
    );
}

/** Una que la app cambió: qué era, qué es y qué hacer con ella. */
function ReviewRow({ app, tool, full, busy, onEdit, onAgain, onOff, onRemove }: {
    app: AgentAppDetail;
    tool: AppTool;
    full: boolean;
    busy: boolean;
    onEdit: () => void;
    onAgain: (payload: ToolPayload) => void;
    onOff: () => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const action = tool.action;
    if (action === null || action.change === null) return null;
    const now = currentTool(tool, app.tools);
    const again = againPayload(tool, app.tools);
    const name = action.name;
    return (
        <li className="igr:space-y-3 igr:p-3.5">
            <div>
                <p className="igr:text-body igr:font-medium igr:break-words">{name}</p>
                {now !== null && now.name !== tool.name ? <p className="igr:text-support igr:text-muted-foreground">{t('agentApps.change.nowCalled', { name: now.title, app: app.name })}</p> : null}
                {now === null && !tool.gone && tool.why_text !== null ? <p className="igr:text-support igr:text-muted-foreground">{tool.why_text}</p> : null}
            </div>
            <ul className="igr:space-y-2">
                {action.change.rows.map((row, i) => (
                    <li key={i}>
                        <BeforeAfter row={row} />
                    </li>
                ))}
            </ul>
            {now !== null && again === null ? <p className="igr:text-support igr:text-muted-foreground">{t('agentApps.change.lookFirst')}</p> : null}
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {again !== null ? (
                    <Button type="button" size="sm" loading={busy} disabled={full} onClick={() => onAgain(again)} aria-label={t('agentApps.change.againNamed', { name })}>
                        {t('agentApps.change.again')}
                    </Button>
                ) : null}
                {now !== null ? (
                    <Button type="button" size="sm" variant={again === null ? 'default' : 'outline'} disabled={full} data-tool={now.name} onClick={onEdit} aria-label={t('agentApps.change.reviewNamed', { name })}>
                        {t('agentApps.change.review')}
                    </Button>
                ) : null}
                {tool.gone && now === null ? (
                    <Button type="button" size="sm" variant="outline" loading={busy} onClick={onRemove} aria-label={t('agentApps.tool.removeNamed', { name })}>
                        {t('agentApps.tool.remove')}
                    </Button>
                ) : (
                    <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={onOff} aria-label={t('agentApps.change.leaveOffNamed', { name })}>
                        {t('agentApps.change.leaveOff')}
                    </Button>
                )}
            </div>
        </li>
    );
}

const SIDE = 'igr:flex igr:gap-2 igr:px-3 igr:py-1.5 igr:text-support';

function BeforeAfter({ row }: { row: ToolChangeRow }) {
    const { t } = useTranslation();
    const diff = useMemo(() => (row.before !== null && row.after !== null ? wordDiff(row.before, row.after) : null), [row.before, row.after]);
    return (
        <div>
            <p className="igr:mb-1 igr:text-support igr:font-medium">{row.title}</p>
            <div className="igr:overflow-hidden igr:rounded-lg">
                {row.before !== null ? (
                    <p className={cn(SIDE, 'igr:bg-destructive-soft igr:text-muted-foreground')}>
                        <span className="igr:font-mono igr:text-destructive" aria-hidden>
                            −
                        </span>
                        <span className="igr:sr-only">{t('agentApps.change.before')}</span>
                        <span className="igr:min-w-0 igr:break-words">{diff ? <Marked parts={diff.before} className="igr:bg-destructive/15" /> : row.before}</span>
                    </p>
                ) : null}
                {row.after !== null ? (
                    <p className={cn(SIDE, 'igr:bg-success-soft')}>
                        <span className="igr:font-mono igr:text-success" aria-hidden>
                            +
                        </span>
                        <span className="igr:sr-only">{t('agentApps.change.after')}</span>
                        <span className="igr:min-w-0 igr:break-words">{diff ? <Marked parts={diff.after} className="igr:bg-success/20 igr:font-medium" /> : row.after}</span>
                    </p>
                ) : null}
            </div>
        </div>
    );
}
