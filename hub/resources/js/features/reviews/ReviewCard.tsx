import { BadgeCheck, Check, CircleAlert, MessageSquareReply, Play, ShoppingBag, Sparkles, Store, UserRound, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { ReviewSummaryCard } from '@/features/intelligence/ReviewSummaryCard';
import { useModeration } from './api';
import { REJECT_REASONS, type RejectReason, type Review } from './types';

/** Estrellas de 1 a 5 (con el número para lectores de pantalla). Con decimales (el promedio), la última va llena en parte. */
export function Stars({ rating, className }: { rating: number; className?: string }) {
    const { t } = useTranslation();
    return (
        <span className={cn('igr:inline-flex igr:text-heading igr:leading-none', className)} role="img" aria-label={t('reviews.stars', { count: Math.round(rating * 10) / 10 })}>
            {[1, 2, 3, 4, 5].map((i) => {
                const fill = Math.max(0, Math.min(1, rating - (i - 1)));
                return (
                    <span key={i} aria-hidden className="igr:relative igr:text-muted-foreground/30">
                        ★
                        {fill > 0 ? (
                            <span className="igr:absolute igr:inset-y-0 igr:left-0 igr:overflow-hidden igr:text-amber-500" style={{ width: `${fill * 100}%` }}>
                                ★
                            </span>
                        ) : null}
                    </span>
                );
            })}
        </span>
    );
}

/**
 * Tarjeta de una reseña (rediseño 0.61.0): quién la escribe con su avatar, la fecha y el estado arriba; las estrellas, el
 * título, el texto y las fotos grandes en el centro; el producto y de dónde vino debajo del autor; y las acciones en un
 * clic al pie (aprobar, rechazar con su motivo, responder y el perfil).
 */
export function ReviewCard({ review, selected, onSelect }: { review: Review; selected?: boolean; onSelect?: (checked: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canModerate = useCan('manageMarketing');
    const { approve } = useModeration(workspace.id);
    const [dialog, setDialog] = useState<'reject' | 'reply' | null>(null);
    const [aiSummary, setAiSummary] = useState(false);
    const author = review.author ?? t('reviews.card.anonymous');

    const onApprove = () => approve.mutate(review.id, { onSuccess: () => toast.success(t('reviews.card.approved')), onError: (e) => toast.error(errorMessage(e, t)) });

    return (
        <Card
            className={cn(
                'igr:@container igr:flex igr:min-w-0 igr:flex-col igr:p-4',
                selected && 'igr:ring-2 igr:ring-primary/40',
                review.status === 'pending' && review.flags.length > 0 && 'igr:border-warning-line',
            )}
        >
            <div className="igr:flex igr:items-start igr:gap-3">
                {onSelect ? (
                    <input
                        type="checkbox"
                        className="igr:mt-2.5 igr:size-4 igr:shrink-0"
                        checked={selected ?? false}
                        onChange={(e) => onSelect(e.target.checked)}
                        aria-label={t('reviews.card.select', { author })}
                    />
                ) : null}
                <Avatar name={author} seed={review.contact_id ?? review.id} size="md" />
                <div className="igr:min-w-0 igr:flex-1">
                    <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                        <div className="igr:min-w-0">
                            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-support">
                                <span className="igr:truncate igr:font-medium">{author}</span>
                                {review.verified ? (
                                    <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-0.5 igr:text-caption igr:text-success" title={t('reviews.card.verified')}>
                                        <BadgeCheck className="igr:size-3.5" aria-hidden />
                                        <span className="igr:sr-only igr:@md:not-sr-only">{t('reviews.card.verified')}</span>
                                    </span>
                                ) : null}
                            </p>
                            <p className="igr:mt-0.5 igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                                <time className="igr:shrink-0" dateTime={review.created_at ?? undefined} title={formatDateTime(review.created_at, workspace.locale, workspace.timezone)}>
                                    {formatRelative(review.created_at, workspace.locale)}
                                </time>
                                <span aria-hidden>·</span>
                                <span className="igr:truncate">{t(`reviews.source.${review.source}`)}</span>
                                {review.order ? (
                                    <>
                                        <span aria-hidden>·</span>
                                        <span className="igr:shrink-0">{t('reviews.card.order', { number: review.order.number })}</span>
                                    </>
                                ) : null}
                            </p>
                        </div>
                        <StatusBadge review={review} />
                    </div>

                    <div className="igr:mt-2.5 igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        {review.product ? (
                            <>
                                {review.product.image ? (
                                    <img src={review.product.image} alt="" width={20} height={20} loading="lazy" decoding="async" className="igr:size-5 igr:shrink-0 igr:rounded igr:object-cover" />
                                ) : (
                                    <ShoppingBag className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                )}
                                <span className="igr:truncate" title={review.product.name ?? undefined}>
                                    {review.product.name ?? t('reviews.card.product', { id: review.product.id })}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setAiSummary((v) => !v)}
                                    aria-expanded={aiSummary}
                                    className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-0.5 igr:rounded igr:px-1 igr:text-caption igr:text-primary igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40"
                                >
                                    <Sparkles className="igr:size-3" aria-hidden />
                                    {t('intelligence.reviews.open')}
                                </button>
                            </>
                        ) : (
                            <>
                                <Store className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                <span className="igr:truncate">{t('reviews.card.storeReview')}</span>
                            </>
                        )}
                    </div>

                    <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                        <Stars rating={review.rating} />
                        {review.title ? <span className="igr:text-body igr:font-semibold">{review.title}</span> : null}
                    </div>

                    {review.body ? (
                        <p className="igr:mt-1.5 igr:whitespace-pre-line igr:text-support igr:leading-relaxed">{review.body}</p>
                    ) : (
                        <p className="igr:mt-1.5 igr:text-support igr:italic igr:text-muted-foreground">{t('reviews.card.noText')}</p>
                    )}

                    {review.media.length > 0 ? (
                        <ul className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-2" aria-label={t('reviews.card.media')}>
                            {review.media.map((m, i) => (
                                <li key={m.url}>
                                    <a
                                        href={m.url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="igr:relative igr:block igr:size-24 igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted igr:transition-opacity igr:hover:opacity-90 igr:focus-visible:outline-none igr:focus-visible:ring-3 igr:focus-visible:ring-ring/40"
                                    >
                                        {m.type === 'image' ? (
                                            <img src={m.thumb ?? m.url} alt={t('reviews.card.photo', { n: i + 1 })} className="igr:size-full igr:object-cover" loading="lazy" decoding="async" />
                                        ) : (
                                            <span className="igr:flex igr:size-full igr:items-center igr:justify-center igr:text-muted-foreground">
                                                <Play className="igr:size-6" aria-hidden />
                                                <span className="igr:sr-only">{t('reviews.card.video', { n: i + 1 })}</span>
                                            </span>
                                        )}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    ) : null}

                    {review.flags.length > 0 ? (
                        <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1.5">
                            {review.flags.map((flag) => (
                                <Badge key={flag} variant="warning">
                                    <CircleAlert className="igr:size-3" aria-hidden />
                                    {t(`reviews.flags.${flag}`)}
                                    {(review.flag_details[flag] ?? []).length > 0 ? ` (${(review.flag_details[flag] ?? []).map((d) => t(`reviews.flagDetails.${d}`)).join(', ')})` : ''}
                                </Badge>
                            ))}
                        </div>
                    ) : null}

                    {review.reply ? (
                        <div className="igr:mt-3 igr:rounded-md igr:border-l-2 igr:border-primary/40 igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-support">
                            <p className="igr:mb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('reviews.card.yourReply')}</p>
                            <p className="igr:whitespace-pre-line">{review.reply}</p>
                        </div>
                    ) : null}

                    {review.sync_status === 'failed' ? <p className="igr:mt-2 igr:text-caption igr:text-destructive">{t('reviews.card.syncFailed', { error: review.sync_error ?? '' })}</p> : null}
                </div>
            </div>

            <div className="igr:mt-auto igr:pt-3">
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1 igr:border-t igr:pt-3">
                    {canModerate && review.status !== 'published' ? (
                        <Button size="sm" onClick={onApprove} loading={approve.isPending}>
                            <Check aria-hidden />
                            {t('reviews.card.approve')}
                        </Button>
                    ) : null}
                    {canModerate && review.status !== 'rejected' ? (
                        <Button size="sm" variant="outline" onClick={() => setDialog('reject')}>
                            <X aria-hidden />
                            {t('reviews.card.reject')}
                        </Button>
                    ) : null}
                    {canModerate ? (
                        <Button size="sm" variant="ghost" onClick={() => setDialog('reply')}>
                            <MessageSquareReply aria-hidden />
                            {review.reply ? t('reviews.card.editReply') : t('reviews.card.reply')}
                        </Button>
                    ) : null}
                    {review.contact_id ? (
                        <Button size="sm" variant="ghost" className="igr:ml-auto igr:text-muted-foreground" asChild>
                            <Link to={`/w/${workspace.id}/contactos/${review.contact_id}`} title={t('reviews.card.profile')}>
                                <UserRound aria-hidden />
                                <span className="igr:sr-only igr:@lg:not-sr-only">{t('reviews.card.profile')}</span>
                            </Link>
                        </Button>
                    ) : null}
                </div>
            </div>
            {aiSummary && review.product ? (
                <div className="igr:mt-3">
                    <ReviewSummaryCard productId={review.product.id} />
                </div>
            ) : null}
            <RejectDialog review={review} open={dialog === 'reject'} onClose={() => setDialog(null)} />
            <ReplyDialog review={review} open={dialog === 'reply'} onClose={() => setDialog(null)} />
        </Card>
    );
}

/** El esqueleto de una tarjeta con su forma real (avatar, líneas, estrellas, texto y pie). */
export function ReviewCardSkeleton() {
    return (
        <Card className="igr:p-4" aria-hidden>
            <div className="igr:flex igr:gap-3">
                <Skeleton className="igr:size-9 igr:rounded-full" />
                <div className="igr:flex-1 igr:space-y-2">
                    <Skeleton className="igr:h-3.5 igr:w-40" />
                    <Skeleton className="igr:h-3 igr:w-28" />
                    <Skeleton className="igr:mt-3 igr:h-3.5 igr:w-48" />
                    <Skeleton className="igr:h-3 igr:w-full" />
                    <Skeleton className="igr:h-3 igr:w-3/4" />
                </div>
            </div>
            <Skeleton className="igr:mt-4 igr:h-8 igr:w-full" />
        </Card>
    );
}

function StatusBadge({ review }: { review: Review }) {
    const { t } = useTranslation();
    if (review.status === 'published') {
        return <Badge variant="success">{review.on_store ? t('reviews.status.publishedStore') : t('reviews.status.published')}</Badge>;
    }
    if (review.status === 'rejected') {
        return <Badge variant="outline">{review.reject_reason ? t('reviews.status.rejectedBecause', { reason: t(`reviews.reasons.${review.reject_reason}`) }) : t('reviews.status.rejected')}</Badge>;
    }
    return <Badge variant="secondary">{t('reviews.status.pending')}</Badge>;
}

function RejectDialog({ review, open, onClose }: { review: Review; open: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { reject } = useModeration(workspace.id);
    const [reason, setReason] = useState<RejectReason>(review.flags[0] ?? 'off_topic');
    const submit = () =>
        reject.mutate(
            { id: review.id, reason },
            {
                onSuccess: () => {
                    toast.success(t('reviews.card.rejected'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('reviews.reject.title')}</DialogTitle>
                    <DialogDescription>{t('reviews.reject.description')}</DialogDescription>
                </DialogHeader>
                <Label htmlFor={`reason-${review.id}`}>{t('reviews.reject.reason')}</Label>
                <Select id={`reason-${review.id}`} className="igr:mt-1.5" value={reason} onChange={(e) => setReason(e.target.value as RejectReason)}>
                    {REJECT_REASONS.map((r) => (
                        <option key={r} value={r}>
                            {t(`reviews.reasons.${r}`)}
                        </option>
                    ))}
                </Select>
                {review.on_store ? <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t('reviews.reject.onStore')}</p> : null}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant="destructive" onClick={submit} loading={reject.isPending}>
                        {t('reviews.card.reject')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function ReplyDialog({ review, open, onClose }: { review: Review; open: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { reply, replyDraft } = useModeration(workspace.id);
    const canAi = useCan('useAi');
    const [text, setText] = useState(review.reply ?? '');
    // «Sugerir respuesta» (0.56.0): la IA propone un borrador en el tono de la marca; se edita y se guarda igual que siempre.
    const suggest = () =>
        replyDraft.mutate(review.id, {
            onSuccess: (r) => setText(r.text),
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    const submit = () =>
        reply.mutate(
            { id: review.id, text: text.trim() === '' ? null : text.trim() },
            {
                onSuccess: () => {
                    toast.success(t('reviews.reply.saved'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('reviews.reply.title', { author: review.author ?? t('reviews.card.anonymous') })}</DialogTitle>
                    <DialogDescription>{review.on_store ? t('reviews.reply.onStore') : t('reviews.reply.description')}</DialogDescription>
                </DialogHeader>
                <Label htmlFor={`reply-${review.id}`}>{t('reviews.reply.label')}</Label>
                <Textarea id={`reply-${review.id}`} className="igr:mt-1.5" rows={5} maxLength={3000} value={text} onChange={(e) => setText(e.target.value)} placeholder={t('reviews.reply.placeholder')} />
                <DialogFooter>
                    {canAi ? (
                        <Button variant="outline" className="igr:sm:mr-auto" onClick={suggest} loading={replyDraft.isPending}>
                            <Sparkles aria-hidden />
                            {t('reviews.reply.suggest')}
                        </Button>
                    ) : null}
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={reply.isPending}>
                        {t('reviews.reply.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
