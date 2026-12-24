import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { InlineFold } from '@/components/ui/fold';
import { ErrorState } from '@/components/ui/misc';
import { SIDE_LINK } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useFlowAlready } from './api';

/** Los que además se ven juntos en la bandeja, con su filtro puesto. */
const IN_INBOX: Record<string, string> = { chat_unanswered: 'bandeja?vista=por-atender', chat_pending: 'bandeja?vista=todos&estado=en-espera' };

/**
 * Quiénes ya están así (0.93.0, docs/diseno/reglas-y-ritmo.md §2): «43 ya están así» no deja decidir si no se ven. Cada uno dice desde cuándo y
 * qué es, y se abre en otra pestaña: la persona vuelve y sigue donde iba. Se piden al abrirlo.
 */
export function AlreadyList({ flowId, count }: { flowId: string; count: number }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <InlineFold label={t('flowsWaiting.already.see', { count })} onOpen={() => setOpen(true)}>
            {open ? <Rows flowId={flowId} /> : null}
        </InlineFold>
    );
}

function Rows({ flowId }: { flowId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [page, setPage] = useState(1);
    const list = useFlowAlready(workspace.id, flowId, page, true);
    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending) return <Skeleton className="igr:mt-2 igr:h-24 igr:rounded-lg" />;
    const { data: rows, meta } = list.data;
    if (rows.length === 0) return <p className="igr:mt-2 igr:text-muted-foreground">{t('flowsWaiting.already.none')}</p>;
    const inbox = meta.moment === null ? undefined : IN_INBOX[meta.moment];

    return (
        <div className="igr:mt-1.5 igr:space-y-2">
            <ul className="igr:max-h-56 igr:divide-y igr:overflow-y-auto igr:rounded-lg igr:border igr:px-3">
                {rows.map((row) => {
                    const name = row.contact?.name ?? t('flowsWaiting.already.noContact');
                    const about = [row.what, row.amount === null ? null : formatMoney(row.amount, row.currency ?? workspace.currency, workspace.locale)].filter((v) => v !== null).join(' · ');
                    return (
                        <li key={row.id} className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:py-2">
                            <span className="igr:min-w-0">
                                {row.path === null ? (
                                    <span className="igr:block igr:truncate igr:font-medium">{name}</span>
                                ) : (
                                    <Link to={`/w/${workspace.id}/${row.path}`} target="_blank" className="igr:block igr:truncate igr:font-medium igr:hover:underline">
                                        {name}
                                    </Link>
                                )}
                                {about === '' ? null : <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{about}</span>}
                            </span>
                            <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{formatRelative(row.since, workspace.locale)}</span>
                        </li>
                    );
                })}
            </ul>
            {meta.last_page > 1 ? (
                <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-caption igr:text-muted-foreground">
                    <span className="igr:mr-auto igr:tabular-nums">{t('flows.runs.page', { page: meta.page, pages: meta.last_page })}</span>
                    <Button type="button" variant="outline" size="sm" disabled={meta.page <= 1} onClick={() => setPage(meta.page - 1)}>
                        {t('common.previous')}
                    </Button>
                    <Button type="button" variant="outline" size="sm" disabled={meta.page >= meta.last_page} onClick={() => setPage(meta.page + 1)}>
                        {t('common.next')}
                    </Button>
                </div>
            ) : null}
            {inbox ? (
                <Link to={`/w/${workspace.id}/${inbox}`} target="_blank" className={SIDE_LINK}>
                    {t('flowsWaiting.already.inbox')}
                </Link>
            ) : null}
        </div>
    );
}
