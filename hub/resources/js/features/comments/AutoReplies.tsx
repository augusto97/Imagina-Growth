import { ArrowRight, CircleAlert, Lock, Settings2, Zap } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import type { ChannelAccount } from '@/features/channels/api';
import { useCommentReplies } from '@/features/channels/commentReplies';
import type { CommentAccount } from './api';
import { META_NETWORKS, postExcerpt, replyAccount, visibleRules } from './logic';
import { NetworkIcon } from './NetworkIcon';

// El mismo diálogo de Conexiones: se carga solo al editar.
const CommentRepliesDialog = lazy(() => import('@/features/channels/dialogs/CommentRepliesDialog'));

/**
 * «Respuestas automáticas» al lado de los comentarios (0.61.0): por cada cuenta, si están encendidas, sus palabras clave
 * con el mensaje privado que mandan, cuántos mensajes salieron y respondieron en los últimos días y «Editar» con el
 * diálogo de Conexiones. Solo para quien puede cambiar las conexiones (el hub pide `manageWorkspace`). Son de Meta: una
 * página de LinkedIn no tiene mensaje privado, así que sin cuentas de Facebook o Instagram no se muestra (0.66.0).
 */
export function AutoReplies({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const canManage = useCan('manageWorkspace');
    const [editing, setEditing] = useState<CommentAccount | null>(null);
    const active = accounts.filter((a) => a.active && META_NETWORKS.includes(a.network));
    if (active.length === 0) return null;

    return (
        <section aria-labelledby="comments-auto" className="igr:space-y-3">
            <div>
                <h2 id="comments-auto" className="igr:flex igr:items-center igr:gap-1.5 igr:text-section igr:font-semibold">
                    <Zap className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('comments.auto.title')}
                </h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('comments.auto.description')}</p>
            </div>
            {!canManage ? (
                <p className="igr:rounded-xl igr:bg-muted/60 igr:p-3.5 igr:text-support igr:text-muted-foreground">{t('comments.auto.askAdmin')}</p>
            ) : (
                active.map((a) => <AccountRules key={a.id} account={a} onEdit={() => setEditing(a)} />)
            )}
            {editing ? (
                <Suspense fallback={null}>
                    <CommentRepliesDialog account={replyAccount(editing) as ChannelAccount} onClose={() => setEditing(null)} />
                </Suspense>
            ) : null}
        </section>
    );
}

function AccountRules({ account, onEdit }: { account: CommentAccount; onEdit: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCommentReplies(workspace.id, account.id);
    const data = query.data?.data;
    const { shown, more } = visibleRules(data?.rules);

    return (
        <Card className="igr:space-y-3 igr:p-4" data-testid="auto-replies">
            <div className="igr:flex igr:items-center igr:gap-2">
                <NetworkIcon network={account.network} />
                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:font-medium">{account.name}</span>
                {data ? <Badge variant={data.enabled ? 'success' : 'secondary'}>{t(data.enabled ? 'comments.auto.on' : 'comments.auto.off')}</Badge> : null}
            </div>
            {query.isPending ? (
                <Skeleton className="igr:h-16 igr:rounded-lg" />
            ) : !data ? (
                <p className="igr:text-caption igr:text-muted-foreground">{t('comments.auto.loadFailed')}</p>
            ) : shown.length === 0 ? (
                <p className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-caption igr:text-muted-foreground">{t('comments.auto.none')}</p>
            ) : (
                <ul className="igr:space-y-2">
                    {shown.map((rule, i) => (
                        <li key={i} className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1">
                                {rule.keywords.slice(0, 4).map((k) => (
                                    <span key={k} className="igr:rounded-full igr:border igr:bg-card igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium">
                                        {k}
                                    </span>
                                ))}
                                {rule.keywords.length > 4 ? <span className="igr:text-caption igr:text-muted-foreground">+{rule.keywords.length - 4}</span> : null}
                                <ArrowRight className="igr:size-3.5 igr:text-muted-foreground" aria-label={t('comments.auto.sends')} />
                                <Lock className="igr:size-3 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:text-caption igr:text-muted-foreground">{t('comments.auto.private')}</span>
                            </div>
                            <p className="igr:rounded-lg igr:rounded-tl-sm igr:bg-card igr:px-2.5 igr:py-1.5 igr:text-caption igr:leading-snug igr:shadow-xs">{postExcerpt(rule.message, 120)}</p>
                        </li>
                    ))}
                    {more > 0 ? <li className="igr:text-caption igr:text-muted-foreground">{t('comments.auto.more', { count: more })}</li> : null}
                </ul>
            )}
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
            <Button size="sm" variant="soft" onClick={onEdit}>
                <Settings2 />
                {t('comments.auto.edit')}
            </Button>
        </Card>
    );
}
