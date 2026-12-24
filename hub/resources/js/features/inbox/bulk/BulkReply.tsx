import { ListChecks, MapPin, Paperclip, TriangleAlert, UserX } from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { type KeyboardEvent, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { InlineFold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { SkeletonText } from '@/components/ui/skeleton';
import { TOUCH_LINE } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { inboxKeys, useQuickReplies } from '../api';
import { BubbleText } from '../Bubble';
import { BUBBLE_CLASS, messageTextStyle, searchQuickReplies } from '../lib';
import { LoadFailed } from '../LoadFailed';
import { useChatPrefs } from '../prefs';
import { namedBody, placeLabel, usesVariables } from '../quickReplies';
import { ReplyExtras } from '../QuickReplies';
import type { QuickReply } from '../types';
import { actionOnly, doesText, problemsText } from './steps';
import { endedWell, endText, refusalOf, type SendGroup, sendKeys, type SendPreview, sendTime, useLastSend, useSendPreview, useStartSend } from './sends';
import type { PicksControl } from './usePicks';

/** Desde cuántas respuestas vale la pena el buscador (como en el rayo del editor). */
const SEARCH_FROM = 7;
/** Hasta cuántos nombres se dicen sin abrir nada. */
const NAMES_SHOWN = 3;

/**
 * Una respuesta rápida en los chats elegidos (0.88.0, docs/diseno/equipo-en-orden.md §2.3). La que no lleva mensaje se hace de una vez, como las
 * demás acciones de la barra. La que sí lleva se ve antes: a quién le llega, a quién no y por qué, y cómo le queda al primero.
 */
export function BulkReply({ open, bulk, onClose }: { open: boolean; bulk: PicksControl; onClose: () => void }) {
    return (
        <Dialog open={open} onOpenChange={(next) => (next ? undefined : onClose())}>
            <DialogContent dirty={false} aria-describedby={undefined}>
                <Steps bulk={bulk} onClose={onClose} />
            </DialogContent>
        </Dialog>
    );
}

function Steps({ bulk, onClose }: { bulk: PicksControl; onClose: () => void }) {
    const [reply, setReply] = useState<QuickReply | null>(null);
    const back = () => setReply(null);
    if (reply === null) return <Choose bulk={bulk} onPick={setReply} />;
    return actionOnly(reply) ? <Apply reply={reply} bulk={bulk} onBack={back} /> : <Send reply={reply} bulk={bulk} onBack={back} onClose={onClose} />;
}

function Choose({ bulk, onPick }: { bulk: PicksControl; onPick: (reply: QuickReply) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const [q, setQ] = useState('');
    const list = useRef<HTMLUListElement>(null);
    const query = useQuickReplies(workspace.id);
    const all = query.data?.data;
    const found = searchQuickReplies(all ?? [], q);
    // Con las flechas se pasa de una a otra; con Tab también.
    const move = (e: KeyboardEvent<HTMLElement>) => {
        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
        const rows = [...(list.current?.querySelectorAll('button') ?? [])];
        const at = rows.findIndex((row) => row === document.activeElement);
        const next = rows[at + (e.key === 'ArrowDown' ? 1 : -1)];
        if (!next) return;
        e.preventDefault();
        next.focus();
    };
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('inboxBulk.use.title', { count: bulk.count })}</DialogTitle>
            </DialogHeader>
            {all !== undefined && all.length >= SEARCH_FROM ? (
                <Input
                    type="search"
                    // En el celular abriría el teclado encima de la lista.
                    autoFocus={!bulk.touch}
                    className="igr:mb-2"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder={t('inbox.composer.searchQuickReplies')}
                    aria-label={t('inbox.composer.searchQuickReplies')}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' && found[0]) {
                            e.preventDefault();
                            onPick(found[0]);
                        } else move(e);
                    }}
                />
            ) : null}
            {blockedByError(query) ? (
                <LoadFailed text={t('inboxBulk.use.failed')} onRetry={() => void query.refetch()} />
            ) : all === undefined ? (
                <SkeletonText lines={4} />
            ) : found.length === 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t(all.length === 0 ? 'inbox.composer.noQuickReplies' : 'inbox.composer.noQuickReplyFound')}</p>
            ) : (
                <ul ref={list} className="igr:-mx-2 igr:space-y-0.5" onKeyDown={move}>
                    {found.map((r) => (
                        <li key={r.id}>
                            <button
                                type="button"
                                onClick={() => onPick(r)}
                                className="igr:w-full igr:rounded-lg igr:px-2 igr:py-2 igr:text-left igr:outline-none igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                            >
                                <span className="igr:block igr:text-support igr:font-medium igr:break-words">
                                    {r.title} <span className="igr:font-normal igr:text-muted-foreground">/{r.shortcut}</span>
                                </span>
                                {r.body !== '' ? <span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{namedBody(r.body, t)}</span> : null}
                                <ReplyExtras reply={r} />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {canManage && all !== undefined ? (
                <DialogFooter className="igr:justify-start">
                    <Button asChild size="sm" variant={all.length === 0 ? 'outline' : 'ghost'}>
                        <Link to={`/w/${workspace.id}/bandeja?tab=ajustes`}>{t('inbox.composer.manageQuickReplies')}</Link>
                    </Button>
                </DialogFooter>
            ) : null}
        </>
    );
}

/** La que no lleva mensaje: qué hace y listo. Se puede deshacer, así que no pregunta más. */
function Apply({ reply, bulk, onBack }: { reply: QuickReply; bulk: PicksControl; onBack: () => void }) {
    const { t } = useTranslation();
    const does = doesText(reply.does);
    const why = problemsText(reply.does);
    return (
        <>
            <DialogHeader>
                <DialogTitle>{reply.title}</DialogTitle>
            </DialogHeader>
            <div className="igr:space-y-3 igr:text-support">
                {does !== '' ? <p>{t('inboxBulk.use.each', { does })}</p> : null}
                {why !== null ? <Callout tone="warning">{t('inboxBulk.after.wont', { why })}</Callout> : null}
                <p className="igr:text-muted-foreground">{t('inboxBulk.use.nobody')}</p>
            </div>
            <DialogFooter>
                <Button variant="ghost" onClick={onBack}>
                    {t('common.back')}
                </Button>
                <Button disabled={does === ''} loading={bulk.busy !== null} onClick={() => bulk.run({ action: 'quick_reply', quick_reply_id: reply.id }, { name: reply.title })}>
                    {t('inboxBulk.use.apply', { count: bulk.count })}
                </Button>
            </DialogFooter>
        </>
    );
}

/** La que lleva mensaje: lo que va a pasar, antes de que pase. */
function Send({ reply, bulk, onBack, onClose }: { reply: QuickReply; bulk: PicksControl; onBack: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const look = useSendPreview(workspace.id, reply.id, bulk.picks);
    const start = useStartSend(workspace.id);
    const last = useLastSend(workspace.id);
    const [problem, setProblem] = useState<string | null>(null);
    const p = look.data;
    const running = last && last.finished_at === null ? last : null;

    const send = (version: string) => {
        setProblem(null);
        void start.mutateAsync({ picks: bulk.picks, replyId: reply.id, version }).then(
            ({ send: started }) => {
                // El avance queda al pie de la lista. Si ya terminó (uno solo, o la app en pruebas), se dice de una vez.
                if (started.finished_at !== null && endedWell(started)) toast.success(endText(started, t).title);
                onClose();
                bulk.clear();
            },
            (e: unknown) => {
                setProblem(errorMessage(e, t));
                const why = refusalOf(e);
                if (why === 'busy') void qc.invalidateQueries({ queryKey: sendKeys.last(workspace.id) });
                else if (why !== null) {
                    // Cambió la respuesta, o ya no hay a quién escribirle: se vuelve a ver antes de enviar.
                    void look.refetch();
                    void qc.invalidateQueries({ queryKey: inboxKeys.replies(workspace.id) });
                }
            },
        );
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>{reply.title}</DialogTitle>
                <DialogDescription>{t('inboxBulk.use.title', { count: bulk.count })}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4 igr:text-support">
                {problem !== null ? <Callout tone="danger">{problem}</Callout> : null}
                {blockedByError(look) ? (
                    <LoadFailed text={errorMessage(look.error, t)} onRetry={() => void look.refetch()} />
                ) : p === undefined ? (
                    <div role="status">
                        <p className="igr:mb-3 igr:text-muted-foreground">{t('inboxBulk.use.looking')}</p>
                        <SkeletonText lines={4} />
                    </div>
                ) : (
                    <Look preview={p} reply={reply} />
                )}
                {running ? <Callout tone="warning">{t('inboxBulk.use.busy', { title: running.title })}</Callout> : null}
            </div>
            <DialogFooter>
                <Button variant="ghost" onClick={onBack} disabled={start.isPending}>
                    {t('common.back')}
                </Button>
                {p !== undefined && p.to > 0 ? (
                    <Button disabled={look.isFetching || running !== null} loading={start.isPending} onClick={() => send(p.version)}>
                        {t('inboxBulk.use.send', { count: p.to })}
                    </Button>
                ) : null}
            </DialogFooter>
        </>
    );
}

/**
 * A quién le llega, a quién no y cómo le queda al primero. `reach` y `promo`: «Responderles a todos» los que escriben por lo mismo (0.93.0) lo dice
 * con sus palabras, porque ahí nadie eligió los chats ni es una promoción.
 */
export function Look({ preview: p, reply, reach, promo = true }: { preview: SendPreview; reply: Pick<QuickReply, 'body'>; reach?: string; promo?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canCampaign = useCan('manageMarketing');
    const does = doesText(p.does);
    const why = problemsText(p.does);
    const warnings = [
        ...p.gaps.map(({ field, count }) => t('inboxBulk.use.gap', { count, what: t(`inboxBulk.use.gaps.${field.replace('contacto.', '')}`) })),
        ...(why !== null ? [t('inboxBulk.after.wont', { why })] : []),
    ];
    return (
        <>
            <div className="igr:space-y-1">
                <p className="igr:text-body igr:font-semibold">
                    {reach ?? (p.to === 0 ? t('inboxBulk.use.none') : p.to === p.total ? t('inboxBulk.use.all', { count: p.to }) : t('inboxBulk.use.some', { to: p.to, total: p.total }))}
                </p>
                {p.skipped.map((group) => (
                    <NotThese key={group.reason} group={group} />
                ))}
                {p.to > 1 ? <p className="igr:text-muted-foreground">{t('inboxBulk.use.takes', { time: sendTime(p.seconds, t) })}</p> : null}
            </div>
            {p.first !== null ? <First first={p.first} more={p.to > 1 && usesVariables(reply.body)} /> : null}
            {warnings.length > 0 && p.to > 0 ? (
                <ul className="igr:space-y-1">
                    {warnings.map((text) => (
                        <li key={text} className="igr:flex igr:items-start igr:gap-2 igr:text-warning">
                            <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                            <span className="igr:min-w-0 igr:break-words">{text}</span>
                        </li>
                    ))}
                </ul>
            ) : null}
            {does !== '' && p.to > 0 ? (
                <p className="igr:flex igr:items-start igr:gap-2">
                    <ListChecks className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span className="igr:min-w-0 igr:break-words">{t('inboxBulk.use.after', { does })}</span>
                </p>
            ) : null}
            {promo ? (
                <p className="igr:text-caption igr:text-muted-foreground">
                    {t('inboxBulk.use.promo')}{' '}
                    {canCampaign ? (
                        <Link to={`/w/${workspace.id}/campanas`} className={cn('igr:font-medium igr:whitespace-nowrap igr:text-primary igr:underline-offset-4 igr:hover:underline', TOUCH_LINE)}>
                            {t('inboxBulk.use.campaigns')}
                        </Link>
                    ) : null}
                </p>
            ) : null}
        </>
    );
}

/** «3 no: pasaron más de 24 horas desde que escribieron», y quiénes. */
function NotThese({ group }: { group: SendGroup }) {
    const { t } = useTranslation();
    const names = group.people.map((p) => p.name).join(', ');
    return (
        <div className="igr:flex igr:items-start igr:gap-2">
            <UserX className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <div className="igr:min-w-0 igr:break-words">
                <p>{t('inboxBulk.send.no', { count: group.count, why: group.text })}</p>
                {names === '' ? null : group.people.length <= NAMES_SHOWN ? (
                    <p className="igr:text-caption igr:text-muted-foreground">{names}</p>
                ) : (
                    <InlineFold label={<span className="igr:text-caption igr:text-muted-foreground">{t('inboxBulk.send.who')}</span>}>
                        <p className="igr:text-caption igr:text-muted-foreground">{names}</p>
                    </InlineFold>
                )}
            </div>
        </div>
    );
}

/** Cómo le llega al primero, con sus datos: una burbuja como las del chat. */
function First({ first, more }: { first: NonNullable<SendPreview['first']>; more: boolean }) {
    const { t } = useTranslation();
    const prefs = useChatPrefs();
    return (
        <figure className="igr:space-y-1.5">
            <figcaption className="igr:font-medium">{t('inboxBulk.use.first', { name: first.name })}</figcaption>
            <div className="igr:rounded-xl igr:bg-muted/50 igr:p-3">
                <div className={cn('igr:ml-auto igr:w-fit igr:max-w-[92%] igr:space-y-1.5 igr:rounded-2xl igr:rounded-br-md igr:px-3.5 igr:py-2 igr:break-words', BUBBLE_CLASS[prefs.bubble])} style={messageTextStyle(prefs)}>
                    {first.file !== null ? (
                        <p className="igr:flex igr:items-center igr:gap-1.5">
                            <Paperclip className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            <span className="igr:min-w-0 igr:truncate">{first.file.name}</span>
                        </p>
                    ) : null}
                    {first.text !== '' ? <BubbleText text={first.text} /> : null}
                    {first.location !== null ? (
                        <p className="igr:flex igr:items-center igr:gap-1.5">
                            <MapPin className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            <span className="igr:min-w-0">{placeLabel(first.location)}</span>
                        </p>
                    ) : null}
                </div>
            </div>
            {more || first.messages > 1 ? (
                <p className="igr:text-caption igr:text-muted-foreground">{[more ? t('inboxBulk.use.own') : '', first.messages > 1 ? t('inboxBulk.use.parts', { count: first.messages }) : ''].filter(Boolean).join(' ')}</p>
            ) : null}
        </figure>
    );
}
