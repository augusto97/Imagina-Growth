import { CircleCheck, CircleSlash, FlaskConical, Info, Lock, MessageCircle, Sparkles, UserRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input, Select, Textarea } from '@/components/ui/input';
import { SkeletonText } from '@/components/ui/skeleton';
import { aiUnavailableNotice } from '@/features/agent/aiUnavailable';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { type CommentAiPageData, GROWS, type PageForm, tryBody, type TryInput, type TryResult, tryVerdict, useShown, useTryComment, withoutSignature } from './aiPage';
import { useComments } from './api';
import { COMMENT_NETWORKS, type CommentNetwork } from './logic';
import { NetworkIcon } from './NetworkIcon';
import { PublicReply } from './PublicReply';

/** Lo más largo que se prueba (`CommentStyleController::try`). */
const TEXT_MAX = 1000;
/** Cuántos comentarios de verdad se ofrecen. */
const REAL = 5;

export interface Trial {
    input: TryInput;
    set: (next: Partial<TryInput>) => void;
    run: () => void;
    running: boolean;
    error: unknown;
    /** Lo que respondió, con el comentario que se probó y qué prueba fue. */
    done: { n: number; comment: string; result: TryResult } | null;
    /** Se cambió algo (los ajustes, el comentario) después de esa prueba. */
    stale: boolean;
}

/** La prueba en curso: vive en la página, así que cerrar la hoja del celular para cambiar algo no la borra. */
export function useTrial(ws: string, data: CommentAiPageData, form: PageForm, first: string | null): Trial {
    const [typed, setTyped] = useState<TryInput>(() => ({ account: (data.accounts.find((a) => a.id === first) ?? data.accounts.find((a) => a.settings.enabled))?.id ?? null, network: 'instagram', comment: '', post: '' }));
    const [done, setDone] = useState<{ n: number; key: string; comment: string; result: TryResult } | null>(null);
    const attempt = useTryComment(ws);
    // La cuenta elegida pudo desconectarse mientras tanto: se prueba en la primera que haya.
    const account = data.accounts.find((a) => a.id === typed.account) ?? data.accounts[0];
    const input: TryInput = { ...typed, account: account?.id ?? null, network: account?.network ?? typed.network };
    const body = tryBody(form, data, input);
    const key = JSON.stringify(body);
    return {
        input,
        set: (next) => setTyped((i) => ({ ...i, ...next })),
        run: () => {
            if (body.comment !== '' && !attempt.isPending) attempt.mutate(body, { onSuccess: (res) => setDone((d) => ({ n: (d?.n ?? 0) + 1, key, comment: body.comment, result: res.data })) });
        },
        running: attempt.isPending,
        error: attempt.error,
        done,
        stale: done !== null && done.key !== key,
    };
}

/**
 * «Pruébala»: un comentario inventado o de verdad y lo que haría la IA con lo que hay en la pantalla, aunque no se haya guardado. Pasa
 * por la misma función que los comentarios reales (`DecideComment` en el hub) y no publica ni le escribe a nadie.
 */
export function TryComment({ trial, data, signature, onExample }: { trial: Trial; data: CommentAiPageData; signature: string; onExample: ((comment: string, reply: string) => void) | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { input, set, done } = trial;
    return (
        <div className="igr:space-y-4">
            <form
                className="igr:space-y-4"
                noValidate
                onSubmit={(e) => {
                    e.preventDefault();
                    trial.run();
                }}
            >
                {data.accounts.length > 1 || data.accounts.length === 0 ? (
                    <Field label={t('comments.ai.try.where')}>
                        {(field) => (
                            <Select
                                {...field}
                                value={input.account ?? input.network}
                                onChange={(e) => {
                                    const found = data.accounts.find((a) => a.id === e.target.value);
                                    set(found ? { account: found.id, network: found.network } : { account: null, network: e.target.value as CommentNetwork });
                                }}
                            >
                                {data.accounts.length === 0
                                    ? COMMENT_NETWORKS.map((n) => (
                                          <option key={n} value={n}>
                                              {t(`comments.networks.${n}`)}
                                          </option>
                                      ))
                                    : data.accounts.map((a) => (
                                          <option key={a.id} value={a.id}>
                                              {t(`comments.networks.${a.network}`)} · {a.name}
                                          </option>
                                      ))}
                            </Select>
                        )}
                    </Field>
                ) : null}
                <div className="igr:space-y-2">
                    <Field label={t('comments.ai.try.comment')}>
                        {(field) => <Textarea {...field} rows={2} className={GROWS} maxLength={TEXT_MAX} value={input.comment} placeholder={t('comments.ai.try.commentExample')} onChange={(e) => set({ comment: e.target.value })} />}
                    </Field>
                    <div role="group" aria-label={t('comments.ai.try.samplesLabel')} className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {(['price', 'where', 'praise', 'complaint'] as const).map((s) => (
                            <Button key={s} type="button" size="sm" variant="outline" className="igr:rounded-full igr:font-normal" onClick={() => set({ comment: t(`comments.ai.try.samples.${s}`) })}>
                                {t(`comments.ai.try.samples.${s}`)}
                            </Button>
                        ))}
                        {data.accounts.length > 0 ? <RealComments workspace={workspace.id} data={data} onPick={set} /> : null}
                    </div>
                </div>
                <Field label={t('comments.ai.try.post')} optional hint={t('comments.ai.try.postHelp')}>
                    {(field) => <Input {...field} maxLength={TEXT_MAX} value={input.post} onChange={(e) => set({ post: e.target.value })} />}
                </Field>
                <Button type="submit" className="igr:w-full" disabled={input.comment.trim() === ''} loading={trial.running}>
                    <FlaskConical />
                    {t(done === null ? 'comments.ai.try.run' : 'comments.ai.try.again')}
                </Button>
            </form>
            <div aria-live="polite" className="igr:space-y-4 igr:empty:hidden">
                {trial.running ? <SkeletonText lines={3} /> : trial.error !== null ? <TryError error={trial.error} /> : done !== null ? <Outcome key={done.n} done={done} stale={trial.stale} signature={signature} replyMax={data.limits.example_reply} onExample={onExample} /> : null}
            </div>
        </div>
    );
}

/** «Usar uno real»: los últimos que llegaron, con el texto de su publicación y su cuenta. */
function RealComments({ workspace, data, onPick }: { workspace: string; data: CommentAiPageData; onPick: (next: Partial<TryInput>) => void }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const list = useComments(workspace, { status: 'all', network: null, account: null }, open);
    const rows = (list.data?.pages[0]?.data ?? []).filter((c) => (c.body ?? '').trim() !== '').slice(0, REAL);
    return (
        <DropdownMenu open={open} onOpenChange={setOpen}>
            <DropdownMenuTrigger asChild>
                <Button type="button" size="sm" variant="ghost" className="igr:text-primary">
                    {t('comments.ai.try.real')}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-72">
                {rows.map((c) => (
                    <DropdownMenuItem
                        key={c.id}
                        onSelect={() => {
                            const found = data.accounts.find((a) => a.id === c.account?.id);
                            onPick({ comment: (c.body ?? '').slice(0, TEXT_MAX), post: (c.post?.text ?? '').slice(0, TEXT_MAX), ...(found ? { account: found.id, network: found.network } : {}) });
                        }}
                    >
                        <NetworkIcon network={c.network} />
                        <span className="igr:min-w-0 igr:truncate">{c.body}</span>
                    </DropdownMenuItem>
                ))}
                {rows.length === 0 ? <p className="igr:px-2 igr:py-1.5 igr:text-support igr:text-muted-foreground">{t(list.isPending ? 'common.loading' : blockedByError(list) ? 'comments.ai.try.realFailed' : 'comments.ai.try.realEmpty')}</p> : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function TryError({ error }: { error: unknown }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const reason = isApiError(error) ? (error.body as { reason?: unknown } | null)?.reason : undefined;
    const fix = typeof reason === 'string' ? aiUnavailableNotice(reason, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace')).action : null;
    return (
        <Callout
            tone="warning"
            action={
                fix ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${fix.to}`}>{t(fix.label)}</Link>
                    </Button>
                ) : null
            }
        >
            {errorMessage(error, t)}
        </Callout>
    );
}

const VERDICT = {
    success: { Icon: CircleCheck, icon: 'igr:text-success-icon' },
    ai: { Icon: Sparkles, icon: 'igr:text-ai-icon' },
    warning: { Icon: UserRound, icon: 'igr:text-warning-icon' },
    neutral: { Icon: CircleSlash, icon: 'igr:text-muted-foreground' },
} as const;

const INTENTS = ['price', 'buy', 'info', 'availability', 'praise', 'complaint', 'spam', 'other'];

/** Qué pasaría de verdad: primero la decisión, después lo que diría y de dónde sacó el dato. */
function Outcome({
    done,
    stale,
    signature,
    replyMax,
    onExample,
}: {
    done: NonNullable<Trial['done']>;
    stale: boolean;
    signature: string;
    replyMax: number;
    onExample: ((comment: string, reply: string) => void) | null;
}) {
    const { t, i18n } = useTranslation();
    const { result, comment } = done;
    const verdict = tryVerdict(result);
    const { Icon, icon } = VERDICT[verdict.tone];
    const intent = t(`comments.ai.actions.intents.${INTENTS.includes(result.intent) ? result.intent : 'other'}`);
    const sources = result.sources.map((s) => t(`comments.ai.try.source.${s.kind}`, { name: s.name ?? '' }));
    const note = 'igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground';
    return (
        <section aria-label={t('comments.ai.try.result')} className={cn('igr:space-y-3 igr:border-t igr:pt-4', stale && 'igr:opacity-70')}>
            {stale ? <p className="igr:text-caption igr:font-medium igr:text-foreground">{t('comments.ai.try.stale')}</p> : null}
            <div className="igr:flex igr:items-start igr:gap-2">
                <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', icon)} aria-hidden />
                <div className="igr:min-w-0">
                    <p className="igr:text-support igr:font-semibold">{t(`comments.ai.try.verdict.${verdict.key}`)}</p>
                    <p className="igr:text-support igr:text-muted-foreground">
                        {t('comments.ai.try.understood', { intent: `${intent.charAt(0).toLocaleLowerCase(i18n.language)}${intent.slice(1)}` })}
                        {result.topic ? ` ${t('comments.ai.try.topic', { topic: result.topic })}` : null}
                    </p>
                </div>
            </div>
            {result.public ? (
                <div className="igr:space-y-2">
                    <p className={note}>
                        <MessageCircle className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('comments.ai.try.public')}
                    </p>
                    <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                        <PublicReply comment={comment} reply={result.public} />
                    </div>
                </div>
            ) : null}
            {result.private ? (
                <div className="igr:space-y-2">
                    <p className={note}>
                        <Lock className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('comments.ai.try.private')}
                    </p>
                    <p className="igr:rounded-xl igr:rounded-tl-sm igr:bg-success-soft igr:px-3 igr:py-2 igr:text-support igr:break-words igr:whitespace-pre-line">{result.private}</p>
                </div>
            ) : null}
            {sources.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.try.sources', { list: new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(sources) })}</p> : null}
            {result.assumed ? (
                <p className={note}>
                    <Info className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t('comments.ai.try.assumed')}
                </p>
            ) : null}
            {onExample ? <Correct reply={withoutSignature(result.public ?? '', signature)} max={replyMax} onSave={(reply) => onExample(comment, reply)} /> : null}
        </section>
    );
}

/** «¿La responderías distinto?»: lo que escriba la persona queda como ejemplo, sin guardar todavía. */
function Correct({ reply, max, onSave }: { reply: string; max: number; onSave: (reply: string) => void }) {
    const { t } = useTranslation();
    const [text, setText] = useState<string | null>(null);
    const [kept, setKept] = useState(false);
    const box = useShown<HTMLDivElement>(text !== null);
    if (kept) {
        return (
            <p role="status" className="igr:flex igr:items-start igr:gap-1.5 igr:text-support">
                <CircleCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                {t('comments.ai.try.kept')}
            </p>
        );
    }
    if (text === null) {
        return (
            <Button type="button" size="sm" variant="outline" onClick={() => setText(reply)}>
                {t(reply === '' ? 'comments.ai.try.differEmpty' : 'comments.ai.try.differ')}
            </Button>
        );
    }
    return (
        <div ref={box} className="igr:scroll-mb-3 igr:space-y-2.5">
            <Field label={t('comments.ai.try.yours')}>{(field) => <Textarea {...field} rows={2} autoFocus className={GROWS} maxLength={max} value={text} onChange={(e) => setText(e.target.value)} />}</Field>
            <Button
                type="button"
                size="sm"
                disabled={text.trim() === ''}
                onClick={() => {
                    onSave(text.trim());
                    setKept(true);
                }}
            >
                {t('comments.ai.try.keep')}
            </Button>
        </div>
    );
}
