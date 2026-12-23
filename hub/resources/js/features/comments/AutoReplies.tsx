import { CircleAlert } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import type { ChannelAccount } from '@/features/channels/api';
import { useCommentReplies } from '@/features/channels/commentReplies';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import type { CommentAccount } from './api';
import { META_NETWORKS, postExcerpt, replyAccount, visibleRules } from './logic';
import { NetworkIcon } from './NetworkIcon';

// El mismo diálogo de Conexiones: se carga solo al editar.
const CommentRepliesDialog = lazy(() => import('@/features/channels/dialogs/CommentRepliesDialog'));

/**
 * «Respuestas automáticas» al lado de los comentarios (0.61.0): una fila por cuenta con sus palabras clave y el mensaje
 * privado que mandan, cuántos salieron y respondieron en los últimos días y «Editar» con el diálogo de Conexiones. Solo para
 * quien puede cambiar las conexiones (el hub pide `manageWorkspace`). Son de Meta: una página de LinkedIn no tiene mensaje
 * privado, así que sin cuentas de Facebook o Instagram no se muestra (0.66.0).
 */
export function AutoReplies({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const canManage = useCan('manageWorkspace');
    const [editing, setEditing] = useState<CommentAccount | null>(null);
    const active = accounts.filter((a) => a.active && META_NETWORKS.includes(a.network));
    if (active.length === 0) return null;

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('comments.auto.title')} description={t(canManage ? 'comments.auto.description' : 'comments.auto.askAdmin')} />
            {canManage ? (
                <ul className={CARD_ROWS}>
                    {active.map((a) => (
                        <AccountRules key={a.id} account={a} onEdit={() => setEditing(a)} />
                    ))}
                </ul>
            ) : null}
            {editing ? (
                <Suspense fallback={null}>
                    <CommentRepliesDialog account={replyAccount(editing) as ChannelAccount} onClose={() => setEditing(null)} />
                </Suspense>
            ) : null}
        </Card>
    );
}

function AccountRules({ account, onEdit }: { account: CommentAccount; onEdit: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCommentReplies(workspace.id, account.id);
    const data = query.data?.data;
    const { shown, more } = visibleRules(data?.rules);

    return (
        <li className="igr:space-y-2.5 igr:px-4 igr:py-3 igr:sm:px-5" data-testid="auto-replies">
            <div className="igr:flex igr:items-center igr:gap-2">
                <NetworkIcon network={account.network} />
                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{account.name}</span>
                {query.isPending ? <Skeleton className="igr:h-4 igr:w-14" /> : null}
                {data?.enabled ? <Badge variant="success">{t('comments.auto.on')}</Badge> : null}
                {data && !data.enabled ? <span className="igr:text-caption igr:text-muted-foreground">{t('comments.auto.off')}</span> : null}
                <Button size="sm" variant="ghost" className="igr:-mr-2 igr:text-primary" onClick={onEdit} aria-label={t('comments.auto.editOf', { name: account.name })}>
                    {t('comments.auto.edit')}
                </Button>
            </div>
            {!query.isPending && !data ? <p className="igr:text-caption igr:text-muted-foreground">{t('comments.auto.loadFailed')}</p> : null}
            {shown.length > 0 ? (
                <ul className="igr:space-y-2.5">
                    {shown.map((rule, i) => (
                        <li key={i} className="igr:space-y-1">
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1">
                                {rule.keywords.slice(0, 4).map((k) => (
                                    <span key={k} className="igr:rounded-full igr:bg-secondary igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium">
                                        {k}
                                    </span>
                                ))}
                                {rule.keywords.length > 4 ? <span className="igr:text-caption igr:text-muted-foreground">+{rule.keywords.length - 4}</span> : null}
                            </div>
                            <p className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{postExcerpt(rule.message, 120)}</p>
                        </li>
                    ))}
                    {more > 0 ? <li className="igr:text-caption igr:text-muted-foreground">{t('comments.auto.more', { count: more })}</li> : null}
                </ul>
            ) : null}
            {data && data.stats.sent > 0 ? (
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {t('comments.auto.stats', { count: data.stats.sent, n: formatNumber(data.stats.sent, workspace.locale), days: data.stats.days, replied: formatNumber(data.stats.replied, workspace.locale) })}
                </p>
            ) : null}
            {data?.last_error ? (
                <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-destructive">
                    <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                    {data.last_error.message}
                </p>
            ) : null}
        </li>
    );
}
