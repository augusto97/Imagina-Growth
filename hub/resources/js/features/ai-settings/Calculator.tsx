import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Input, Select } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { type Consumption, projectFactor, useConsumption } from '@/features/consumption/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useAiPrices } from './api';
import { useModelName, usePerMillion, useUsd } from './names';
import { ALL_SCOPE, type AiPricesData, calcScopes, calculate, catalogGroups, compareModels, defaultModel, effectivePrice, manualTokens, parsePriceId, priceId, usedModels } from './usage';

type CalcMode = 'month' | 'manual';

/** La calculadora (0.71.0): cuánto costaría lo de este mes (o los tokens que escriba) con otro modelo. */
export function Calculator() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const consumption = useConsumption(workspace.id, null);
    const prices = useAiPrices(workspace.id);
    return (
        <div className="igr:@container igr:px-4 igr:pt-1 igr:pb-4 igr:text-support igr:sm:px-5 igr:sm:pb-5">
            {consumption.isPending || prices.isPending ? (
                <Skeleton className="igr:h-40 igr:rounded-lg" />
            ) : blockedByError(prices) ? (
                <p className="igr:text-muted-foreground">{errorMessage(prices.error, t)}</p>
            ) : (
                <CalculatorBody consumption={consumption.data ?? null} prices={prices.data} />
            )}
        </div>
    );
}

function CalculatorBody({ consumption, prices }: { consumption: Consumption | null; prices: AiPricesData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usd = useUsd();
    const perMillion = usePerMillion();
    const modelName = useModelName();
    const scopes = useMemo(() => (consumption ? calcScopes(consumption.ai) : []), [consumption]);
    // Sin uso este mes solo se pueden escribir los tokens: no se ofrece lo que no hay.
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
            {scopes.length > 0 ? (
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
            ) : null}
            <div className="igr:grid igr:items-start igr:gap-3 igr:@md:grid-cols-2">
                {mode === 'month' ? (
                    <Field
                        label={t('aiSettings.calculator.scope')}
                        hint={
                            tokens
                                ? t('aiSettings.calculator.tokensUsed', {
                                      input: formatNumber(tokens.tokens_in + tokens.cache_read + tokens.cache_write, workspace.locale),
                                      output: formatNumber(tokens.tokens_out, workspace.locale),
                                  })
                                : undefined
                        }
                    >
                        {(field) => (
                            <Select {...field} value={picked?.key ?? ALL_SCOPE} onChange={(e) => setScope(e.target.value)}>
                                {scopes.map((s) => (
                                    <option key={s.key} value={s.key}>
                                        {featureName(s.key)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                ) : (
                    <>
                        <Field label={t('aiSettings.calculator.manualIn')}>
                            {(field) => <Input {...field} inputMode="decimal" value={manualIn} onChange={(e) => setManualIn(e.target.value)} placeholder="2" />}
                        </Field>
                        <Field label={t('aiSettings.calculator.manualOut')}>
                            {(field) => <Input {...field} inputMode="decimal" value={manualOut} onChange={(e) => setManualOut(e.target.value)} placeholder="0,5" />}
                        </Field>
                    </>
                )}
                <Field
                    className={mode === 'manual' ? 'igr:@md:col-span-2' : ''}
                    label={t('aiSettings.calculator.model')}
                    hint={price ? `${t('aiSettings.usage.perMillion', { price: perMillion(price) })} · ${t(`aiSettings.usage.price.${price.source}`)}` : undefined}
                >
                    {(field) => (
                        <Select {...field} value={model ?? ''} onChange={(e) => setModel(e.target.value || null)}>
                            {groups.map((g) => (
                                <optgroup key={g.provider} label={t(`aiSettings.calculator.provider.${g.provider}`)}>
                                    {g.models.map((m) => (
                                        <option key={priceId(m.provider, m.model)} value={priceId(m.provider, m.model)}>
                                            {modelName(m.model)}
                                        </option>
                                    ))}
                                </optgroup>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>

            {result ? (
                <FigureStrip label={t('aiSettings.calculator.title')}>
                    <FigureItem label={t(mode === 'month' ? 'aiSettings.calculator.thisMonth' : 'aiSettings.calculator.perMonth')} value={usd(result.month)} />
                    {mode === 'month' ? <FigureItem label={t('aiSettings.calculator.atClose')} value={result.projected === null ? '—' : usd(result.projected)} /> : null}
                    {mode === 'month' && result.diff !== null && picked ? (
                        <FigureItem
                            label={t('aiSettings.calculator.actual')}
                            value={usd(picked.part.cost_usd)}
                            hint={result.diff === 0 ? undefined : t(result.diff > 0 ? 'aiSettings.calculator.more' : 'aiSettings.calculator.less', { value: usd(Math.abs(result.diff)) })}
                        />
                    ) : null}
                </FigureStrip>
            ) : null}

            {compare.length > 1 ? (
                <section className="igr:grid igr:gap-2.5">
                    <h3 className="igr:font-medium">{t('aiSettings.calculator.compare')}</h3>
                    <ul className="igr:grid igr:gap-2.5">
                        {compare.map((r) => (
                            <li key={r.id} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-3 igr:gap-y-1">
                                <span className={cn('igr:truncate', r.selected && 'igr:font-medium')}>
                                    {modelName(r.model)} <span className="igr:font-normal igr:text-muted-foreground">· {t(`aiSettings.calculator.provider.${r.provider}`)}</span>
                                </span>
                                <span className="igr:text-right igr:tabular-nums">{usd(r.cost)}</span>
                                <span aria-hidden className="igr:col-span-2 igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-secondary">
                                    <span className={cn('igr:block igr:h-full igr:rounded-full', r.selected ? 'igr:bg-primary' : 'igr:bg-primary/40')} style={{ width: `${max > 0 ? Math.max(2, (r.cost / max) * 100) : 0}%` }} />
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
            {result ? <p className="igr:text-caption igr:text-muted-foreground">{t('aiSettings.calculator.note')}</p> : null}
        </div>
    );
}
