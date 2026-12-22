import { Bot, ChevronDown, KeyRound, RefreshCw, Sparkles, Trash2, Zap } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { GuideLinks } from '@/features/guides/GuideParts';
import { GuideHelpContext, useGuideHelp } from '@/features/guides/help';
import type { GuideFocus, GuideLinkKey } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAiSettings, useCheckAiKey, useConnectAiKey, useDisconnectAiKey, useSaveAiModels } from './api';
import {
    type AiProviderState,
    type AiSettingsData,
    type AiTier,
    type ChoiceDraft,
    type ModelsDraft,
    accessState,
    budgetPct,
    connectedProviders,
    draftFrom,
    effortsOf,
    featureOverrides,
    featuresOf,
    keyLooksWrong,
    keyProblem,
    parseChoiceValue,
    sameDraft,
    statusNotice,
    tierMissing,
    withValue,
} from './logic';
import { CalculatorCard, OwnPricesCard, OwnUsageCard } from './OwnUsage';

/**
 * Ajustes → IA (0.70.0): qué incluye la plataforma, la clave propia del negocio (Anthropic, OpenAI, Google Gemini u
 * OpenRouter) y qué modelo usa cada cosa con esa clave, y cómo conectar Claude u otro asistente por MCP.
 */
export function AiSettingsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useAiSettings(workspace.id);

    return (
        <div>
            <PageHeader title={t('aiSettings.title')} description={t('aiSettings.description')} icon={Sparkles} tone="violet" />
            {query.isError ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <div aria-busy className="igr:grid igr:gap-6">
                    <Skeleton className="igr:h-40 igr:rounded-xl" />
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                </div>
            ) : (
                <AiSettingsBody data={query.data} />
            )}
        </div>
    );
}

function AiSettingsBody({ data }: { data: AiSettingsData }) {
    const state = accessState(data.access);
    const hasKeys = connectedProviders(data.providers).length > 0;
    // 0.81.0: la guía de la clave propia, en la tarjeta de las claves; los errores de cada proveedor la abren en su problema.
    const guide = useGuideHelp('guides.connections.aiKey');
    return (
        <GuideHelpContext.Provider value={guide.help}>
            <div className="igr:grid igr:gap-6">
                <StatusNotice data={data} />
                {data.access.platform_pays ? <PlanCard data={data} /> : null}
                {state === 'mixed' || state === 'own_only' ? <KeysCard data={data} focus={guide.focus} /> : null}
                {/* Si lo guardado cambia (guardar, quitar una clave), la tarjeta vuelve a empezar con lo del servidor. */}
                {(state === 'mixed' || state === 'own_only') && hasKeys ? <ModelsCard key={JSON.stringify(draftFrom(data))} data={data} /> : null}
                {/* 0.71.0: lo que va del mes con la clave, los precios propios y la calculadora. */}
                {(state === 'mixed' || state === 'own_only') && (hasKeys || data.own_spent_usd > 0) ? <OwnUsageCard data={data} /> : null}
                {state === 'mixed' || state === 'own_only' ? <OwnPricesCard data={data} /> : null}
                {state === 'mixed' || state === 'own_only' ? <CalculatorCard /> : null}
                <McpCard data={data} />
            </div>
        </GuideHelpContext.Provider>
    );
}

function StatusNotice({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const notice = statusNotice(data);
    if (!notice) return null;
    return (
        <Callout
            tone={notice.tone}
            title={t(`aiSettings.status.${notice.key}.title`)}
            action={
                notice.key === 'plan' || notice.key === 'budget' ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/facturacion`}>{t('aiSettings.status.goPlan')}</Link>
                    </Button>
                ) : (notice.key === 'ownKey' || notice.key === 'off') && me.user.is_platform_admin ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/plataforma?pestana=ajustes&seccion=ai`}>{t('aiSettings.status.goPlatform')}</Link>
                    </Button>
                ) : null
            }
        >
            {t(`aiSettings.status.${notice.key}.body`)}
        </Callout>
    );
}

/* ------------------------------------------------------------------ lo que incluye el plan ------------------------------------------------------------------ */

function useModelName() {
    const { t, i18n } = useTranslation();
    return (id: string) => (i18n.exists(`platformSettings.ai.models.${id}.name`) ? t(`platformSettings.ai.models.${id}.name`) : id);
}

function useEffortName() {
    const { t, i18n } = useTranslation();
    return (effort: string | null) => (effort && i18n.exists(`platformSettings.ai.efforts.${effort}.name`) ? t(`platformSettings.ai.efforts.${effort}.name`) : effort);
}

function PlanCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const name = useModelName();
    const effort = useEffortName();
    const pct = budgetPct(data.platform.spent_usd, data.platform.budget_usd);
    const usd = (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', maximumFractionDigits: 2 }).format(v);
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('aiSettings.plan.title')}</CardTitle>
                <CardDescription>{t('aiSettings.plan.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4 igr:text-[13px]">
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {(['main', 'fast'] as const).map((tier) => {
                        const Icon = tier === 'main' ? Sparkles : Zap;
                        const value = data.platform[tier];
                        return (
                            <div key={tier} className="igr:rounded-lg igr:border igr:p-3">
                                <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                                    <Icon className="igr:size-4 igr:text-primary" aria-hidden />
                                    {t(`aiSettings.tiers.${tier}.title`)}
                                </p>
                                <p className="igr:mt-1">
                                    {name(value.model)}
                                    {value.effort ? <span className="igr:text-muted-foreground"> · {effort(value.effort)}</span> : null}
                                </p>
                                <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t(`aiSettings.tiers.${tier}.description`)}</p>
                            </div>
                        );
                    })}
                </div>
                {data.platform.budget_usd > 0 ? (
                    <div className="igr:space-y-1.5">
                        <p className="igr:flex igr:justify-between igr:gap-2">
                            <span>{t('aiSettings.plan.budget')}</span>
                            <span className="igr:tabular-nums">
                                {t('aiSettings.plan.spent', { spent: usd(data.platform.spent_usd), budget: usd(data.platform.budget_usd) })}
                            </span>
                        </p>
                        <Progress value={pct === null ? null : pct / 100} tone={pct !== null && pct >= 90 ? 'warning' : 'brand'} label={t('aiSettings.plan.budget')} />
                    </div>
                ) : null}
                {data.access.own_keys ? <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.plan.more')}</p> : null}
            </CardContent>
        </Card>
    );
}

/* ------------------------------------------------------------------ las claves ------------------------------------------------------------------ */

function KeysCard({ data, focus }: { data: AiSettingsData; focus: GuideFocus | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [connecting, setConnecting] = useState<AiProviderState | null>(null);
    const usd = (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', maximumFractionDigits: 2 }).format(v);
    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <KeyRound className="igr:size-4" aria-hidden />
                    {t('aiSettings.keys.title')}
                </CardTitle>
                <CardDescription>{t(data.access.platform_pays ? 'aiSettings.keys.descriptionMixed' : 'aiSettings.keys.descriptionOwn')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3">
                <ConnectionGuide card="aiKey" defaultOpen={connectedProviders(data.providers).length === 0} failing={data.providers.some((p) => p.error !== null)} focus={focus} />
                <ul className="igr:divide-y igr:rounded-lg igr:border">
                    {data.providers.map((p) => (
                        <ProviderRow key={p.key} provider={p} canManage={data.can_manage} onConnect={() => setConnecting(p)} />
                    ))}
                </ul>
                <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.keys.privacy')}</p>
                {data.own_spent_usd > 0 ? <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.keys.ownSpent', { amount: usd(data.own_spent_usd) })}</p> : null}
                <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.keys.costNote')}</p>
            </CardContent>
            {connecting ? <ConnectKeyDialog provider={connecting} onClose={() => setConnecting(null)} /> : null}
        </Card>
    );
}

function ProviderRow({ provider, canManage, onConnect }: { provider: AiProviderState; canManage: boolean; onConnect: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const check = useCheckAiKey(workspace.id);
    const disconnect = useDisconnectAiKey(workspace.id);
    const [confirm, setConfirm] = useState(false);

    return (
        <li className="igr:space-y-2 igr:p-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-[13px] igr:font-medium">
                        {provider.label}
                        {provider.connected ? (
                            provider.status === 'error' ? (
                                <Badge variant="destructive">{t('aiSettings.keys.statusError')}</Badge>
                            ) : (
                                <Badge variant="success">{t('aiSettings.keys.statusOk', { hint: provider.hint ?? '' })}</Badge>
                            )
                        ) : (
                            <Badge variant="outline">{t('aiSettings.keys.statusNone')}</Badge>
                        )}
                    </p>
                    <p className="igr:text-xs igr:text-muted-foreground">
                        {provider.connected
                            ? t('aiSettings.keys.models', { count: provider.models.length }) +
                              (provider.checked_at ? ` · ${t('aiSettings.keys.checked', { at: formatDateTime(provider.checked_at, workspace.locale) })}` : '')
                            : t(`aiSettings.providers.${provider.key}.help`)}
                    </p>
                </div>
                {canManage ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {provider.connected ? (
                            <>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    loading={check.isPending}
                                    onClick={() =>
                                        check.mutate(provider.key, {
                                            onSuccess: (r) => (r.ok ? toast.success(t('aiSettings.keys.checkOk')) : toast.error(t('aiSettings.keys.checkFailed'), r.message)),
                                            onError: (e) => toast.error(t('aiSettings.keys.checkFailed'), errorMessage(e, t)),
                                        })
                                    }
                                >
                                    <RefreshCw />
                                    {t('aiSettings.keys.check')}
                                </Button>
                                <Button size="sm" variant="outline" onClick={onConnect}>
                                    {t('aiSettings.keys.change')}
                                </Button>
                                <Button size="sm" variant="ghost" aria-label={t('aiSettings.keys.remove', { provider: provider.label })} onClick={() => setConfirm(true)}>
                                    <Trash2 />
                                </Button>
                            </>
                        ) : (
                            <Button size="sm" onClick={onConnect}>
                                {t('aiSettings.keys.connect')}
                            </Button>
                        )}
                    </div>
                ) : null}
            </div>
            {provider.error ? (
                <Callout tone="danger" title={provider.error.message}>
                    {provider.error.detail ? <span className="igr:break-words igr:font-mono igr:text-xs">{provider.error.detail}</span> : null}
                    <div className="igr:mt-2 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <GuideHelpButton problem={provider.error.code} always />
                    </div>
                </Callout>
            ) : null}
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                tone="danger"
                title={t('aiSettings.keys.removeTitle', { provider: provider.label })}
                description={t('aiSettings.keys.removeBody')}
                confirmLabel={t('aiSettings.keys.removeConfirm')}
                loading={disconnect.isPending}
                onConfirm={() =>
                    disconnect.mutate(provider.key, {
                        onSuccess: () => {
                            setConfirm(false);
                            toast.success(t('aiSettings.keys.removed', { provider: provider.label }));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </li>
    );
}

/** Dónde se crea la clave de cada proveedor y dónde se recarga el saldo (0.81.0). */
const KEY_LINKS: Record<AiProviderState['key'], readonly GuideLinkKey[]> = {
    anthropic: ['anthropicKeys', 'anthropicBilling'],
    openai: ['openaiKeys', 'openaiBilling'],
    gemini: ['geminiKeys'],
    openrouter: ['openrouterKeys', 'openrouterCredits'],
};

function ConnectKeyDialog({ provider, onClose }: { provider: AiProviderState; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectAiKey(workspace.id);
    const [key, setKey] = useState('');
    const [error, setError] = useState<string | null>(null);
    const id = useId();
    const problem = keyProblem(key);
    const looksWrong = problem === null && keyLooksWrong(provider.key, key);

    const submit = () => {
        if (problem !== null) {
            setError(t(`aiSettings.connect.problem.${problem}`));
            return;
        }
        setError(null);
        connect.mutate(
            { provider: provider.key, key: key.trim() },
            {
                onSuccess: () => {
                    toast.success(t('aiSettings.connect.done', { provider: provider.label }));
                    onClose();
                },
                onError: (e) => setError(isApiError(e) && e.fieldErrors.key ? e.fieldErrors.key : errorMessage(e, t)),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('aiSettings.connect.title', { provider: provider.label })}</DialogTitle>
                    <DialogDescription>{t(`aiSettings.providers.${provider.key}.where`)}</DialogDescription>
                </DialogHeader>
                <GuideLinks links={KEY_LINKS[provider.key]} />
                <form
                    className="igr:space-y-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <Label htmlFor={id}>{t('aiSettings.connect.key')}</Label>
                    <Input
                        id={id}
                        type="password"
                        autoComplete="off"
                        spellCheck={false}
                        value={key}
                        onChange={(e) => setKey(e.target.value)}
                        placeholder={t(`aiSettings.providers.${provider.key}.placeholder`)}
                        aria-invalid={error ? true : undefined}
                    />
                    {looksWrong ? <p className="igr:text-xs igr:text-warning">{t(`aiSettings.providers.${provider.key}.prefix`)}</p> : null}
                    <FieldError message={error ?? undefined} />
                    <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.connect.help')}</p>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={connect.isPending}>
                            {t('aiSettings.connect.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/* ------------------------------------------------------------------ qué modelo usa cada cosa ------------------------------------------------------------------ */

function ModelsCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAiModels(workspace.id);
    const initial = draftFrom(data);
    const [draft, setDraft] = useState<ModelsDraft>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [open, setOpen] = useState(featureOverrides(initial) > 0);
    const dirty = !sameDraft(draft, initial);

    const setTier = (tier: AiTier, value: ChoiceDraft) => setDraft((d) => ({ ...d, [tier]: value }));
    const setFeature = (key: string, value: ChoiceDraft) => setDraft((d) => ({ ...d, features: { ...d.features, [key]: value } }));

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('aiSettings.models.title')}</CardTitle>
                <CardDescription>{t('aiSettings.models.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4">
                <div className="igr:grid igr:gap-3 igr:lg:grid-cols-2">
                    {(['main', 'fast'] as const).map((tier) => (
                        <div key={tier} className="igr:space-y-2 igr:rounded-lg igr:border igr:p-3">
                            <div>
                                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-[13px] igr:font-medium">
                                    {tier === 'main' ? <Sparkles className="igr:size-4 igr:text-primary" aria-hidden /> : <Zap className="igr:size-4 igr:text-primary" aria-hidden />}
                                    {t(`aiSettings.tiers.${tier}.title`)}
                                </p>
                                <p className="igr:text-xs igr:text-muted-foreground">{t(`aiSettings.tiers.${tier}.description`)}</p>
                            </div>
                            <ChoiceFields
                                data={data}
                                idPrefix={`ai-${tier}`}
                                value={draft[tier]}
                                onChange={(v) => setTier(tier, v)}
                                empty={data.access.platform_pays ? 'platform' : 'none'}
                                platformLabel={data.platform[tier]}
                                error={errors[tier]}
                            />
                            {tierMissing(draft, tier, data.access.platform_pays) ? <p className="igr:text-xs igr:text-warning">{t('aiSettings.models.tierMissing')}</p> : null}
                        </div>
                    ))}
                </div>
                <div className="igr:rounded-lg igr:border">
                    <button
                        type="button"
                        className="igr:flex igr:w-full igr:items-center igr:justify-between igr:gap-2 igr:p-3 igr:text-left igr:text-[13px]"
                        aria-expanded={open}
                        onClick={() => setOpen((o) => !o)}
                    >
                        <span>
                            <span className="igr:font-medium">{t('aiSettings.models.advanced')}</span>
                            <span className="igr:block igr:text-xs igr:text-muted-foreground">
                                {featureOverrides(draft) > 0 ? t('aiSettings.models.overrides', { count: featureOverrides(draft) }) : t('aiSettings.models.advancedHelp')}
                            </span>
                        </span>
                        <ChevronDown className={cn('igr:size-4 igr:shrink-0 igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
                    </button>
                    {open ? (
                        <div className="igr:divide-y igr:border-t">
                            {(['main', 'fast'] as const).flatMap((tier) =>
                                featuresOf(data.features, tier).map((f) => (
                                    <div key={f.key} className="igr:grid igr:gap-2 igr:p-3 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
                                        <div className="igr:min-w-0 igr:text-[13px]">
                                            <p className="igr:font-medium">{t(`platformSettings.ai.features.${f.key}.name`, { defaultValue: f.key })}</p>
                                            <p className="igr:text-xs igr:text-muted-foreground">{t(`platformSettings.ai.features.${f.key}.help`, { defaultValue: '' })}</p>
                                            <EffectiveLine feature={f} />
                                        </div>
                                        <ChoiceFields
                                            data={data}
                                            idPrefix={`ai-f-${f.key}`}
                                            value={draft.features[f.key] ?? { value: '', effort: '' }}
                                            onChange={(v) => setFeature(f.key, v)}
                                            empty="group"
                                            platformLabel={f.platform}
                                            error={errors[`features.${f.key}`]}
                                        />
                                    </div>
                                )),
                            )}
                        </div>
                    ) : null}
                </div>
                {data.can_manage ? (
                    <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                        <Button variant="ghost" disabled={!dirty} onClick={() => setDraft(initial)}>
                            {t('aiSettings.models.discard')}
                        </Button>
                        <Button
                            disabled={!dirty}
                            loading={save.isPending}
                            onClick={() =>
                                save.mutate(draft, {
                                    onSuccess: () => {
                                        setErrors({});
                                        toast.success(t('aiSettings.models.saved'));
                                    },
                                    onError: (e) => {
                                        if (isApiError(e) && Object.keys(e.fieldErrors).length > 0) setErrors(e.fieldErrors);
                                        toast.error(errorMessage(e, t));
                                    },
                                })
                            }
                        >
                            {t('aiSettings.models.save')}
                        </Button>
                    </div>
                ) : (
                    <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.models.readOnly')}</p>
                )}
            </CardContent>
        </Card>
    );
}

function EffectiveLine({ feature }: { feature: AiSettingsData['features'][number] }) {
    const { t } = useTranslation();
    const name = useModelName();
    const effort = useEffortName();
    const e = feature.effective;
    if (!e) return <p className="igr:mt-1 igr:text-xs igr:text-warning">{t('aiSettings.models.noRoute')}</p>;
    return (
        <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">
            {t(e.own ? 'aiSettings.models.nowOwn' : 'aiSettings.models.nowPlatform', { model: name(e.model) })}
            {e.effort ? ` · ${effort(e.effort)}` : ''}
        </p>
    );
}

function ChoiceFields({
    data,
    idPrefix,
    value,
    onChange,
    empty,
    platformLabel,
    error,
}: {
    data: AiSettingsData;
    idPrefix: string;
    value: ChoiceDraft;
    onChange: (value: ChoiceDraft) => void;
    /** Qué dice la opción vacía: lo de la plataforma, «como su grupo» o «sin elegir». */
    empty: 'platform' | 'group' | 'none';
    platformLabel: { model: string; effort: string | null };
    error?: string;
}) {
    const { t } = useTranslation();
    const name = useModelName();
    const effortName = useEffortName();
    const parsed = parseChoiceValue(value.value);
    const efforts = parsed ? effortsOf(data, parsed.provider, parsed.model) : [];
    const disabled = !data.can_manage;
    const included = t('aiSettings.models.platformOption', { model: name(platformLabel.model), effort: effortName(platformLabel.effort) ?? '' });

    return (
        <div className="igr:space-y-1.5">
            <div className="igr:grid igr:gap-2 igr:sm:grid-cols-[minmax(0,1fr)_9rem]">
                <Select
                    id={`${idPrefix}-model`}
                    aria-label={t('aiSettings.models.model')}
                    value={value.value}
                    disabled={disabled}
                    onChange={(e) => onChange(withValue(data, value, e.target.value))}
                >
                    <option value="">{empty === 'platform' ? included : empty === 'group' ? t('aiSettings.models.asGroup') : t('aiSettings.models.none')}</option>
                    {empty === 'group' && data.access.platform_pays ? <option value="platform">{included}</option> : null}
                    {connectedProviders(data.providers).map((p) => (
                        <optgroup key={p.key} label={t('aiSettings.models.yourKey', { provider: p.label })}>
                            {p.models.map((m) => (
                                <option key={m} value={`${p.key}::${m}`}>
                                    {name(m)}
                                </option>
                            ))}
                        </optgroup>
                    ))}
                </Select>
                <Select
                    id={`${idPrefix}-effort`}
                    aria-label={t('aiSettings.models.effort')}
                    value={value.effort}
                    disabled={disabled || efforts.length === 0}
                    onChange={(e) => onChange({ ...value, effort: e.target.value })}
                >
                    <option value="">{t('aiSettings.models.effortDefault')}</option>
                    {efforts.map((e) => (
                        <option key={e} value={e}>
                            {effortName(e)}
                        </option>
                    ))}
                </Select>
            </div>
            {parsed && parsed.provider !== 'platform' && parsed.provider !== 'anthropic' && value.effort !== '' ? (
                <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.models.effortNote')}</p>
            ) : null}
            <FieldError message={error} />
        </div>
    );
}

/* ------------------------------------------------------------------ MCP ------------------------------------------------------------------ */

function McpCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Bot className="igr:size-4" aria-hidden />
                    {t('aiSettings.mcp.title')}
                    {!data.mcp.in_plan ? <Badge variant="warning">{t('aiSettings.mcp.notInPlan')}</Badge> : null}
                </CardTitle>
                <CardDescription>{t('aiSettings.mcp.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3 igr:text-[13px]">
                <ul className="igr:list-disc igr:space-y-1 igr:pl-5 igr:text-muted-foreground">
                    <li>{t('aiSettings.mcp.can1')}</li>
                    <li>{t('aiSettings.mcp.can2')}</li>
                    <li>{t('aiSettings.mcp.can3')}</li>
                </ul>
                <CopyField label={t('aiSettings.mcp.url')} value={data.mcp.url} mono />
                <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.mcp.billing')}</p>
                {data.mcp.can_connect ? (
                    <div>
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/integraciones?tab=mcp`}>{t('aiSettings.mcp.howTo')}</Link>
                        </Button>
                    </div>
                ) : (
                    <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.mcp.askAdmin')}</p>
                )}
            </CardContent>
        </Card>
    );
}

