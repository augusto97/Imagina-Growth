import { Lock, MessageCircle, ShieldCheck, Sparkles } from 'lucide-react';
import { type ReactNode, type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { isApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { errorMessage } from '@/features/contacts/errors';
import { toast } from '@/stores/toast';
import {
    AI_INTENTS,
    AI_MODES,
    aiBodyFrom,
    aiFormFrom,
    aiFormProblems,
    type AiMode,
    type CommentAiData,
    type CommentAiForm,
    toggleIntent,
    useCommentAi,
    useSaveCommentAi,
} from './ai';
import type { CommentNetwork } from './logic';

/**
 * La IA en los comentarios (0.65.0): los ajustes de una página de Facebook o una cuenta de Instagram. Se abre desde el
 * panel de Comentarios y desde el menú de la cuenta en Conexiones; se monta al abrirse.
 *
 * Desde la 0.66.0 también la página de LinkedIn: sin «Escribir por privado» ni «Ocultar el spam», que LinkedIn no deja
 * (`supports` de la respuesta).
 */
export interface CommentAiAccount {
    id: string;
    name: string;
    network: CommentNetwork;
}

export default function CommentAiDialog({ account, onClose }: { account: CommentAiAccount | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCommentAi(workspace.id, account?.id ?? null);
    const data = query.data?.data;

    return (
        <Dialog open={account !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('comments.ai.dialog.title', { name: account?.name ?? '' })}</DialogTitle>
                    <DialogDescription>{t(`comments.ai.dialog.description.${data?.network ?? account?.network ?? 'facebook'}`)}</DialogDescription>
                </DialogHeader>
                {query.isPending ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-10" />
                        <Skeleton className="igr:h-28" />
                        <Skeleton className="igr:h-28" />
                    </div>
                ) : query.isError || !data || !account ? (
                    <Callout tone="danger" title={t('comments.ai.loadFailed')}>
                        {isApiError(query.error) ? (query.error.fieldErrors.account ?? query.error.message) : null}
                    </Callout>
                ) : (
                    <AiForm key={account.id} account={account} data={data} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function AiForm({ account, data, onClose }: { account: CommentAiAccount; data: CommentAiData; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveCommentAi(workspace.id, account.id);
    const [form, setForm] = useState<CommentAiForm>(() => aiFormFrom(data.settings));
    const [tried, setTried] = useState(false);
    const limits = data.limits;
    const problems = aiFormProblems(form, limits);
    const set = (next: Partial<CommentAiForm>) => setForm((f) => ({ ...f, ...next }));
    const network = t(`comments.networks.${data.network}`);
    const modeOptions = AI_MODES.map((m) => ({ value: m, label: t(`comments.ai.dialog.modes.${m}`) }));
    const hasStats = data.stats.public + data.stats.private + data.stats.hidden > 0;
    const show = (p: (typeof problems)[number]) => problems.includes(p) && (tried || p !== 'nothing');
    const canPrivate = data.supports?.private !== false;
    const canHide = data.supports?.hide !== false;

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        setTried(true);
        if (problems.length > 0) return;
        save.mutate(aiBodyFrom(form), {
            onSuccess: (res) => {
                if (res.data.subscription_error) toast.info(t('comments.ai.dialog.subscriptionFailed'), res.data.subscription_error);
                else toast.success(t(res.data.settings.enabled ? 'comments.ai.dialog.saved' : 'comments.ai.dialog.savedOff'));
                onClose();
            },
            // Los errores de un campo se ven junto a él; los demás, en un aviso.
            onError: (e) => {
                if (!isApiError(e) || (!e.fieldErrors.public && !e.fieldErrors.instructions)) toast.error(errorMessage(e, t));
            },
        });
    };

    return (
        <form onSubmit={submit} className="igr:space-y-4" noValidate>
            {data.ai_unavailable ? (
                <Callout tone="warning" title={t(`comments.ai.unavailable.${data.ai_unavailable}`)} />
            ) : null}
            <Switch checked={form.enabled} onCheckedChange={(enabled) => set({ enabled })} label={t('comments.ai.dialog.enabled')} description={t('comments.ai.dialog.enabledHelp')} />
            {hasStats ? (
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {t('comments.ai.stats', {
                        days: data.stats.days,
                        public: formatNumber(data.stats.public, workspace.locale),
                        private: formatNumber(data.stats.private, workspace.locale),
                        hidden: formatNumber(data.stats.hidden, workspace.locale),
                    })}
                </p>
            ) : null}

            <fieldset disabled={!form.enabled} className={cn('igr:space-y-3 igr:transition-opacity', !form.enabled && 'igr:opacity-55')}>
                <ModeRow icon={MessageCircle} title={t('comments.ai.dialog.publicTitle')} help={t('comments.ai.dialog.publicHelp')} mode={form.public}>
                    <SegmentedControl size="sm" label={t('comments.ai.dialog.publicTitle')} value={form.public} onChange={(v: AiMode) => set({ public: v })} options={modeOptions} />
                </ModeRow>

                {canPrivate ? (
                    <ModeRow icon={Lock} title={t('comments.ai.dialog.privateTitle')} help={t('comments.ai.dialog.privateHelp', { days: limits.reply_days })} mode={form.private}>
                        <SegmentedControl size="sm" label={t('comments.ai.dialog.privateTitle')} value={form.private} onChange={(v: AiMode) => set({ private: v })} options={modeOptions} />
                    </ModeRow>
                ) : null}
                {canPrivate && form.private !== 'off' ? (
                    <fieldset className="igr:space-y-3 igr:rounded-xl igr:bg-muted/50 igr:p-3.5">
                        <legend className="igr:sr-only">{t('comments.ai.dialog.scopeLabel')}</legend>
                        <p className="igr:text-[13px] igr:font-semibold" aria-hidden>
                            {t('comments.ai.dialog.scopeLabel')}
                        </p>
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                            {(['interest', 'some'] as const).map((s) => (
                                <ChoiceCard
                                    key={s}
                                    size="sm"
                                    name={`cai-scope-${account.id}`}
                                    value={s}
                                    checked={form.private_scope === s}
                                    onChange={() => set({ private_scope: s })}
                                    title={t(`comments.ai.dialog.scope.${s}.title`)}
                                    description={t(`comments.ai.dialog.scope.${s}.description`)}
                                />
                            ))}
                        </div>
                        {form.private_scope === 'some' ? (
                            <div className="igr:space-y-3">
                                <fieldset className="igr:grid igr:gap-1.5 igr:sm:grid-cols-2">
                                    <legend className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('comments.ai.dialog.intentsLabel')}</legend>
                                    {AI_INTENTS.filter((i) => data.intents.includes(i)).map((intent) => (
                                        <label key={intent} className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:rounded-lg igr:bg-card igr:px-2.5 igr:py-2 igr:text-[13px] igr:shadow-xs">
                                            <Checkbox checked={form.private_intents.includes(intent)} onChange={() => set({ private_intents: toggleIntent(form.private_intents, intent) })} />
                                            {t(`comments.ai.dialog.intents.${intent}`)}
                                        </label>
                                    ))}
                                </fieldset>
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor={`cai-keywords-${account.id}`}>{t('comments.ai.dialog.keywords')}</Label>
                                    <Input id={`cai-keywords-${account.id}`} value={form.keywords} placeholder={t('comments.ai.dialog.keywordsExample')} onChange={(e) => set({ keywords: e.target.value })} />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.dialog.keywordsHelp', { max: limits.keywords })}</p>
                                    <FieldError
                                        message={
                                            show('noCases')
                                                ? t('comments.ai.dialog.problem.noCases')
                                                : show('tooManyKeywords')
                                                  ? t('comments.ai.dialog.problem.tooManyKeywords', { max: limits.keywords })
                                                  : show('keywordTooLong')
                                                    ? t('comments.ai.dialog.problem.keywordTooLong', { chars: limits.keyword })
                                                    : undefined
                                        }
                                    />
                                </div>
                            </div>
                        ) : null}
                    </fieldset>
                ) : null}

                {canHide ? (
                    <div className="igr:rounded-xl igr:border igr:p-3.5">
                        <Switch size="sm" checked={form.hide_spam} onCheckedChange={(hide_spam) => set({ hide_spam })} label={t('comments.ai.dialog.spam')} description={t('comments.ai.dialog.spamHelp', { network })} />
                    </div>
                ) : null}
                {!canPrivate && !canHide ? (
                    <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-caption igr:text-muted-foreground" data-testid="ai-public-only">
                        <MessageCircle className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('comments.ai.dialog.publicOnly', { network })}
                    </p>
                ) : null}

                <div className="igr:space-y-1.5">
                    <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                        <Label htmlFor={`cai-instructions-${account.id}`}>{t('comments.ai.dialog.instructions')}</Label>
                        <span className={cn('igr:text-caption igr:tabular-nums', form.instructions.trim().length > limits.instructions ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                            {t('comments.ai.dialog.count', { count: form.instructions.trim().length, max: limits.instructions })}
                        </span>
                    </div>
                    <Textarea id={`cai-instructions-${account.id}`} rows={3} value={form.instructions} placeholder={t('comments.ai.dialog.instructionsExample')} onChange={(e) => set({ instructions: e.target.value })} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.dialog.instructionsHelp')}</p>
                    <FieldError message={show('instructionsTooLong') ? t('comments.ai.dialog.problem.instructionsTooLong', { max: limits.instructions }) : (save.error && isApiError(save.error) ? save.error.fieldErrors.instructions : undefined)} />
                </div>
            </fieldset>

            {show('nothing') || (save.error && isApiError(save.error) && save.error.fieldErrors.public) ? (
                <p className="igr:text-caption igr:text-destructive" role="alert">
                    {show('nothing') ? t(canPrivate ? 'comments.ai.dialog.problem.nothing' : 'comments.ai.dialog.problem.nothingPublic') : isApiError(save.error) ? save.error.fieldErrors.public : null}
                </p>
            ) : null}

            <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-caption igr:text-muted-foreground">
                <ShieldCheck className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-success" aria-hidden />
                {t('comments.ai.dialog.always', { perHour: limits.per_hour })}
            </p>

            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending}>
                    <Sparkles />
                    {t('comments.ai.dialog.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/** Una fila «Responder en público» o «Escribir por privado»: el título, qué hace el modo elegido y el selector. */
function ModeRow({ icon: Icon, title, help, mode, children }: { icon: typeof Lock; title: string; help: string; mode: AiMode; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:p-3.5 igr:sm:flex-row igr:sm:items-center">
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:items-start igr:gap-2.5">
                <span className="igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-lg igr:bg-brand-soft igr:text-brand-soft-foreground" aria-hidden>
                    <Icon className="igr:size-4" />
                </span>
                <div className="igr:min-w-0">
                    <p className="igr:text-[13px] igr:font-semibold">{title}</p>
                    <p className="igr:text-caption igr:text-muted-foreground">{mode === 'off' ? help : t(`comments.ai.dialog.modeHelp.${mode}`)}</p>
                </div>
            </div>
            <div className="igr:shrink-0">{children}</div>
        </div>
    );
}
