import { Plus, Trash2 } from 'lucide-react';
import { type ReactNode, type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import type { ChannelAccount } from '../api';
import {
    bodyFrom,
    type CommentRepliesData,
    type CommentRepliesForm,
    formFrom,
    matchKeyword,
    needsRule,
    ruleProblems,
    rulesFrom,
    useCommentReplies,
    useSaveCommentReplies,
} from '../commentReplies';
import { fieldError } from '../shared';

/* Comentarios de Instagram y Facebook al chat (0.32.0, C12): las palabras y el mensaje privado de una cuenta. Se monta al abrirse. */

export default function CommentRepliesDialog({ account, onClose }: { account: ChannelAccount | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCommentReplies(workspace.id, account?.id ?? null);
    const data = query.data?.data;

    return (
        <Dialog open={account !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('channels.commentReplies.title', { name: account?.display_name ?? '' })}</DialogTitle>
                    <DialogDescription>{t(`channels.commentReplies.description.${data?.network ?? (account?.channel === 'instagram' ? 'instagram' : 'facebook')}`)}</DialogDescription>
                </DialogHeader>
                {query.isPending ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-10" />
                        <Skeleton className="igr:h-32" />
                    </div>
                ) : blockedByError(query) || !data || !account ? (
                    <Callout tone="danger" title={t('channels.commentReplies.loadFailed')}>
                        {isApiError(query.error) ? (query.error.fieldErrors.account ?? query.error.message) : null}
                    </Callout>
                ) : (
                    <RulesForm key={account.id} account={account} data={data} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function RulesForm({ account, data, onClose }: { account: ChannelAccount; data: CommentRepliesData; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveCommentReplies(workspace.id, account.id);
    const [form, setForm] = useState<CommentRepliesForm>(() => formFrom(data));
    const [tried, setTried] = useState(false);
    const [sample, setSample] = useState('');
    const limits = data.limits;
    const problems = ruleProblems(form, limits);
    const missing = needsRule(form);
    const rules = rulesFrom(form);
    const hit = sample.trim() === '' ? null : matchKeyword(sample, rules);
    const setRule = (i: number, key: 'keywords' | 'message', value: string) => setForm((f) => ({ ...f, rules: f.rules.map((r, j) => (j === i ? { ...r, [key]: value } : r)) }));

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        setTried(true);
        if (missing || Object.keys(problems).length > 0) return;
        save.mutate(bodyFrom(form), {
            onSuccess: (res) => {
                if (res.data.subscription_error) toast.info(t('channels.commentReplies.subscriptionFailed'), res.data.subscription_error);
                else toast.success(t('channels.commentReplies.saved'));
                onClose();
            },
        });
    };

    return (
        <form onSubmit={submit} className="igr:space-y-4" noValidate>
            <Switch checked={form.enabled} onCheckedChange={(enabled) => setForm((f) => ({ ...f, enabled }))} label={t('channels.commentReplies.enabled')} description={t('channels.commentReplies.enabledHelp')} />

            {data.stats.sent > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('channels.commentReplies.stats', { days: data.stats.days, sent: data.stats.sent, replied: data.stats.replied })}</p> : null}
            {data.last_error ? (
                <Callout tone="warning" title={t('channels.commentReplies.lastError')}>
                    {data.last_error.message}
                </Callout>
            ) : null}

            <div className="igr:space-y-3">
                {form.rules.map((rule, i) => {
                    const problem = problems[i];
                    return (
                        <div key={`rule-${i}`} role="group" aria-label={t('channels.commentReplies.rule', { n: i + 1 })} className={form.rules.length > 1 ? 'igr:space-y-3 igr:rounded-xl igr:bg-muted/60 igr:p-3.5' : 'igr:space-y-3'}>
                            {/* Con una sola regla no hay nada que numerar ni que separar (0.84.0, guía v5). */}
                            {form.rules.length > 1 ? (
                                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                    <p className="igr:text-support igr:font-semibold">{t('channels.commentReplies.rule', { n: i + 1 })}</p>
                                    <Button type="button" size="icon" variant="ghost" aria-label={t('channels.commentReplies.removeRule', { n: i + 1 })} onClick={() => setForm((f) => ({ ...f, rules: f.rules.filter((_, j) => j !== i) }))}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                </div>
                            ) : null}
                            <Field id={`cr-keywords-${i}`} label={t('channels.commentReplies.keywords')} help={t('channels.commentReplies.keywordsHelp', { max: limits.keywords })}>
                                <Input id={`cr-keywords-${i}`} value={rule.keywords} placeholder={t('channels.commentReplies.keywordsExample')} onChange={(e) => setRule(i, 'keywords', e.target.value)} />
                            </Field>
                            <Field
                                id={`cr-message-${i}`}
                                label={t('channels.commentReplies.message')}
                                help={t('channels.commentReplies.messageHelp')}
                                count={rule.message.trim().length}
                                max={limits.message}
                                error={problem && (tried || problem === 'messageTooLong' || problem === 'keywordTooLong' || problem === 'tooManyKeywords') ? t(`channels.commentReplies.problem.${problem}`, { max: limits.keywords, chars: limits.keyword }) : fieldError(save.error, `rules.${i}.message`)}
                            >
                                <Textarea id={`cr-message-${i}`} rows={3} value={rule.message} placeholder={t('channels.commentReplies.messageExample')} onChange={(e) => setRule(i, 'message', e.target.value)} />
                            </Field>
                        </div>
                    );
                })}
                {form.rules.length < limits.rules ? (
                    <Button type="button" size="sm" variant="outline" onClick={() => setForm((f) => ({ ...f, rules: [...f.rules, { keywords: '', message: '' }] }))}>
                        <Plus aria-hidden />
                        {t('channels.commentReplies.addRule')}
                    </Button>
                ) : null}
                {tried && missing ? <p className="igr:text-caption igr:text-destructive">{t('channels.commentReplies.problem.noRules')}</p> : null}
                {fieldError(save.error, 'rules') ? <p className="igr:text-caption igr:text-destructive">{fieldError(save.error, 'rules')}</p> : null}
            </div>

            <div className="igr:space-y-1.5 igr:border-t igr:pt-4">
                <Label htmlFor="cr-sample">{t('channels.commentReplies.try')}</Label>
                <Input id="cr-sample" value={sample} placeholder={t('channels.commentReplies.tryExample')} onChange={(e) => setSample(e.target.value)} />
                {sample.trim() !== '' ? (
                    <p className="igr:text-caption" role="status">
                        {hit ? t('channels.commentReplies.tryHit', { n: hit.rule + 1, keyword: hit.keyword }) : t('channels.commentReplies.tryMiss')}
                    </p>
                ) : null}
            </div>

            <p className="igr:text-caption igr:text-muted-foreground">{t('channels.commentReplies.rules', { days: limits.reply_days, hours: limits.per_person_hours })}</p>

            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending}>
                    {t('channels.commentReplies.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

function Field({ id, label, help, count, max, error, children }: { id: string; label: string; help?: string; count?: number; max?: number; error?: string | undefined; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-1.5">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <Label htmlFor={id}>{label}</Label>
                {max !== undefined && count !== undefined ? (
                    <span className={count > max ? 'igr:text-caption igr:text-destructive igr:tabular-nums' : 'igr:text-caption igr:text-muted-foreground igr:tabular-nums'}>
                        {t('channels.commentReplies.count', { count, max })}
                    </span>
                ) : null}
            </div>
            {children}
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
            <FieldError message={error} />
        </div>
    );
}
