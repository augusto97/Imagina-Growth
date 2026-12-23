import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_LINE } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { type OwnAiUsage, closingState, useConsumption } from '@/features/consumption/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useAiPrices } from './api';
import type { AiSettingsData } from './logic';
import { useModelName, usePerMillion, useUsd } from './names';
import { OwnBudget } from './OwnBudget';
import { PriceDialog } from './PriceDialog';
import { type PriceDraft, type PricedProvider, hasOwnUsage, isPriced, priceDraft, priceId, priceState, tokenTotal } from './usage';

/**
 * Ajustes → IA, lo que va del mes con la clave del negocio (0.71.0, modulos.md M21): cuánto, su tope y en qué modelos, con el precio con
 * que se calcula. Lo de la clave lo cobra su proveedor en su cuenta; aquí se ve para que no lo tome por sorpresa.
 */
export function OwnUsageCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const consumption = useConsumption(workspace.id, null);
    const prices = useAiPrices(workspace.id);
    const usd = useUsd();
    const modelName = useModelName();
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
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={t('aiSettings.usage.title')}
                description={t('aiSettings.usage.description')}
                help={<HelpTip label={t('aiSettings.usage.howTitle')} content={t('aiSettings.usage.how')} />}
                action={
                    <Button asChild variant="ghost" size="sm">
                        <Link to={`/w/${workspace.id}/consumo`}>{t('aiSettings.usage.goConsumption')}</Link>
                    </Button>
                }
            />
            <div className={CARD_ROWS}>
                {consumption.isPending ? (
                    <div className="igr:p-5">
                        <Skeleton className="igr:h-16 igr:rounded-lg" />
                    </div>
                ) : blockedByError(consumption) ? (
                    <p className="igr:p-4 igr:text-support igr:text-muted-foreground igr:sm:p-5">{errorMessage(consumption.error, t)}</p>
                ) : !hasOwnUsage(own) ? (
                    <p className="igr:p-4 igr:text-support igr:text-muted-foreground igr:sm:p-5">{t('aiSettings.usage.none')}</p>
                ) : (
                    <>
                        <div className="igr:space-y-3 igr:p-4 igr:sm:p-5">
                            <div>
                                <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{own.estimated ? t('common.aboutStart', { amount: usd(own.usd) }) : usd(own.usd)}</p>
                                <p className="igr:text-support igr:text-muted-foreground">
                                    {closing === 'pace' && own.projected_usd !== null ? t('aiSettings.usage.projected', { value: usd(own.projected_usd) }) : t(`aiSettings.usage.closing.${closing}`)}
                                </p>
                            </div>
                            {own.unpriced.length > 0 ? (
                                <Callout tone="warning" title={t('aiSettings.usage.unpriced.title')}>
                                    <p>{t('aiSettings.usage.unpriced.body', { list: own.unpriced.map((u) => modelName(u.model)).join(', ') })}</p>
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
                        </div>
                        <UsedModels own={own} onEdit={data.can_manage ? edit : null} />
                    </>
                )}
                <OwnBudget key={data.own_budget_usd ?? 'none'} data={data} />
            </div>
            {editing && prices.data ? <PriceDialog draft={editing} prices={prices.data} providers={data.providers} onClose={() => setEditing(null)} /> : null}
        </Card>
    );
}

/** En qué se fue: un modelo por fila, del que más costó al que menos, con cuántas veces se usó y a qué precio se calcula. */
function UsedModels({ own, onEdit }: { own: OwnAiUsage; onEdit: ((provider: PricedProvider, model: string) => void) | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usd = useUsd();
    const perMillion = usePerMillion();
    const modelName = useModelName();
    const rows = own.providers.flatMap((provider) => provider.models.map((m) => ({ provider: provider.provider, label: provider.label, ...m }))).sort((a, b) => b.cost_usd - a.cost_usd);
    return (
        <ul className="igr:divide-y">
            {rows.map((m) => {
                const state = priceState(m.provider, m.price);
                return (
                    <li key={priceId(m.provider, m.model)} className={cn(CARD_ROW, 'igr:items-start igr:text-support')}>
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:font-medium igr:break-words">
                                {modelName(m.model)} <span className="igr:font-normal igr:text-muted-foreground">· {m.label}</span>
                            </p>
                            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                {t('aiSettings.usage.calls', { count: m.requests, value: formatNumber(m.requests, workspace.locale) })} · {t('aiSettings.usage.tokens', { value: formatNumber(tokenTotal(m), workspace.locale) })}
                            </p>
                            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                <span className={state === 'none' ? 'igr:text-warning' : undefined}>{t(`aiSettings.usage.price.${state}`)}</span>
                                {m.price !== null ? `: ${t('aiSettings.usage.perMillion', { price: perMillion(m.price) })}` : null}
                                {/* El que no tiene precio ya lo pide el aviso de arriba. */}
                                {onEdit !== null && state !== 'none' && isPriced(m.provider) ? (
                                    <>
                                        {' · '}
                                        <button
                                            type="button"
                                            className={cn('igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none', TOUCH_LINE)}
                                            aria-label={t(state === 'yours' ? 'aiSettings.prices.edit' : 'aiSettings.usage.setPriceOf', { model: m.model })}
                                            onClick={() => onEdit(m.provider as PricedProvider, m.model)}
                                        >
                                            {t(state === 'yours' ? 'aiSettings.usage.changePrice' : 'aiSettings.usage.setPrice')}
                                        </button>
                                    </>
                                ) : null}
                            </p>
                        </div>
                        <p className="igr:font-medium igr:tabular-nums">{usd(m.cost_usd)}</p>
                    </li>
                );
            })}
        </ul>
    );
}
