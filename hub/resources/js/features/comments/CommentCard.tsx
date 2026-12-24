import { Bot, Check, ExternalLink, Eye, EyeOff, Lock, MessageCircle, Pencil, RotateCcw, Send, Sparkles, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Textarea } from '@/components/ui/input';
import { TOUCH_LINE } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { toast, useToasts } from '@/stores/toast';
import { type AiProposal, aiBadge, aiProposal, useDismissAi } from './ai';
import { useAddExample } from './aiPage';
import { type SocialComment, useCommentAction, useCommentDraft } from './api';
import { postExcerpt, PRIVATE_MAX, PRIVATE_SOON, privateDaysLeft, privateState, REPLY_MAX, textProblem } from './logic';
import { NetworkIcon } from './NetworkIcon';

type DraftMode = 'public' | 'private';

/**
 * Un comentario: quién, cuándo y qué escribió; en qué publicación; lo que ya se le respondió y, si la IA propone algo, su
 * respuesta para enviarla. Abajo, solo lo que falta por hacer: si la IA ya dejó la respuesta pública, «Responder» no se
 * repite (se cambia con «Editar») (0.84.0).
 */
export function CommentCard({ comment, privateDays, showAccount }: { comment: SocialComment; privateDays: number; showAccount: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canAi = useCan('useAi');
    const canManage = useCan('manageWorkspace');
    const action = useCommentAction(workspace.id);
    const draft = useCommentDraft(workspace.id);
    const [composer, setComposer] = useState<DraftMode | null>(null);
    const [text, setText] = useState('');
    const state = privateState(comment);
    const max = composer === 'private' ? PRIVATE_MAX : REPLY_MAX;
    const problem = textProblem(text, max);
    const removed = comment.status === 'removed';
    const badge = aiBadge(comment);
    const proposal = aiProposal(comment);
    const doing = action.isPending ? action.variables.action.kind : null;
    const open = (mode: DraftMode, initial = '') => {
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
    const send = (mode: DraftMode, body: string) => run({ kind: mode === 'public' ? 'reply' : 'private', text: body }, t(mode === 'public' ? 'comments.sentPublic' : 'comments.sentPrivate'));
    const ask = () => {
        if (composer === null) return;
        draft.mutate(
            { id: comment.id, mode: composer },
            { onSuccess: (r) => setText(r.text.slice(0, max)), onError: (e) => toast.error(errorMessage(e, t)) },
        );
    };

    return (
        <Card className="igr:grid igr:grid-cols-[auto_minmax(0,1fr)] igr:gap-x-3 igr:gap-y-3 igr:p-4 igr:sm:p-5" data-testid="comment-card">
            <span className="igr:relative igr:self-start" aria-hidden>
                <Avatar name={comment.author} seed={comment.author ?? comment.id} />
                <span className="igr:absolute igr:-right-1 igr:-bottom-1 igr:grid igr:size-5 igr:place-items-center igr:rounded-full igr:bg-card">
                    <NetworkIcon network={comment.network} />
                </span>
            </span>
            <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-start igr:justify-between igr:gap-x-3 igr:gap-y-1">
                <div className="igr:min-w-0">
                    <p className="igr:truncate igr:text-support igr:font-semibold">{comment.author ?? t(comment.network === 'linkedin' ? 'comments.someoneLinkedIn' : 'comments.someone')}</p>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {formatRelative(comment.commented_at, workspace.locale)}
                        {showAccount && comment.account ? ` · ${t('comments.onAccount', { name: comment.account.name })}` : null}
                    </p>
                </div>
                <div className="igr:flex igr:flex-wrap igr:gap-1.5 igr:empty:hidden">
                    {comment.is_reply ? <Badge variant="secondary">{t('comments.badges.reply')}</Badge> : null}
                    {comment.hidden ? <Badge variant="secondary">{t('comments.badges.hidden')}</Badge> : null}
                    {comment.status === 'done' ? <Badge variant="success">{t('comments.badges.done')}</Badge> : null}
                    {removed ? <Badge variant="secondary">{t('comments.badges.removed')}</Badge> : null}
                    {badge === 'team' ? <Badge variant="warning">{t('comments.ai.badge.team')}</Badge> : null}
                    {badge === 'answered' || badge === 'hidden' ? (
                        <Badge className="igr:border-ai-line igr:bg-ai-soft igr:text-ai">
                            <Bot className="igr:size-3" aria-hidden />
                            {t(`comments.ai.badge.${badge}`)}
                        </Badge>
                    ) : null}
                </div>
            </div>

            {/* En el celular va debajo del nombre, a todo el ancho. */}
            <div className="igr:min-w-0 igr:space-y-3 igr:max-sm:col-span-2 igr:sm:col-start-2">
                <p className={cn('igr:max-w-prose igr:text-body igr:break-words igr:whitespace-pre-wrap', (removed || comment.hidden) && 'igr:text-muted-foreground')}>{comment.body ?? t('comments.noText')}</p>
                <PostLine comment={comment} />
                {comment.reply ? (
                    <div className="igr:border-l-2 igr:border-border-strong igr:pl-3 igr:text-support">
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {comment.reply.by_ai
                                ? t('comments.ai.repliedByAi', { when: formatRelative(comment.reply.at, workspace.locale) })
                                : comment.reply.from_network
                                  ? t('comments.repliedFromNetwork', { network: t(`comments.networks.${comment.network}`), when: formatRelative(comment.reply.at, workspace.locale) })
                                  : t('comments.repliedBy', { name: comment.reply.by ?? t('comments.team'), when: formatRelative(comment.reply.at, workspace.locale) })}
                        </p>
                        {comment.reply.body ? <p className="igr:break-words igr:whitespace-pre-wrap">{comment.reply.body}</p> : null}
                        {canManage && comment.body && comment.reply.body && !comment.reply.by_ai ? <UseAsExample comment={comment.id} /> : null}
                    </div>
                ) : null}
                {composer === 'private' ? null : <PrivateLine comment={comment} privateDays={privateDays} />}
                {proposal && composer === null ? <AiProposalBox comment={comment} proposal={proposal} doing={doing} onEdit={open} onSend={send} /> : null}

                {composer !== null ? (
                    <div className="igr:space-y-2">
                        <Textarea
                            autoFocus
                            aria-label={t(composer === 'public' ? 'comments.compose.publicLabel' : 'comments.compose.privateLabel')}
                            className="igr:min-h-20"
                            maxLength={max}
                            value={text}
                            placeholder={t(composer === 'public' ? 'comments.compose.publicPlaceholder' : 'comments.compose.privatePlaceholder')}
                            onChange={(e) => setText(e.target.value)}
                        />
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {t(composer === 'public' ? 'comments.compose.publicHint' : 'comments.compose.privateHint')}
                            {composer === 'private' ? ` ${t('comments.privateLeft', { count: privateDaysLeft(comment.commented_at, privateDays) })}` : null}
                        </p>
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            <Button size="sm" disabled={problem !== null || action.isPending} loading={doing === 'reply' || doing === 'private'} onClick={() => send(composer, text.trim())}>
                                {t(composer === 'public' ? 'comments.compose.sendPublic' : 'comments.compose.sendPrivate')}
                            </Button>
                            {canAi ? (
                                <Button size="sm" variant="outline" loading={draft.isPending} onClick={ask}>
                                    <Sparkles className="igr:text-ai-icon" />
                                    {t('comments.compose.draft')}
                                </Button>
                            ) : null}
                            <Button size="sm" variant="ghost" onClick={() => setComposer(null)}>
                                {t('comments.compose.cancel')}
                            </Button>
                        </div>
                    </div>
                ) : removed ? null : (
                    <div className="igr:-ml-1 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        {proposal?.public ? null : (
                            <Button size="sm" variant="soft" onClick={() => open('public')}>
                                <MessageCircle className="igr:max-sm:hidden" />
                                {t('comments.actions.reply')}
                            </Button>
                        )}
                        {state === 'available' && !proposal?.private ? (
                            <Button size="sm" variant="soft" onClick={() => open('private')}>
                                <Lock className="igr:max-sm:hidden" />
                                {t('comments.actions.private')}
                            </Button>
                        ) : null}
                        {comment.status === 'open' ? (
                            <Button size="sm" variant="ghost" disabled={action.isPending} loading={doing === 'status'} onClick={() => run({ kind: 'status', status: 'done' }, t('comments.markedDone'))}>
                                <Check />
                                {t('comments.actions.done')}
                            </Button>
                        ) : (
                            <Button size="sm" variant="ghost" disabled={action.isPending} loading={doing === 'status'} onClick={() => run({ kind: 'status', status: 'open' }, t('comments.reopened'))}>
                                <RotateCcw />
                                {t('comments.actions.reopen')}
                            </Button>
                        )}
                        {comment.can_hide !== false ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                className="igr:text-muted-foreground"
                                title={t(comment.hidden ? 'comments.actions.show' : 'comments.actions.hide')}
                                disabled={action.isPending}
                                loading={doing === 'hide'}
                                onClick={() => run({ kind: 'hide', hidden: !comment.hidden }, t(comment.hidden ? 'comments.shown' : 'comments.hiddenDone'))}
                            >
                                {comment.hidden ? <Eye /> : <EyeOff />}
                                <span className="igr:max-sm:sr-only">{t(comment.hidden ? 'comments.actions.show' : 'comments.actions.hide')}</span>
                            </Button>
                        ) : null}
                    </div>
                )}
            </div>
        </Card>
    );
}

/**
 * Lo que respondió una persona del equipo le enseña a la IA cómo responder en público (0.86.0): queda en «Ejemplos de cómo responder»,
 * sin el nombre ni los datos de quien comentó.
 */
function UseAsExample({ comment }: { comment: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const add = useAddExample(workspace.id);
    const use = () =>
        add.mutate(comment, {
            onSuccess: ({ data }) =>
                useToasts.getState().push({
                    title: t(data.added ? 'comments.ai.examples.added' : 'comments.ai.examples.already'),
                    tone: data.added ? 'success' : 'default',
                    action: { label: t('comments.ai.examples.see'), onClick: () => void navigate(`/w/${workspace.id}/comentarios/ia#ejemplos`) },
                }),
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    return (
        <p className="igr:mt-1 igr:text-caption">
            <button type="button" disabled={add.isPending} onClick={use} className={cn('igr:font-medium igr:text-primary igr:hover:underline igr:disabled:opacity-50', TOUCH_LINE)}>
                {t('comments.actions.example')}
            </button>
        </p>
    );
}

/** En qué publicación comentó: su foto, el comienzo del texto y, si la red dio la dirección, el enlace para abrirla. */
function PostLine({ comment }: { comment: SocialComment }) {
    const { t } = useTranslation();
    const { post } = comment;
    const excerpt = postExcerpt(post?.text);
    if (!post || (!excerpt && !post.url)) return null;
    const inside = (
        <>
            {post.image ? <img src={post.image} alt="" className="igr:size-8 igr:shrink-0 igr:rounded-md igr:object-cover" loading="lazy" referrerPolicy="no-referrer" /> : null}
            <span className="igr:min-w-0 igr:truncate">{excerpt ?? t('comments.openPost')}</span>
        </>
    );
    const line = 'igr:flex igr:max-w-prose igr:min-w-0 igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground';
    if (!post.url) return <p className={line}>{inside}</p>;
    return (
        <div>
            <a href={post.url} target="_blank" rel="noopener noreferrer nofollow" title={t('comments.openPost')} className={cn(line, TOUCH_LINE, 'igr:hover:text-foreground igr:hover:underline')}>
                {inside}
                <ExternalLink className="igr:size-3 igr:shrink-0" aria-hidden />
            </a>
        </div>
    );
}

/**
 * El mensaje privado: enviado (con el chat), que ya no se puede o que quedan pocos días. Con la semana por delante no se
 * dice en cada comentario: está donde se escribe (0.84.0).
 */
function PrivateLine({ comment, privateDays }: { comment: SocialComment; privateDays: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const state = privateState(comment);
    const line = 'igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground';
    if (comment.private !== null) {
        const who = comment.private.by_ai
            ? t('comments.ai.privateByAi')
            : comment.private.keyword !== null
              ? t('comments.privateAuto', { keyword: comment.private.keyword })
              : t('comments.privateBy', { name: comment.private.by ?? t('comments.team') });
        return (
            <p className={line}>
                <Lock className="igr:size-3" aria-hidden />
                {who} · {formatRelative(comment.private.at, workspace.locale)}
                {comment.private.conversation_id ? (
                    <Link to={`/w/${workspace.id}/bandeja/${comment.private.conversation_id}`} className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)}>
                        {t('comments.openChat')}
                    </Link>
                ) : null}
            </p>
        );
    }
    if (state === 'none' || comment.status === 'removed') return null;
    if (state === 'expired') return <p className={line}>{t('comments.privateExpired', { days: privateDays })}</p>;
    const left = privateDaysLeft(comment.commented_at, privateDays);
    return left <= PRIVATE_SOON ? <p className={line}>{t('comments.privateLeft', { count: left })}</p> : null;
}

/**
 * Lo que propone la IA (0.65.0): para aprobar («Para revisar») o lo que le pasó al equipo con su motivo. Con las dos
 * propuestas, primero va el mensaje privado: la respuesta pública dice que ya le escribimos, así que espera.
 */
function AiProposalBox({
    comment,
    proposal,
    doing,
    onSend,
    onEdit,
}: {
    comment: SocialComment;
    proposal: AiProposal;
    doing: string | null;
    onSend: (mode: DraftMode, text: string) => void;
    onEdit: (mode: DraftMode, text: string) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const dismiss = useDismissAi(workspace.id);
    const privateDraft = proposal.private !== null && privateState(comment) === 'available' ? proposal.private : null;
    const waitPublic = privateDraft !== null && proposal.public !== null;
    const title = t(proposal.status === 'team' ? 'comments.ai.proposal.titleTeam' : 'comments.ai.proposal.title');
    const drafts: { mode: DraftMode; text: string }[] = [
        ...(privateDraft !== null ? [{ mode: 'private' as const, text: privateDraft }] : []),
        ...(proposal.public !== null ? [{ mode: 'public' as const, text: proposal.public }] : []),
    ];

    return (
        <div role="group" aria-label={title} className="igr:space-y-3 igr:rounded-lg igr:border igr:border-ai-line igr:bg-ai-soft igr:p-3" data-testid="ai-proposal">
            <div className="igr:flex igr:items-start igr:gap-2">
                <Sparkles className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-ai-icon" aria-hidden />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-support igr:font-semibold">{title}</p>
                    <p className="igr:text-caption igr:text-muted-foreground">{t(`comments.ai.proposal.reason.${proposal.reason ?? 'review'}`, { network: t(`comments.networks.${comment.network}`), topic: proposal.topic })}</p>
                </div>
                <Button
                    size="icon"
                    variant="ghost"
                    className="igr:-mt-1 igr:-mr-1 igr:size-7 igr:shrink-0 igr:text-muted-foreground"
                    aria-label={t('comments.ai.proposal.dismiss')}
                    title={t('comments.ai.proposal.dismiss')}
                    loading={dismiss.isPending}
                    onClick={() =>
                        dismiss.mutate(
                            { id: comment.id, which: 'all' },
                            { onSuccess: () => toast.info(t('comments.ai.proposal.dismissed')), onError: (e) => toast.error(errorMessage(e, t)) },
                        )
                    }
                >
                    <X />
                </Button>
            </div>
            {drafts.map(({ mode, text }) => {
                const waiting = mode === 'public' && waitPublic;
                return (
                    <div key={mode} className="igr:space-y-2">
                        {drafts.length > 1 || mode === 'private' ? (
                            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                                {mode === 'private' ? <Lock className="igr:size-3" aria-hidden /> : <MessageCircle className="igr:size-3" aria-hidden />}
                                {t(`comments.ai.proposal.${mode}`)}
                            </p>
                        ) : null}
                        <p className="igr:rounded-lg igr:rounded-tl-sm igr:bg-card igr:px-3 igr:py-2 igr:text-support igr:break-words igr:whitespace-pre-wrap igr:shadow-xs">{text}</p>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                            {waiting ? null : (
                                <Button size="sm" disabled={doing !== null} loading={doing === (mode === 'public' ? 'reply' : 'private')} onClick={() => onSend(mode, text)}>
                                    <Send />
                                    {t('comments.ai.proposal.send')}
                                </Button>
                            )}
                            <Button size="sm" variant="ghost" disabled={doing !== null} onClick={() => onEdit(mode, text)}>
                                <Pencil />
                                {t('comments.ai.proposal.edit')}
                            </Button>
                            {waiting ? <span className="igr:min-w-0 igr:flex-1 igr:basis-48 igr:text-caption igr:text-muted-foreground">{t('comments.ai.proposal.privateFirst')}</span> : null}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
