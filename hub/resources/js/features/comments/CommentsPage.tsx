import { Bot, Check, ExternalLink, Eye, EyeOff, Lock, MessageCircle, Pencil, RotateCcw, Send, Sparkles, Undo2, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { IconTile } from '@/components/ui/icon-tile';
import { Select, Textarea } from '@/components/ui/input';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader, StaleNotice } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { errorMessage } from '@/features/contacts/errors';
import { ChannelIcon } from '@/features/inbox/ChannelIcon';
import { toast } from '@/stores/toast';
import { type AiProposal, aiBadge, aiProposal, useDismissAi } from './ai';
import { AiCards } from './AiCards';
import { AutoReplies } from './AutoReplies';
import { type CommentAccount, type SocialComment, useCommentAction, useCommentDraft, useComments, useSubscribeComments } from './api';
import {
    type CommentFilters,
    failingAccounts,
    initialOf,
    openTotal,
    parseAccount,
    parseNetwork,
    parseStatus,
    pendingAccounts,
    postExcerpt,
    PRIVATE_MAX,
    privateDaysLeft,
    privateState,
    REPLY_MAX,
    statusFilters,
    textProblem,
    visibleNetworks,
} from './logic';
import { NetworkIcon } from './NetworkIcon';

/**
 * «Comentarios» (0.53.0, modulos.md M11): `comentarios?estado=&red=&cuenta=`. Los comentarios de las publicaciones de
 * Instagram y Facebook (`GET inbox/comments`): contestar en público, ocultar, marcar listo y escribirle por privado a quien
 * comentó (Meta deja un solo mensaje y hasta 7 días después), con un borrador de la IA si se quiere.
 *
 * Desde la 0.61.0: a la derecha, las respuestas automáticas por palabra clave de cada cuenta (`AutoReplies`); sin cuentas,
 * un ejemplo de cómo funciona en lugar de los filtros vacíos; cada comentario con el avatar de quien comentó.
 *
 * Desde la 0.65.0: la IA en los comentarios (`AiCards` a la derecha), el filtro «Para revisar» (lo que la IA dejó para
 * aprobar o le pasó al equipo) y, en cada comentario, lo que propone con «Enviar», «Editar» y «Descartar».
 *
 * Desde la 0.66.0: la página de LinkedIn. LinkedIn no deja escribir por privado ni ocultar comentarios ajenos, así que sus
 * tarjetas solo ofrecen responder en público y marcar listo; el filtro de redes muestra solo las conectadas.
 */
export function CommentsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('useInbox');
    const filters: CommentFilters = { status: parseStatus(params.get('estado')), network: parseNetwork(params.get('red')), account: parseAccount(params.get('cuenta')) };
    const list = useComments(workspace.id, filters, allowed);
    const set = (next: Partial<CommentFilters>) => {
        const merged = { ...filters, ...next };
        const q = new URLSearchParams(params);
        if (merged.status !== 'open') q.set('estado', merged.status);
        else q.delete('estado');
        if (merged.network) q.set('red', merged.network);
        else q.delete('red');
        if (merged.account) q.set('cuenta', merged.account);
        else q.delete('cuenta');
        setParams(q, { replace: true });
    };

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('comments.title')} description={t('comments.description')} />
                <LockedState title={t('comments.forbiddenTitle')} description={t('comments.forbidden')} />
            </div>
        );
    }
    const first = list.data?.pages[0];
    const meta = first?.meta;
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    const accounts = meta?.accounts ?? [];
    const networks = visibleNetworks(accounts, filters.network);

    const filtersBar =
        accounts.length > 0 && (networks.length > 1 || accounts.length > 1) ? (
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                {networks.length > 1 ? (
                    <ChipGroup label={t('comments.networkLabel')} scroll>
                        <Chip pressed={filters.network === null} onClick={() => set({ network: null })}>
                            {t('comments.allNetworks')}
                        </Chip>
                        {networks.map((n) => (
                            <Chip key={n} pressed={filters.network === n} count={meta?.open[n] ?? undefined} onClick={() => set({ network: n })}>
                                <NetworkIcon network={n} />
                                {t(`comments.networks.${n}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                ) : null}
                {accounts.length > 1 ? (
                    <Select aria-label={t('comments.accountLabel')} className="igr:h-8 igr:w-auto igr:min-w-48 igr:text-[13px]" value={filters.account ?? ''} onChange={(e) => set({ account: e.target.value || null })}>
                        <option value="">{t('comments.allAccounts')}</option>
                        {accounts.map((a) => (
                            <option key={a.id} value={a.id}>
                                {t(`comments.networks.${a.network}`)} · {a.name}
                            </option>
                        ))}
                    </Select>
                ) : null}
            </div>
        ) : null;

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('comments.title')}
                description={t('comments.description')}
                actions={
                    accounts.length > 0 ? (
                        <SegmentedControl
                            size="sm"
                            label={t('comments.statusLabel')}
                            value={filters.status}
                            onChange={(status) => set({ status })}
                            options={statusFilters(meta?.review ?? 0, accounts.some((a) => a.ai), filters.status).map((s) => ({
                                value: s,
                                label:
                                    s === 'open' && meta
                                        ? t('comments.status.openCount', { count: openTotal(meta.open) })
                                        : s === 'review' && meta && meta.review > 0
                                          ? t('comments.status.reviewCount', { count: meta.review })
                                          : t(`comments.status.${s}`),
                            }))}
                        />
                    ) : null
                }
            />
            {showingStale(list) ? <StaleNotice className="igr:rounded-lg" /> : null}
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {meta && accounts.length === 0 ? <NoAccounts /> : null}
            {list.isPending ? (
                <div className="igr:space-y-3">
                    <Skeleton className="igr:h-28" />
                    <Skeleton className="igr:h-28" />
                </div>
            ) : null}
            {accounts.length > 0 ? (
                <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_360px] igr:xl:items-start">
                    <div className="igr:min-w-0 igr:space-y-4">
                        <SetupNotice accounts={accounts} />
                        <SyncErrorNotice accounts={accounts} />
                        {filtersBar}
                        {meta && rows.length === 0 ? (
                            <EmptyState size="compact" icon={Check} title={t(`comments.empty.${filters.status}`)} description={t('comments.emptyHint')} />
                        ) : null}
                        <ul className="igr:space-y-3" data-testid="comments-list">
                            {rows.map((c) => (
                                <li key={c.id}>
                                    <CommentCard comment={c} privateDays={meta?.private_days ?? 7} />
                                </li>
                            ))}
                        </ul>
                        {list.hasNextPage ? (
                            <div className="igr:flex igr:justify-center">
                                <Button variant="outline" disabled={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                                    {t('comments.more')}
                                </Button>
                            </div>
                        ) : null}
                    </div>
                    <aside className="igr:space-y-6 igr:xl:sticky igr:xl:top-4 igr:xl:max-h-[calc(100dvh-2rem)] igr:xl:overflow-y-auto igr:xl:pb-1">
                        <AiCards accounts={accounts} />
                        <AutoReplies accounts={accounts} />
                    </aside>
                </div>
            ) : null}
        </div>
    );
}

/**
 * Sin cuentas conectadas (0.61.0): qué hace la pantalla con un ejemplo de verdad (un comentario que pregunta el precio,
 * la respuesta en público y el mensaje privado que le llega) y el botón para conectar.
 */
function NoAccounts() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:gap-8 igr:p-6 igr:md:p-8 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,420px)] igr:lg:items-center">
                <div className="igr:space-y-4">
                    <IconTile icon={MessageCircle} tone="indigo" size="lg" />
                    <div>
                        <h2 className="igr:text-title igr:font-semibold">{t('comments.noAccountsTitle')}</h2>
                        <p className="igr:mt-1 igr:max-w-prose igr:text-body igr:text-muted-foreground">{t('comments.noAccounts')}</p>
                    </div>
                    <ul className="igr:space-y-2 igr:text-support">
                        {(['one', 'two', 'three'] as const).map((k) => (
                            <li key={k} className="igr:flex igr:items-start igr:gap-2">
                                <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                                {t(`comments.benefits.${k}`)}
                            </li>
                        ))}
                    </ul>
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/conexiones?tarjeta=meta`}>{t('comments.connect')}</Link>
                        </Button>
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/conexiones?tarjeta=linkedin`}>
                                <NetworkIcon network="linkedin" />
                                {t('comments.connectLinkedIn')}
                            </Link>
                        </Button>
                    </div>
                </div>
                <figure aria-label={t('comments.example.label')} className="igr:space-y-3 igr:rounded-xl igr:bg-muted/60 igr:p-4 igr:md:p-5">
                    <figcaption className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('comments.example.label')}</figcaption>
                    <div className="igr:flex igr:items-start igr:gap-2.5">
                        <span className="igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-brand-soft igr:text-[13px] igr:font-semibold igr:text-brand-soft-foreground" aria-hidden>
                            {initialOf(t('comments.example.author'))}
                        </span>
                        <div className="igr:min-w-0 igr:rounded-xl igr:rounded-tl-sm igr:bg-card igr:px-3 igr:py-2 igr:shadow-xs">
                            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-semibold">
                                <ChannelIcon channel="instagram" />
                                {t('comments.example.author')}
                            </p>
                            <p className="igr:text-support">{t('comments.example.comment')}</p>
                        </div>
                    </div>
                    <div className="igr:ml-10 igr:border-l-2 igr:border-primary/30 igr:pl-3">
                        <p className="igr:text-caption igr:text-muted-foreground">{t('comments.example.publicLabel')}</p>
                        <p className="igr:text-support">{t('comments.example.public')}</p>
                    </div>
                    <div className="igr:ml-10 igr:space-y-1">
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                            <Lock className="igr:size-3" aria-hidden />
                            {t('comments.example.privateLabel')}
                        </p>
                        <p className="igr:rounded-xl igr:rounded-tl-sm igr:bg-success/10 igr:px-3 igr:py-2 igr:text-support">{t('comments.example.private')}</p>
                    </div>
                </figure>
            </div>
        </Card>
    );
}

/** Las cuentas conectadas antes de la 0.53.0: sus comentarios no llegan hasta activarlos. */
function SetupNotice({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const subscribe = useSubscribeComments(workspace.id);
    const pending = pendingAccounts(accounts);
    if (pending.length === 0) return null;
    return (
        <Callout tone="warning" title={t('comments.setup.title')}>
            <p>{t('comments.setup.body')}</p>
            <ul className="igr:mt-2 igr:space-y-1.5">
                {pending.map((a) => (
                    <li key={a.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <NetworkIcon network={a.network} />
                        <span className="igr:font-medium">{a.name}</span>
                        {canManage ? (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={subscribe.isPending}
                                onClick={() =>
                                    subscribe.mutate(a.id, {
                                        onSuccess: () => toast.success(t('comments.setup.done', { name: a.name })),
                                        onError: (e) => toast.error(errorMessage(e, t)),
                                    })
                                }
                            >
                                {t('comments.setup.activate')}
                            </Button>
                        ) : (
                            <span className="igr:text-muted-foreground">{t('comments.setup.askAdmin')}</span>
                        )}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

/** LinkedIn se consulta cada 5 minutos: si la última vez falló, el motivo y a dónde ir a arreglarlo. */
function SyncErrorNotice({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const failing = failingAccounts(accounts);
    if (failing.length === 0) return null;
    return (
        <Callout
            tone="warning"
            title={t('comments.syncError.title')}
            action={
                canManage ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/conexiones?tarjeta=linkedin`}>{t('comments.syncError.go')}</Link>
                    </Button>
                ) : null
            }
        >
            <ul className="igr:space-y-1.5">
                {failing.map((a) => (
                    <li key={a.id} className="igr:flex igr:items-start igr:gap-2">
                        <NetworkIcon network={a.network} className="igr:mt-0.5 igr:shrink-0" />
                        <span>
                            <span className="igr:font-medium igr:text-foreground">{a.name}:</span> {a.error}
                        </span>
                    </li>
                ))}
            </ul>
            <p className="igr:mt-1.5">{t('comments.syncError.body')}</p>
        </Callout>
    );
}

type Composer = 'public' | 'private' | null;

function CommentCard({ comment, privateDays }: { comment: SocialComment; privateDays: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canAi = useCan('useAi');
    const action = useCommentAction(workspace.id);
    const draft = useCommentDraft(workspace.id);
    const [composer, setComposer] = useState<Composer>(null);
    const [text, setText] = useState('');
    const state = privateState(comment);
    const max = composer === 'private' ? PRIVATE_MAX : REPLY_MAX;
    const problem = textProblem(text, max);
    const excerpt = postExcerpt(comment.post?.text);
    const removed = comment.status === 'removed';
    const badge = aiBadge(comment);
    const proposal = aiProposal(comment);
    const open = (mode: Exclude<Composer, null>, initial = '') => {
        setComposer(mode);
        setText(initial.slice(0, mode === 'private' ? PRIVATE_MAX : REPLY_MAX));
    };
    const run = (body: Parameters<typeof action.mutate>[0]['action'], done: string) =>
        action.mutate(
            { id: comment.id, action: body },
            {
                onSuccess: () => {
                    toast.success(done);
                    setComposer(null);
                    setText('');
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const ask = () => {
        if (composer === null) return;
        draft.mutate(
            { id: comment.id, mode: composer },
            { onSuccess: (r) => setText(r.text.slice(0, max)), onError: (e) => toast.error(errorMessage(e, t)) },
        );
    };

    return (
        <Card className={cn('igr:flex igr:gap-3 igr:p-4', (comment.hidden || removed) && 'igr:opacity-80')} data-testid="comment-card">
            <span className="igr:relative igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-brand-soft igr:text-[14px] igr:font-semibold igr:text-brand-soft-foreground" aria-hidden>
                {initialOf(comment.author)}
                <span className="igr:absolute igr:-right-1 igr:-bottom-1 igr:rounded-full igr:bg-card igr:p-0.5">
                    <NetworkIcon network={comment.network} />
                </span>
            </span>
            <div className="igr:min-w-0 igr:flex-1 igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-[13px]">
                <span className="igr:font-semibold">{comment.author ?? t(comment.network === 'linkedin' ? 'comments.someoneLinkedIn' : 'comments.someone')}</span>
                <span className="igr:text-muted-foreground">
                    {comment.account ? t('comments.onAccount', { name: comment.account.name }) : null} · {formatRelative(comment.commented_at, workspace.locale)}
                </span>
                {comment.is_reply ? <Badge variant="secondary">{t('comments.badges.reply')}</Badge> : null}
                {comment.hidden ? <Badge variant="secondary">{t('comments.badges.hidden')}</Badge> : null}
                {comment.status === 'done' ? <Badge variant="success">{t('comments.badges.done')}</Badge> : null}
                {removed ? <Badge variant="secondary">{t('comments.badges.removed')}</Badge> : null}
                {badge ? (
                    <Badge variant={badge === 'team' ? 'warning' : badge === 'answered' ? 'brand' : 'secondary'}>
                        {badge === 'team' ? null : <Bot className="igr:size-3" aria-hidden />}
                        {t(`comments.ai.badge.${badge}`)}
                    </Badge>
                ) : null}
            </div>
            <p className="igr:-mt-2 igr:text-[14px] igr:leading-relaxed igr:whitespace-pre-wrap">{comment.body ?? t('comments.noText')}</p>
            {comment.post && (excerpt || comment.post.url) ? (
                <div className="igr:flex igr:items-center igr:gap-2 igr:rounded-md igr:bg-muted/50 igr:p-2 igr:text-[12px] igr:text-muted-foreground">
                    {comment.post.image ? <img src={comment.post.image} alt="" className="igr:size-9 igr:shrink-0 igr:rounded igr:object-cover" loading="lazy" referrerPolicy="no-referrer" /> : null}
                    <span className="igr:min-w-0 igr:flex-1 igr:truncate">{excerpt ?? t('comments.post')}</span>
                    {comment.post.url ? (
                        <a href={comment.post.url} target="_blank" rel="noopener noreferrer nofollow" className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-foreground igr:hover:underline">
                            {t('comments.openPost')}
                            <ExternalLink className="igr:size-3" aria-hidden />
                        </a>
                    ) : null}
                </div>
            ) : null}
            {comment.reply ? (
                <div className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-[13px]">
                    <p className="igr:text-muted-foreground">
                        {comment.reply.by_ai
                            ? t('comments.ai.repliedByAi', { when: formatRelative(comment.reply.at, workspace.locale) })
                            : comment.reply.from_network
                            ? t('comments.repliedFromNetwork', { network: t(`comments.networks.${comment.network}`), when: formatRelative(comment.reply.at, workspace.locale) })
                            : t('comments.repliedBy', { name: comment.reply.by ?? t('comments.team'), when: formatRelative(comment.reply.at, workspace.locale) })}
                    </p>
                    {comment.reply.body ? <p className="igr:whitespace-pre-wrap">{comment.reply.body}</p> : null}
                </div>
            ) : null}
            <PrivateLine comment={comment} privateDays={privateDays} />
            {proposal && composer === null ? (
                <AiProposalBox
                    comment={comment}
                    proposal={proposal}
                    busy={action.isPending}
                    onEdit={open}
                    onSend={(mode, draftText) => run({ kind: mode === 'public' ? 'reply' : 'private', text: draftText }, t(mode === 'public' ? 'comments.sentPublic' : 'comments.sentPrivate'))}
                />
            ) : null}

            {composer !== null ? (
                <div className="igr:space-y-2">
                    <Textarea
                        aria-label={t(composer === 'public' ? 'comments.compose.publicLabel' : 'comments.compose.privateLabel')}
                        className="igr:min-h-20"
                        maxLength={max}
                        value={text}
                        placeholder={t(composer === 'public' ? 'comments.compose.publicPlaceholder' : 'comments.compose.privatePlaceholder')}
                        onChange={(e) => setText(e.target.value)}
                    />
                    <p className="igr:text-[12px] igr:text-muted-foreground">{t(composer === 'public' ? 'comments.compose.publicHint' : 'comments.compose.privateHint')}</p>
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button
                            size="sm"
                            disabled={problem !== null || action.isPending}
                            onClick={() => run({ kind: composer === 'public' ? 'reply' : 'private', text: text.trim() }, t(composer === 'public' ? 'comments.sentPublic' : 'comments.sentPrivate'))}
                        >
                            {t(composer === 'public' ? 'comments.compose.sendPublic' : 'comments.compose.sendPrivate')}
                        </Button>
                        {canAi ? (
                            <Button size="sm" variant="outline" disabled={draft.isPending} onClick={ask}>
                                <Sparkles />
                                {t('comments.compose.draft')}
                            </Button>
                        ) : null}
                        <Button size="sm" variant="ghost" onClick={() => setComposer(null)}>
                            {t('comments.compose.cancel')}
                        </Button>
                    </div>
                </div>
            ) : removed ? null : (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button size="sm" variant="soft" onClick={() => open('public')}>
                        <MessageCircle />
                        {t('comments.actions.reply')}
                    </Button>
                    {state === 'available' ? (
                        <Button size="sm" variant="soft" onClick={() => open('private')}>
                            <Lock />
                            {t('comments.actions.private')}
                        </Button>
                    ) : null}
                    {comment.can_hide !== false ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={action.isPending}
                            onClick={() => run({ kind: 'hide', hidden: !comment.hidden }, t(comment.hidden ? 'comments.shown' : 'comments.hiddenDone'))}
                        >
                            {comment.hidden ? <Eye /> : <EyeOff />}
                            {t(comment.hidden ? 'comments.actions.show' : 'comments.actions.hide')}
                        </Button>
                    ) : null}
                    {comment.status === 'open' ? (
                        <Button size="sm" variant="ghost" disabled={action.isPending} onClick={() => run({ kind: 'status', status: 'done' }, t('comments.markedDone'))}>
                            <Check />
                            {t('comments.actions.done')}
                        </Button>
                    ) : (
                        <Button size="sm" variant="ghost" disabled={action.isPending} onClick={() => run({ kind: 'status', status: 'open' }, t('comments.reopened'))}>
                            <RotateCcw />
                            {t('comments.actions.reopen')}
                        </Button>
                    )}
                </div>
            )}
            </div>
        </Card>
    );
}

/** El mensaje privado: enviado (con el chat), cuánto queda para mandarlo o que ya no se puede. */
function PrivateLine({ comment, privateDays }: { comment: SocialComment; privateDays: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const state = privateState(comment);
    if (comment.private !== null) {
        const who = comment.private.by_ai
            ? t('comments.ai.privateByAi')
            : comment.private.keyword !== null
              ? t('comments.privateAuto', { keyword: comment.private.keyword })
              : t('comments.privateBy', { name: comment.private.by ?? t('comments.team') });
        return (
            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-[12px] igr:text-muted-foreground">
                <Lock className="igr:size-3" aria-hidden />
                {who} · {formatRelative(comment.private.at, workspace.locale)}
                {comment.private.conversation_id ? (
                    <Link to={`/w/${workspace.id}/bandeja/${comment.private.conversation_id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                        {t('comments.openChat')}
                    </Link>
                ) : null}
            </p>
        );
    }
    if (state === 'none') return null;
    if (state === 'expired') {
        return (
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-[12px] igr:text-muted-foreground">
                <Undo2 className="igr:size-3" aria-hidden />
                {t('comments.privateExpired', { days: privateDays })}
            </p>
        );
    }
    return <p className="igr:text-[12px] igr:text-muted-foreground">{t('comments.privateLeft', { count: privateDaysLeft(comment.commented_at, privateDays) })}</p>;
}


type DraftMode = 'public' | 'private';

/**
 * Lo que propone la IA (0.65.0): para aprobar («Para revisar») o lo que le pasó al equipo con su motivo. Con las dos
 * propuestas, primero va el mensaje privado: la respuesta pública dice que ya le escribimos.
 */
function AiProposalBox({
    comment,
    proposal,
    busy,
    onSend,
    onEdit,
}: {
    comment: SocialComment;
    proposal: AiProposal;
    busy: boolean;
    onSend: (mode: DraftMode, text: string) => void;
    onEdit: (mode: DraftMode, text: string) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const dismiss = useDismissAi(workspace.id);
    const privateDraft = proposal.private !== null && privateState(comment) === 'available' ? proposal.private : null;
    const waitPublic = privateDraft !== null && proposal.public !== null;
    const reason = `comments.ai.proposal.reason.${proposal.reason ?? 'review'}`;
    const drafts: { mode: DraftMode; text: string }[] = [
        ...(privateDraft !== null ? [{ mode: 'private' as const, text: privateDraft }] : []),
        ...(proposal.public !== null ? [{ mode: 'public' as const, text: proposal.public }] : []),
    ];

    return (
        <section
            aria-label={t(proposal.status === 'team' ? 'comments.ai.proposal.titleTeam' : 'comments.ai.proposal.title')}
            className={cn('igr:space-y-3 igr:rounded-xl igr:border igr:p-3', proposal.status === 'team' ? 'igr:border-warning/30 igr:bg-warning/5' : 'igr:border-primary/20 igr:bg-brand-soft/40')}
            data-testid="ai-proposal"
        >
            <div className="igr:flex igr:items-start igr:gap-2">
                <Sparkles className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', proposal.status === 'team' ? 'igr:text-warning' : 'igr:text-primary')} aria-hidden />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-[13px] igr:font-semibold">{t(proposal.status === 'team' ? 'comments.ai.proposal.titleTeam' : 'comments.ai.proposal.title')}</p>
                    <p className="igr:text-[12px] igr:text-muted-foreground">{t(reason, { network: t(`comments.networks.${comment.network}`) })}</p>
                </div>
                <Button
                    size="sm"
                    variant="ghost"
                    disabled={dismiss.isPending}
                    onClick={() =>
                        dismiss.mutate(
                            { id: comment.id, which: 'all' },
                            { onSuccess: () => toast.info(t('comments.ai.proposal.dismissed')), onError: (e) => toast.error(errorMessage(e, t)) },
                        )
                    }
                >
                    <X />
                    {t('comments.ai.proposal.dismiss')}
                </Button>
            </div>
            {drafts.map(({ mode, text }) => {
                const waiting = mode === 'public' && waitPublic;
                return (
                    <div key={mode} className="igr:space-y-2">
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-[12px] igr:font-medium igr:text-muted-foreground">
                            {mode === 'private' ? <Lock className="igr:size-3" aria-hidden /> : <MessageCircle className="igr:size-3" aria-hidden />}
                            {t(`comments.ai.proposal.${mode}`)}
                        </p>
                        <p className={cn('igr:rounded-lg igr:rounded-tl-sm igr:bg-card igr:px-3 igr:py-2 igr:text-[13px] igr:leading-relaxed igr:whitespace-pre-wrap igr:shadow-xs', waiting && 'igr:opacity-70')}>{text}</p>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <Button size="sm" disabled={busy || waiting} onClick={() => onSend(mode, text)}>
                                <Send />
                                {t('comments.ai.proposal.send')}
                            </Button>
                            <Button size="sm" variant="outline" disabled={busy} onClick={() => onEdit(mode, text)}>
                                <Pencil />
                                {t('comments.ai.proposal.edit')}
                            </Button>
                            {waiting ? <span className="igr:text-[12px] igr:text-muted-foreground">{t('comments.ai.proposal.privateFirst')}</span> : null}
                        </div>
                    </div>
                );
            })}
        </section>
    );
}
