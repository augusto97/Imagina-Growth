import { type ReactNode, type SyntheticEvent, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { ScoreBadge } from '@/features/agent/ScoreBadge';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { focusOn } from '@/lib/focus';
import { formatDate, formatDateTime } from '@/lib/format';
import { type ScoreChange, useChangeScore } from './api';
import { leaveFrom, placeId } from './comeBack';
import { COMMENT_MAX, LINE_MAX, type ScoreRow } from './quality';

type Form = 'comment' | 'reply' | 'recheck';

const BUTTON = 'igr:text-caption';
/** Un botón metido en un renglón. */
const INLINE = 'igr:h-auto igr:px-0 igr:text-caption';

/**
 * La nota de un chat (0.88.0): la frase que la explica, por qué y lo que se conversó sobre ella; la misma pieza en «Calidad» y en el chat.
 * `can` del hub dice qué puede hacer cada quien. `named`: de quién es, cuando la lista es de varias personas. `onGo`: está abierta sobre su
 * chat y la frase lleva a su mensaje ahí mismo.
 */
export function ScoreItem({ row, named = false, onGo }: { row: ScoreRow; named?: boolean; onGo?: (message: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useChangeScore(workspace.id);
    const [form, setForm] = useState<Form | null>(null);
    const [removing, setRemoving] = useState(false);
    const actions = useRef<HTMLDivElement>(null);
    const { can, comment, recheck, quote, conversation } = row;
    const who = row.person?.name ?? t('inboxQuality.someone');
    const contact = conversation.contact ?? t(conversation.open ? 'inboxQuality.item.noName' : 'inboxQuality.item.gone');
    // Sobre su chat no hace falta decir de quién es.
    const about = [named && onGo === undefined ? contact : null, row.topic].filter(Boolean).join(' · ');
    const day = (iso: string | null) => formatDate(iso, workspace.locale, workspace.timezone);
    // Al cerrar lo que se escribía, el foco sigue en esta nota.
    const close = () => {
        flushSync(() => setForm(null));
        if (actions.current) focusOn(actions.current);
    };
    const save = (what: ScoreChange) => change.mutate({ row, change: what }, { onSuccess: () => (form === null ? undefined : close()) });
    const asked = recheck?.status === 'asked';
    return (
        <article id={placeId(row.id)} className="igr:space-y-2.5">
            <div className="igr:flex igr:items-start igr:gap-2">
                {row.score !== null ? <ScoreBadge score={row.score} className={row.counted ? undefined : 'igr:bg-muted igr:text-muted-foreground'} /> : null}
                <p className="igr:min-w-0 igr:flex-1 igr:pt-0.5 igr:text-support igr:break-words igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{named ? who : contact}</span>
                    {about === '' ? null : ` · ${about}`}
                </p>
                <time dateTime={row.at} className="igr:shrink-0 igr:pt-1 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {day(row.at)}
                </time>
            </div>
            {quote ? (
                <figure className="igr:border-l-2 igr:border-border-strong igr:pl-3">
                    <blockquote className="igr:text-body igr:break-words igr:text-foreground">«{quote.text}»</blockquote>
                    <figcaption className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">
                        {quote.who === 'person' ? (quote.name ?? t('inboxQuality.who.person')) : t(`inboxQuality.who.${quote.who}`)} · {formatDateTime(quote.at, workspace.locale, workspace.timezone)}
                    </figcaption>
                </figure>
            ) : null}
            {row.reason ? <p className="igr:text-support igr:text-pretty igr:break-words igr:text-muted-foreground">{row.reason}</p> : null}
            <State row={row} />
            {comment ? (
                <div className="igr:max-w-2xl igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                    <Said by={comment.me ? t('inboxQuality.you') : (comment.by ?? t('inboxQuality.someone'))} at={day(comment.at)} text={comment.text}>
                        {form === null && (can.edit || can.remove) ? (
                            <span className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-3">
                                {can.edit ? (
                                    <Button variant="link" className={INLINE} onClick={() => setForm('comment')}>
                                        {t('inboxQuality.comment.edit')}
                                    </Button>
                                ) : null}
                                {can.remove ? (
                                    <Button variant="link" className={INLINE} onClick={() => setRemoving(true)}>
                                        {t('inboxQuality.comment.remove')}
                                    </Button>
                                ) : null}
                            </span>
                        ) : null}
                    </Said>
                    {comment.reply ? (
                        <div className="igr:border-l-2 igr:border-border-strong igr:pl-3">
                            <Said by={row.person?.me ? t('inboxQuality.you') : who} at={day(comment.reply.at)} text={comment.reply.text} />
                        </div>
                    ) : null}
                </div>
            ) : null}
            {form === 'comment' ? (
                <LineForm
                    label={t('inboxQuality.comment.label', { name: who })}
                    hint={t(comment === null ? 'inboxQuality.comment.hint' : 'inboxQuality.comment.editHint')}
                    max={COMMENT_MAX}
                    start={comment?.text}
                    action={t(comment === null ? 'inboxQuality.comment.send' : 'common.save')}
                    busy={change.isPending}
                    onSend={(text) => save({ do: 'comment', text })}
                    onClose={close}
                />
            ) : form === 'reply' ? (
                <LineForm
                    label={t('inboxQuality.reply.label')}
                    hint={t('inboxQuality.note.who')}
                    max={LINE_MAX}
                    action={t('inboxQuality.reply.send')}
                    busy={change.isPending}
                    onSend={(text) => save({ do: 'reply', text })}
                    onClose={close}
                />
            ) : form === 'recheck' ? (
                <LineForm
                    label={t('inboxQuality.recheck.label')}
                    hint={t('inboxQuality.recheck.hint')}
                    optional
                    max={LINE_MAX}
                    action={t('inboxQuality.recheck.send')}
                    busy={change.isPending}
                    onSend={(note) => save({ do: 'recheck', note })}
                    onClose={close}
                />
            ) : (
                <div ref={actions} className="igr:-mb-1 igr:flex igr:flex-wrap igr:gap-1.5">
                    {onGo && quote ? (
                        <Button size="sm" variant="outline" className={BUTTON} onClick={() => onGo(quote.id)}>
                            {t('inboxQuality.item.go')}
                        </Button>
                    ) : null}
                    {can.reply ? (
                        <>
                            <Button size="sm" variant="outline" className={BUTTON} onClick={() => setForm('reply')}>
                                {t('inboxQuality.reply.open')}
                            </Button>
                            <Button size="sm" variant="outline" className={BUTTON} loading={change.isPending} onClick={() => save({ do: 'reply', text: t('inboxQuality.reply.ok') })}>
                                {t('inboxQuality.reply.ok')}
                            </Button>
                        </>
                    ) : null}
                    {can.count && asked ? (
                        <>
                            <Button size="sm" variant="outline" className={BUTTON} disabled={change.isPending} onClick={() => save({ do: 'count', counted: false })}>
                                {t('inboxQuality.recheck.drop')}
                            </Button>
                            <Button size="sm" variant="outline" className={BUTTON} disabled={change.isPending} onClick={() => save({ do: 'keep' })}>
                                {t('inboxQuality.recheck.keep')}
                            </Button>
                        </>
                    ) : null}
                    {conversation.open && !onGo ? (
                        <Button asChild size="sm" variant={asked && can.count ? 'ghost' : 'outline'} className={BUTTON}>
                            <Link to={`/w/${workspace.id}/bandeja/${conversation.id}${quote ? `?mensaje=${quote.id}` : ''}`} onClick={() => leaveFrom(row.id)}>
                                {t('inboxQuality.item.open')}
                            </Link>
                        </Button>
                    ) : null}
                    {can.comment ? (
                        <Button size="sm" variant="ghost" className={BUTTON} onClick={() => setForm('comment')}>
                            {t('inboxQuality.comment.open')}
                        </Button>
                    ) : null}
                    {can.count && !asked ? (
                        <Button size="sm" variant="ghost" className={BUTTON} loading={change.isPending} onClick={() => save({ do: 'count', counted: !row.counted })}>
                            {t(row.counted ? 'inboxQuality.item.exclude' : 'inboxQuality.item.include')}
                        </Button>
                    ) : null}
                    {can.recheck ? (
                        <Button size="sm" variant="ghost" className={BUTTON} onClick={() => setForm('recheck')}>
                            {t('inboxQuality.recheck.open')}
                        </Button>
                    ) : null}
                </div>
            )}
            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                title={t('inboxQuality.comment.removeTitle')}
                description={t(comment?.reply ? 'inboxQuality.comment.removeBoth' : 'inboxQuality.comment.removeHelp', { name: who })}
                confirmLabel={t('inboxQuality.comment.remove')}
                tone="danger"
                loading={change.isPending}
                onConfirm={() => change.mutate({ row, change: { do: 'uncomment' } }, { onSettled: () => setRemoving(false) })}
            />
        </article>
    );
}

/** Si cuenta en los promedios y en qué quedó la revisión, en una línea. */
function State({ row }: { row: ScoreRow }) {
    const { t } = useTranslation();
    const { recheck, excluded, can } = row;
    const who = row.person?.name ?? t('inboxQuality.someone');
    if (recheck?.status === 'asked') {
        return (
            <p className="igr:text-support igr:break-words">
                <span className="igr:font-medium">{can.count ? t('inboxQuality.recheck.askedBy', { name: who }) : t('inboxQuality.recheck.asked')}</span>
                {recheck.note ? <span className="igr:text-muted-foreground"> «{recheck.note}»</span> : null}
            </p>
        );
    }
    const text =
        recheck !== null
            ? t(`inboxQuality.recheck.${recheck.status}`, { name: recheck.by ?? t('inboxQuality.someone') })
            : row.counted
              ? null
              : excluded?.me
                ? t('inboxQuality.item.excludedMe')
                : t('inboxQuality.item.excluded', { name: excluded?.by ?? t('inboxQuality.someone') });
    return text === null ? null : <p className={cn('igr:text-support', row.counted ? 'igr:text-muted-foreground' : 'igr:font-medium igr:text-foreground')}>{text}</p>;
}

function Said({ by, at, text, children }: { by: string; at: string; text: string; children?: ReactNode }) {
    return (
        <div>
            <p className="igr:text-caption igr:text-muted-foreground">
                <span className="igr:font-medium igr:text-foreground">{by}</span> · {at}
            </p>
            <p className="igr:mt-0.5 igr:text-support igr:break-words igr:whitespace-pre-line igr:text-foreground">{text}</p>
            {children}
        </div>
    );
}

/** Una línea para esa persona: se escribe ahí mismo, sin otra ventana encima. */
export function LineForm({
    label,
    hint,
    optional = false,
    max,
    start = '',
    action,
    busy,
    onSend,
    onClose,
    className,
}: {
    label: string;
    hint?: string;
    optional?: boolean;
    max: number;
    start?: string;
    action: string;
    busy: boolean;
    onSend: (text: string) => void;
    onClose: () => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const [text, setText] = useState(start);
    const [tried, setTried] = useState(false);
    const line = text.trim();
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (line === '' && !optional) return setTried(true);
        if (line !== '' && line === start.trim()) return onClose();
        onSend(line);
    };
    return (
        <form onSubmit={submit} noValidate className={cn('igr:max-w-2xl igr:space-y-2.5 igr:rounded-lg igr:bg-muted/60 igr:p-3', className)}>
            <Field label={label} hint={hint} optional={optional} error={tried && line === '' ? t('inboxQuality.write') : undefined}>
                {(field) => <Textarea {...field} autoFocus rows={max > LINE_MAX ? 3 : 2} maxLength={max} value={text} onChange={(e) => setText(e.target.value)} />}
            </Field>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="submit" size="sm" loading={busy}>
                    {action}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
            </div>
        </form>
    );
}
