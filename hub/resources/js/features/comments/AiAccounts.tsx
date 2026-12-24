import { CircleAlert, Info } from 'lucide-react';
import { type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Field } from '@/components/ui/field';
import { Fold } from '@/components/ui/fold';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { TOUCH_LINE, TOUCH_TALL } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { AI_INTENTS, AI_MODES, aiBodyFrom, type AiFormProblem, type AiMode, aiSummary, type CommentAiForm, toggleIntent } from './ai';
import { type CommentAiPageLimits, GROWS, type PageAccount, turnOn } from './aiPage';
import { NetworkIcon } from './NetworkIcon';

/**
 * «Tus cuentas»: dónde atiende la IA los comentarios nuevos. El interruptor va a la vista y lo que hace en cada una (en público, por
 * privado, con el spam y lo especial de esa cuenta), plegado detrás de su resumen. Apagada no hay nada que elegir.
 */
export function AiAccounts({
    accounts,
    forms,
    limits,
    problems,
    tried,
    opened,
    onChange,
    onOpen,
}: {
    accounts: PageAccount[];
    forms: Record<string, CommentAiForm>;
    limits: CommentAiPageLimits;
    problems: Record<string, AiFormProblem[]>;
    /** Ya intentó guardar: también se dice lo que falta elegir, no solo lo que se pasó del tope. */
    tried: boolean;
    /** Las cuentas que se muestran abiertas. */
    opened: string[];
    onChange: (id: string, form: CommentAiForm) => void;
    onOpen: (id: string) => void;
}) {
    const { t } = useTranslation();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('comments.ai.account.title')} description={t('comments.ai.account.description')} />
            <ul className={CARD_ROWS}>
                {accounts.map((account) => {
                    const form = forms[account.id];
                    if (form === undefined) return null;
                    const wrong = (problems[account.id] ?? []).filter((p) => tried || (p !== 'nothing' && p !== 'noCases'));
                    return (
                        <li key={account.id} id={`cuenta-${account.id}`} className="igr:scroll-mt-4" data-testid="ai-account">
                            <div className={CARD_ROW}>
                                <NetworkIcon network={account.network} className="igr:size-5" />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-body igr:font-medium igr:break-words">{account.name}</p>
                                    <p className="igr:text-support igr:text-muted-foreground">{t(form.enabled ? 'comments.ai.on' : 'comments.ai.account.off')}</p>
                                </div>
                                <Switch
                                    checked={form.enabled}
                                    aria-label={t('comments.ai.account.enable', { name: account.name })}
                                    onCheckedChange={(enabled) => {
                                        if (enabled) onOpen(account.id);
                                        onChange(account.id, turnOn(form, enabled));
                                    }}
                                />
                            </div>
                            <AccountNotice account={account} on={form.enabled} />
                            {form.enabled ? (
                                <Fold label={t('comments.ai.account.what')} hint={aiSummary(aiBodyFrom(form)).map((key) => t(`comments.ai.summary.${key}`)).join(' · ')} defaultOpen={opened.includes(account.id) || wrong.length > 0}>
                                    <AccountForm account={account} form={form} limits={limits} wrong={wrong} onChange={(next) => onChange(account.id, { ...form, ...next })} />
                                </Fold>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

/** Por qué no le llegan los comentarios a la IA, con dónde se arregla. */
function AccountNotice({ account, on }: { account: PageAccount; on: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const line = 'igr:-mt-1 igr:flex igr:items-start igr:gap-1.5 igr:px-4 igr:pb-3 igr:text-support igr:sm:px-5';
    const link = cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE);
    const failing = !account.active ? 'broken' : on && account.settings.enabled && account.comments_since === null ? 'notArriving' : null;
    if (failing !== null) {
        return (
            <p className={line}>
                <CircleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                <span>
                    {t(`comments.ai.account.${failing}`)}{' '}
                    <Link to={`/w/${workspace.id}/${failing === 'broken' ? `conexiones?tarjeta=${account.network === 'linkedin' ? 'linkedin' : 'meta'}` : 'comentarios'}`} className={link}>
                        {t(`comments.ai.account.${failing}Go`)}
                    </Link>
                </span>
            </p>
        );
    }
    if (!on || account.comments_since !== null) return null;
    return (
        <p className={cn(line, 'igr:text-muted-foreground')}>
            <Info className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
            {t('comments.ai.account.willArrive')}
        </p>
    );
}

function AccountForm({
    account,
    form,
    limits,
    wrong,
    onChange,
}: {
    account: PageAccount;
    form: CommentAiForm;
    limits: CommentAiPageLimits;
    wrong: AiFormProblem[];
    onChange: (next: Partial<CommentAiForm>) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { supports, stats } = account;
    const network = t(`comments.networks.${account.network}`);
    const modes = AI_MODES.map((m) => ({ value: m, label: t(`comments.ai.account.modes.${m}`) }));
    const problem = (list: AiFormProblem[]) => {
        const found = list.find((p) => wrong.includes(p));
        return found ? t(`comments.ai.account.problem.${found}`, { max: found === 'instructionsTooLong' ? limits.instructions : limits.keywords, chars: limits.keyword }) : undefined;
    };

    return (
        <div className="igr:space-y-4 igr:px-4 igr:pb-5 igr:sm:px-5">
            <div className="igr:divide-y igr:border-y">
                <ModeRow title={t('comments.ai.account.publicTitle')} help={t('comments.ai.account.publicHelp')} mode={form.public}>
                    <SegmentedControl size="sm" label={t('comments.ai.account.publicTitle')} value={form.public} onChange={(v: AiMode) => onChange({ public: v })} options={modes} />
                </ModeRow>
                {supports.private ? (
                    <div>
                        <ModeRow title={t('comments.ai.account.privateTitle')} help={t('comments.ai.account.privateHelp', { days: limits.reply_days })} mode={form.private}>
                            <SegmentedControl size="sm" label={t('comments.ai.account.privateTitle')} value={form.private} onChange={(v: AiMode) => onChange({ private: v })} options={modes} />
                        </ModeRow>
                        {form.private !== 'off' ? (
                            <fieldset className="igr:space-y-3 igr:pb-4">
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('comments.ai.account.scopeLabel')}</legend>
                                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                    {(['interest', 'some'] as const).map((s) => (
                                        <ChoiceCard
                                            key={s}
                                            size="sm"
                                            name={`cai-scope-${account.id}`}
                                            value={s}
                                            checked={form.private_scope === s}
                                            onChange={() => onChange({ private_scope: s })}
                                            title={t(`comments.ai.account.scope.${s}.title`)}
                                            description={t(`comments.ai.account.scope.${s}.description`)}
                                        />
                                    ))}
                                </div>
                                {form.private_scope === 'some' ? (
                                    <div className="igr:space-y-3">
                                        <fieldset className="igr:grid igr:gap-x-4 igr:gap-y-2 igr:sm:grid-cols-2">
                                            <legend className="igr:sr-only">{t('comments.ai.account.intentsLabel')}</legend>
                                            {AI_INTENTS.map((intent) => (
                                                <label key={intent} className={cn('igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:text-support', TOUCH_TALL)}>
                                                    <Checkbox checked={form.private_intents.includes(intent)} onChange={() => onChange({ private_intents: toggleIntent(form.private_intents, intent) })} />
                                                    {t(`comments.ai.actions.intents.${intent}`)}
                                                </label>
                                            ))}
                                        </fieldset>
                                        <Field label={t('comments.ai.account.keywords')} hint={t('comments.ai.account.keywordsHelp', { max: limits.keywords })} error={problem(['noCases', 'tooManyKeywords', 'keywordTooLong'])}>
                                            {(field) => <Input {...field} value={form.keywords} placeholder={t('comments.ai.account.keywordsExample')} onChange={(e) => onChange({ keywords: e.target.value })} />}
                                        </Field>
                                    </div>
                                ) : null}
                            </fieldset>
                        ) : null}
                    </div>
                ) : null}
                {supports.hide ? (
                    <div className="igr:py-3.5">
                        <Switch size="sm" checked={form.hide_spam} onCheckedChange={(hide_spam) => onChange({ hide_spam })} label={t('comments.ai.account.spam')} description={t('comments.ai.account.spamHelp', { network })} />
                    </div>
                ) : null}
            </div>
            {wrong.includes('nothing') ? <FieldError message={t(`comments.ai.account.problem.${supports.private || supports.hide ? 'nothing' : 'nothingPublic'}`)} /> : null}
            {supports.private || supports.hide ? null : <p className="igr:text-support igr:text-muted-foreground">{t('comments.ai.account.publicOnly', { network })}</p>}

            <Field label={t('comments.ai.account.instructions')} optional hint={t('comments.ai.account.instructionsHelp')} error={problem(['instructionsTooLong'])}>
                {(field) => <Textarea {...field} rows={3} className={cn(GROWS, 'igr:min-h-20')} value={form.instructions} placeholder={t('comments.ai.account.instructionsExample')} onChange={(e) => onChange({ instructions: e.target.value })} />}
            </Field>

            <div className="igr:space-y-1 igr:text-caption igr:text-muted-foreground">
                {stats.public + stats.private + stats.hidden > 0 ? (
                    <p className="igr:tabular-nums">
                        {t('comments.ai.stats', {
                            days: stats.days,
                            public: formatNumber(stats.public, workspace.locale),
                            private: formatNumber(stats.private, workspace.locale),
                            hidden: formatNumber(stats.hidden, workspace.locale),
                        })}
                    </p>
                ) : null}
                <p>{t('comments.ai.account.perHour', { perHour: limits.per_hour })}</p>
            </div>
        </div>
    );
}

/** «Responder en público» o «Escribir por privado»: el título, qué hace el modo elegido y el selector. */
function ModeRow({ title, help, mode, children }: { title: string; help: string; mode: AiMode; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:flex-col igr:gap-2.5 igr:py-3.5 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between igr:sm:gap-4">
            <div className="igr:min-w-0">
                <p className="igr:text-body igr:font-medium">{title}</p>
                <p className="igr:text-support igr:text-muted-foreground">{mode === 'off' ? help : t(`comments.ai.account.modeHelp.${mode}`)}</p>
            </div>
            <div className="igr:shrink-0">{children}</div>
        </div>
    );
}
