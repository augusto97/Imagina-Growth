import { ArrowRight, Calculator, Pencil, Plus, Receipt, Trash2 } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { type Consumption, closingState, projectFactor, useConsumption } from '@/features/consumption/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAiPrices, useRemoveAiPrice, useSaveAiPrice } from './api';
import type { AiSettingsData } from './logic';
import { OwnBudget } from './OwnBudget';
import {
    ALL_SCOPE,
    type AiPricesData,
    type OwnPrice,
    type Price,
    type PriceDraft,
    type PriceProblem,
    type PricedProvider,
    PRICED_PROVIDERS,
    calcScopes,
    calculate,
    canAddPrice,
    catalogGroups,
    compareModels,
    defaultModel,
    effectivePrice,
    hasOwnUsage,
    isPriced,
    manualTokens,
    modelSuggestions,
    parsePriceId,
    priceDraft,
    priceId,
    priceProblem,
    priceState,
    tokenTotal,
    usdDigits,
    usedModels,
} from './usage';

/*
 * Ajustes → IA, lo de la clave del negocio (0.71.0, modulos.md M21): cuánto va del mes con su clave (por proveedor y
 * modelo, con el precio con que se calcula), los precios propios de OpenAI y Gemini y la calculadora. Lo de la clave lo
 * cobra su proveedor en su cuenta; aquí se ve para que no lo tome por sorpresa.
 */

function useUsd() {
    const { workspace } = useWorkspace();
    return (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', minimumFractionDigits: usdDigits(v), maximumFractionDigits: usdDigits(v) }).format(v);
}

/** Un precio por millón de tokens: «$1,25 / $10» (entrada / salida). */
function usePerMillion() {
    const { workspace } = useWorkspace();
    const f = (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', minimumFractionDigits: 0, maximumFractionDigits: 4 }).format(v);
    return (p: Price) => `${f(p.input)} / ${f(p.output)}`;
}

function useModelLabel() {
    const { t, i18n } = useTranslation();
    return (id: string) => (i18n.exists(`platformSettings.ai.models.${id}.name`) ? t(`platformSettings.ai.models.${id}.name`) : id);
}

/** Lo que va del mes con la clave del negocio. */
export function OwnUsageCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const consumption = useConsumption(workspace.id, null);
    const prices = useAiPrices(workspace.id);
    const usd = useUsd();
    const perMillion = usePerMillion();
    const modelLabel = useModelLabel();
    const [editing, setEditing] = useState<PriceDraft | null>(null);

    const own = consumption.data?.ai.own;
    const closing = consumption.data ? closingState(own?.projected_usd ?? null, consumption.data.current) : 'early';
    const edit = (provider: PricedProvider, model: string) => {
        const p = prices.data;
        const mine = p?.own.find((o) => o.provider === provider && o.model === model) ?? null;
        const list = p?.catalog.find((c) => c.provider === provider && c.model === model) ?? null;
        setEditing(priceDraft(provider, model, mine, list));
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Receipt className="igr:size-4" aria-hidden />
                    {t('aiSettings.usage.title')}
                </CardTitle>
                <CardDescription>{t('aiSettings.usage.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4 igr:text-[13px]">
                {consumption.isPending ? (
                    <Skeleton className="igr:h-24 igr:rounded-lg" />
                ) : consumption.isError ? (
                    <p className="igr:text-muted-foreground">{errorMessage(consumption.error, t)}</p>
                ) : !hasOwnUsage(own) ? (
                    <p className="igr:rounded-lg igr:bg-muted/50 igr:p-3 igr:text-muted-foreground">{t('aiSettings.usage.none')}</p>
                ) : (
                    <>
                        <div className="igr:grid igr:gap-1">
                            <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2 igr:tabular-nums">
                                <span className="igr:text-figure igr:font-semibold">{usd(own.usd)}</span>
                                <span className="igr:text-muted-foreground">{t('aiSettings.usage.thisMonth')}</span>
                                {own.estimated ? <Badge variant="outline">{t('aiSettings.usage.estimated')}</Badge> : null}
                            </p>
                            <p className="igr:text-muted-foreground">
                                {closing === 'pace' && own.projected_usd !== null ? t('aiSettings.usage.projected', { value: usd(own.projected_usd) }) : t(`aiSettings.usage.closing.${closing}`)}
                            </p>
                        </div>

                        {own.unpriced.length > 0 ? (
                            <Callout tone="warning" title={t('aiSettings.usage.unpriced.title')}>
                                <p>{t('aiSettings.usage.unpriced.body', { list: own.unpriced.map((u) => modelLabel(u.model)).join(', ') })}</p>
                                {data.can_manage ? (
                                    <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-2">
                                        {own.unpriced.map((u) =>
                                            isPriced(u.provider) ? (
                                                <Button key={priceId(u.provider, u.model)} size="sm" variant="outline" onClick={() => edit(u.provider as PricedProvider, u.model)}>
                                                    {t('aiSettings.usage.unpriced.set', { model: u.model })}
                                                </Button>
                                            ) : null,
                                        )}
                                    </div>
                                ) : null}
                            </Callout>
                        ) : null}

                        {own.providers.map((provider) => (
                            <section key={provider.provider} className="igr:grid igr:gap-2">
                                <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:font-medium">
                                    {provider.label}
                                    <span className="igr:tabular-nums igr:text-muted-foreground">{usd(provider.cost_usd)}</span>
                                    {provider.estimated ? <Badge variant="outline">{t('aiSettings.usage.estimated')}</Badge> : null}
                                </h3>
                                <div className="igr:overflow-x-auto">
                                    <Table>
                                        <THead>
                                            <TR>
                                                <TH>{t('aiSettings.usage.model')}</TH>
                                                <TH className="igr:text-right">{t('aiSettings.usage.calls')}</TH>
                                                <TH className="igr:text-right igr:max-sm:hidden">{t('aiSettings.usage.tokens')}</TH>
                                                <TH className="igr:text-right">{t('aiSettings.usage.cost')}</TH>
                                            </TR>
                                        </THead>
                                        <TBody>
                                            {provider.models.map((m) => {
                                                const state = priceState(provider.provider, m.price);
                                                return (
                                                    <TR key={m.model}>
                                                        <TD className="igr:min-w-40">
                                                            <p className="igr:font-medium igr:break-all">{modelLabel(m.model)}</p>
                                                            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                                                                <Badge variant={state === 'none' ? 'warning' : state === 'yours' ? 'brand' : 'secondary'}>{t(`aiSettings.usage.price.${state}`)}</Badge>
                                                                {m.price !== null ? <span className="igr:tabular-nums">{t('aiSettings.usage.perMillion', { price: perMillion(m.price) })}</span> : null}
                                                                {data.can_manage && isPriced(provider.provider) ? (
                                                                    <button type="button" className="igr:underline igr:underline-offset-2" onClick={() => edit(provider.provider as PricedProvider, m.model)}>
                                                                        {t(state === 'yours' ? 'aiSettings.usage.changePrice' : 'aiSettings.usage.setPrice')}
                                                                    </button>
                                                                ) : null}
                                                            </p>
                                                        </TD>
                                                        <TD className="igr:text-right igr:tabular-nums">{formatNumber(m.requests, workspace.locale)}</TD>
                                                        <TD className="igr:text-right igr:tabular-nums igr:max-sm:hidden">{formatNumber(tokenTotal(m), workspace.locale)}</TD>
                                                        <TD className="igr:text-right igr:font-medium igr:tabular-nums">{usd(m.cost_usd)}</TD>
                                                    </TR>
                                                );
                                            })}
                                        </TBody>
                                    </Table>
                                </div>
                            </section>
                        ))}
                    </>
                )}
                <OwnBudget key={data.own_budget_usd ?? 'none'} data={data} />
                <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.usage.how')}</p>
                <Button asChild variant="outline" size="sm" className="igr:justify-self-start">
                    <Link to={`/w/${workspace.id}/consumo`}>
                        {t('aiSettings.usage.goConsumption')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            </CardContent>
            {editing && prices.data ? <PriceDialog draft={editing} prices={prices.data} providers={data.providers} onClose={() => setEditing(null)} /> : null}
        </Card>
    );
}

/** Los precios propios de OpenAI y Gemini: si su proveedor le cobra distinto (descuento, otra región), lo escribe aquí. */
export function OwnPricesCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const prices = useAiPrices(workspace.id);
    const remove = useRemoveAiPrice(workspace.id);
    const perMillion = usePerMillion();
    const modelLabel = useModelLabel();
    const [editing, setEditing] = useState<PriceDraft | null>(null);
    const [removing, setRemoving] = useState<OwnPrice | null>(null);
    const connected = data.providers.filter((p) => p.connected && isPriced(p.key)).map((p) => p.key as PricedProvider);

    if (prices.isPending) return <Skeleton className="igr:h-32 igr:rounded-xl" />;
    if (prices.isError) return null;
    const p = prices.data;
    if (connected.length === 0 && p.own.length === 0) return null;
    const first = connected[0] ?? 'openai';

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('aiSettings.prices.title')}</CardTitle>
                <CardDescription>{t('aiSettings.prices.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3 igr:text-[13px]">
                {p.own.length === 0 ? (
                    <p className="igr:text-muted-foreground">{t('aiSettings.prices.none')}</p>
                ) : (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {p.own.map((o) => (
                            <li key={priceId(o.provider, o.model)} className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:p-3">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:font-medium igr:break-all">
                                        {modelLabel(o.model)} <span className="igr:font-normal igr:text-muted-foreground">· {t(`aiSettings.prices.provider.${o.provider}`)}</span>
                                    </p>
                                    <p className="igr:text-xs igr:text-muted-foreground igr:tabular-nums">
                                        {t('aiSettings.usage.perMillion', { price: perMillion(o) })}
                                        {o.list !== null ? ` · ${t('aiSettings.prices.list', { price: perMillion(o.list) })}` : ` · ${t('aiSettings.prices.noList')}`}
                                    </p>
                                </div>
                                {p.can_manage ? (
                                    <div className="igr:flex igr:gap-1">
                                        <Button size="sm" variant="ghost" onClick={() => setEditing(priceDraft(o.provider, o.model, o))} aria-label={t('aiSettings.prices.edit', { model: o.model })}>
                                            <Pencil aria-hidden />
                                        </Button>
                                        <Button size="sm" variant="ghost" onClick={() => setRemoving(o)} aria-label={t('aiSettings.prices.remove', { model: o.model })}>
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
                {p.can_manage ? (
                    <Button size="sm" variant="outline" className="igr:justify-self-start" onClick={() => setEditing(priceDraft(first, ''))}>
                        <Plus aria-hidden />
                        {t('aiSettings.prices.add')}
                    </Button>
                ) : null}
                <p className="igr:text-xs igr:text-muted-foreground">
                    {p.synced_at !== null ? t('aiSettings.prices.synced', { date: formatDateTime(p.synced_at, workspace.locale) }) : t('aiSettings.prices.notSynced')}
                </p>
            </CardContent>
            {editing ? <PriceDialog draft={editing} prices={p} providers={data.providers} onClose={() => setEditing(null)} /> : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => (open ? null : setRemoving(null))}
                title={t('aiSettings.prices.removeTitle', { model: removing?.model ?? '' })}
                description={t('aiSettings.prices.removeBody')}
                confirmLabel={t('aiSettings.prices.removeConfirm')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() => {
                    if (!removing) return;
                    remove.mutate(
                        { provider: removing.provider, model: removing.model },
                        {
                            onSuccess: () => {
                                toast.success(t('aiSettings.prices.removed'));
                                setRemoving(null);
                            },
                            onError: (e) => toast.error(t('errors.title'), errorMessage(e, t)),
                        },
                    );
                }}
            />
        </Card>
    );
}

function PriceDialog({ draft: initial, prices, providers, onClose }: { draft: PriceDraft; prices: AiPricesData; providers: AiSettingsData['providers']; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAiPrice(workspace.id);
    const perMillion = usePerMillion();
    const [draft, setDraft] = useState(initial);
    const [problem, setProblem] = useState<PriceProblem | null>(null);
    const [serverError, setServerError] = useState<string | null>(null);
    const id = useId();
    const fixedModel = initial.model !== '';
    const suggestions = modelSuggestions(draft.provider, providers, prices.catalog);
    const list = prices.catalog.find((c) => c.provider === draft.provider && c.model === draft.model.trim()) ?? null;
    const set = (patch: Partial<PriceDraft>) => setDraft((d) => ({ ...d, ...patch }));

    const submit = () => {
        const p = priceProblem(draft);
        setProblem(p);
        if (p !== null) return;
        if (!canAddPrice(prices.own, draft.provider, draft.model)) {
            setServerError(t('aiSettings.prices.max'));
            return;
        }
        setServerError(null);
        save.mutate(draft, {
            onSuccess: (data) => {
                toast.success(t('aiSettings.prices.saved', { count: data.recalculated ?? 0 }));
                onClose();
            },
            onError: (e) => setServerError(isApiError(e) ? (Object.values(e.fieldErrors)[0] ?? e.message) : errorMessage(e, t)),
        });
    };

    const field = (key: 'input' | 'output' | 'cache_read') => (
        <div className="igr:grid igr:gap-1.5">
            <Label htmlFor={`${id}-${key}`}>{t(`aiSettings.prices.fields.${key}`)}</Label>
            <Input
                id={`${id}-${key}`}
                inputMode="decimal"
                value={draft[key]}
                onChange={(e) => set({ [key]: e.target.value })}
                placeholder={key === 'cache_read' ? t('aiSettings.prices.fields.optional') : '0'}
                aria-invalid={problem === key ? true : undefined}
            />
            {problem === key ? <FieldError message={t('aiSettings.prices.problem.price')} /> : null}
        </div>
    );

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{fixedModel ? t('aiSettings.prices.dialogTitle', { model: initial.model }) : t('aiSettings.prices.add')}</DialogTitle>
                    <DialogDescription>{t('aiSettings.prices.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:grid igr:gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {!fixedModel ? (
                        <>
                            <div className="igr:grid igr:gap-1.5">
                                <Label htmlFor={`${id}-provider`}>{t('aiSettings.prices.fields.provider')}</Label>
                                <Select id={`${id}-provider`} value={draft.provider} onChange={(e) => set({ provider: e.target.value as PricedProvider })}>
                                    {PRICED_PROVIDERS.map((p) => (
                                        <option key={p} value={p}>
                                            {t(`aiSettings.prices.provider.${p}`)}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <div className="igr:grid igr:gap-1.5">
                                <Label htmlFor={`${id}-model`}>{t('aiSettings.prices.fields.model')}</Label>
                                <Input
                                    id={`${id}-model`}
                                    list={`${id}-models`}
                                    autoComplete="off"
                                    spellCheck={false}
                                    value={draft.model}
                                    onChange={(e) => set({ model: e.target.value })}
                                    placeholder={draft.provider === 'gemini' ? 'gemini-…' : 'gpt-…'}
                                    aria-invalid={problem === 'model' ? true : undefined}
                                />
                                <datalist id={`${id}-models`}>
                                    {suggestions.slice(0, 200).map((m) => (
                                        <option key={m} value={m} />
                                    ))}
                                </datalist>
                                {problem === 'model' ? <FieldError message={t('aiSettings.prices.problem.model')} /> : null}
                            </div>
                        </>
                    ) : null}
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                        {field('input')}
                        {field('output')}
                        {field('cache_read')}
                    </div>
                    <p className="igr:text-xs igr:text-muted-foreground">
                        {list !== null ? t('aiSettings.prices.listHint', { price: perMillion(list) }) : t('aiSettings.prices.noListHint')}
                    </p>
                    <FieldError message={serverError ?? undefined} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending}>
                            {t('aiSettings.prices.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

type CalcMode = 'month' | 'manual';

/** La calculadora: cuánto costaría lo de este mes (o los tokens que escriba) con otro modelo. */
export function CalculatorCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const consumption = useConsumption(workspace.id, null);
    const prices = useAiPrices(workspace.id);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Calculator className="igr:size-4" aria-hidden />
                    {t('aiSettings.calculator.title')}
                </CardTitle>
                <CardDescription>{t('aiSettings.calculator.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:text-[13px]">
                {consumption.isPending || prices.isPending ? (
                    <Skeleton className="igr:h-40 igr:rounded-lg" />
                ) : prices.isError ? (
                    <p className="igr:text-muted-foreground">{errorMessage(prices.error, t)}</p>
                ) : (
                    <CalculatorBody consumption={consumption.data ?? null} prices={prices.data} />
                )}
            </CardContent>
        </Card>
    );
}

function CalculatorBody({ consumption, prices }: { consumption: Consumption | null; prices: AiPricesData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usd = useUsd();
    const perMillion = usePerMillion();
    const modelLabel = useModelLabel();
    const id = useId();
    const scopes = useMemo(() => (consumption ? calcScopes(consumption.ai) : []), [consumption]);
    const [mode, setMode] = useState<CalcMode>(scopes.length > 0 ? 'month' : 'manual');
    const [scope, setScope] = useState(ALL_SCOPE);
    const [model, setModel] = useState<string | null>(() => defaultModel(prices.catalog, consumption?.ai.own));
    const [manualIn, setManualIn] = useState('');
    const [manualOut, setManualOut] = useState('');
    const groups = catalogGroups(prices.catalog);
    const factor = consumption && mode === 'month' ? projectFactor(consumption) : null;
    const picked = scopes.find((s) => s.key === scope) ?? scopes[0] ?? null;
    const tokens = mode === 'month' ? (picked?.part ?? null) : manualTokens(manualIn, manualOut);
    const chosen = model ? parsePriceId(model) : null;
    const price = chosen ? effectivePrice(prices.catalog, prices.own, chosen.provider, chosen.model) : null;
    const result = tokens && price ? calculate(tokens, price, factor, mode === 'month' ? (picked?.part.cost_usd ?? null) : null) : null;
    const compare = tokens ? compareModels(tokens, prices.catalog, prices.own, usedModels(consumption?.ai.own), model) : [];
    const max = Math.max(0, ...compare.map((r) => r.cost));
    const featureName = (key: string) => (key === ALL_SCOPE ? t('aiSettings.calculator.all') : t(`platformSettings.ai.features.${key}.name`, { defaultValue: key }));

    return (
        <div className="igr:grid igr:gap-4">
            <SegmentedControl<CalcMode>
                value={mode}
                onChange={setMode}
                label={t('aiSettings.calculator.modeLabel')}
                size="sm"
                options={[
                    { value: 'month', label: t('aiSettings.calculator.mode.month') },
                    { value: 'manual', label: t('aiSettings.calculator.mode.manual') },
                ]}
            />
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                {mode === 'month' ? (
                    <div className="igr:grid igr:gap-1.5">
                        <Label htmlFor={`${id}-scope`}>{t('aiSettings.calculator.scope')}</Label>
                        {scopes.length > 0 ? (
                            <Select id={`${id}-scope`} value={picked?.key ?? ALL_SCOPE} onChange={(e) => setScope(e.target.value)}>
                                {scopes.map((s) => (
                                    <option key={s.key} value={s.key}>
                                        {featureName(s.key)}
                                    </option>
                                ))}
                            </Select>
                        ) : (
                            <p className="igr:text-muted-foreground">{t('aiSettings.calculator.noMonth')}</p>
                        )}
                    </div>
                ) : (
                    <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                        <div className="igr:grid igr:gap-1.5">
                            <Label htmlFor={`${id}-in`}>{t('aiSettings.calculator.manualIn')}</Label>
                            <Input id={`${id}-in`} inputMode="decimal" value={manualIn} onChange={(e) => setManualIn(e.target.value)} placeholder="2" />
                        </div>
                        <div className="igr:grid igr:gap-1.5">
                            <Label htmlFor={`${id}-out`}>{t('aiSettings.calculator.manualOut')}</Label>
                            <Input id={`${id}-out`} inputMode="decimal" value={manualOut} onChange={(e) => setManualOut(e.target.value)} placeholder="0,5" />
                        </div>
                    </div>
                )}
                <div className="igr:grid igr:gap-1.5">
                    <Label htmlFor={`${id}-model`}>{t('aiSettings.calculator.model')}</Label>
                    <Select id={`${id}-model`} value={model ?? ''} onChange={(e) => setModel(e.target.value || null)}>
                        {groups.map((g) => (
                            <optgroup key={g.provider} label={t(`aiSettings.calculator.provider.${g.provider}`)}>
                                {g.models.map((m) => (
                                    <option key={priceId(m.provider, m.model)} value={priceId(m.provider, m.model)}>
                                        {modelLabel(m.model)}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </Select>
                    {price ? (
                        <p className="igr:text-xs igr:text-muted-foreground igr:tabular-nums">
                            {t('aiSettings.usage.perMillion', { price: perMillion(price) })} · {t(`aiSettings.usage.price.${price.source}`)}
                        </p>
                    ) : null}
                </div>
            </div>

            {tokens && mode === 'month' ? (
                <p className="igr:text-muted-foreground">
                    {t('aiSettings.calculator.tokensUsed', {
                        input: formatNumber(tokens.tokens_in + tokens.cache_read + tokens.cache_write, workspace.locale),
                        output: formatNumber(tokens.tokens_out, workspace.locale),
                    })}
                </p>
            ) : null}

            {result ? (
                <dl className="igr:grid igr:grid-cols-2 igr:gap-px igr:overflow-hidden igr:rounded-lg igr:bg-border/70 igr:sm:grid-cols-3">
                    <Figure label={t(mode === 'month' ? 'aiSettings.calculator.thisMonth' : 'aiSettings.calculator.perMonth')} value={usd(result.month)} />
                    {mode === 'month' ? <Figure label={t('aiSettings.calculator.atClose')} value={result.projected === null ? '—' : usd(result.projected)} /> : null}
                    {mode === 'month' && result.diff !== null && picked ? (
                        <Figure
                            label={t('aiSettings.calculator.actual')}
                            value={usd(picked.part.cost_usd)}
                            help={result.diff === 0 ? undefined : t(result.diff > 0 ? 'aiSettings.calculator.more' : 'aiSettings.calculator.less', { value: usd(Math.abs(result.diff)) })}
                        />
                    ) : null}
                </dl>
            ) : mode === 'manual' ? (
                <p className="igr:text-muted-foreground">{t('aiSettings.calculator.manualHelp')}</p>
            ) : null}

            {compare.length > 1 ? (
                <section className="igr:grid igr:gap-2">
                    <h3 className="igr:font-medium">{t('aiSettings.calculator.compare')}</h3>
                    <ul className="igr:grid igr:gap-1.5">
                        {compare.map((r) => (
                            <li key={r.id} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-3 igr:gap-y-1">
                                <span className={r.selected ? 'igr:truncate igr:font-medium' : 'igr:truncate'}>
                                    {modelLabel(r.model)} <span className="igr:text-xs igr:text-muted-foreground">· {t(`aiSettings.calculator.provider.${r.provider}`)}</span>
                                </span>
                                <span className="igr:text-right igr:tabular-nums">{usd(r.cost)}</span>
                                <span aria-hidden className="igr:col-span-2 igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                                    <span className={r.selected ? 'igr:block igr:h-full igr:rounded-full igr:bg-primary' : 'igr:block igr:h-full igr:rounded-full igr:bg-primary/40'} style={{ width: `${max > 0 ? Math.max(2, (r.cost / max) * 100) : 0}%` }} />
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
            <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.calculator.note')}</p>
        </div>
    );
}

function Figure({ label, value, help }: { label: string; value: string; help?: string | undefined }) {
    return (
        <div className="igr:bg-card igr:p-3">
            <dt className="igr:text-xs igr:text-muted-foreground">{label}</dt>
            <dd className="igr:text-base igr:font-semibold igr:tabular-nums">{value}</dd>
            {help ? <dd className="igr:text-xs igr:text-muted-foreground">{help}</dd> : null}
        </div>
    );
}
