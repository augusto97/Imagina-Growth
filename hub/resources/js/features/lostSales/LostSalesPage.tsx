import { HandCoins, MessagesSquare, Undo2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { LockedState } from '@/components/ui/locked-state';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { StatCard, StatGrid } from '@/components/ui/stat-card';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { useLostSales } from './api';
import { LOST_RANGES, causeChips, estimateShare, hasRecoveries, lostSource, parseCause, parseDays, type LostCause, type LostDays } from './logic';

/**
 * «Ventas que se quedaron en los chats» (0.50.0, modulos.md M11): `ventas-sin-cerrar?dias=&causa=`. Cuántos chats con
 * intención de compra no cerraron, cuánto valían y por qué (`GET inbox/lost-sales`), y debajo la lista de «Escribirles
 * uno por uno» con la fuente `lost_sales:{días}[:{causa}]`: el mensaje sugerido según la causa, se revisa y sale a una
 * persona a la vez.
 */
export function LostSalesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const allowed = seesAll && usesInbox;
    const days = parseDays(params.get('dias'));
    const cause = parseCause(params.get('causa'));
    const summary = useLostSales(workspace.id, days, allowed);
    const money = (v: string | null | undefined) => formatMoney(v ?? '0', summary.data?.currency ?? workspace.currency, workspace.locale);
    const set = (nextDays: LostDays, nextCause: LostCause | null) => {
        const next = new URLSearchParams(params);
        next.set('dias', String(nextDays));
        if (nextCause) next.set('causa', nextCause);
        else next.delete('causa');
        setParams(next, { replace: true });
    };

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('lostSales.title')} description={t('lostSales.description')} />
                <LockedState title={t('segments.oneByOne.forbiddenTitle')} description={t('segments.oneByOne.forbidden')} />
            </div>
        );
    }
    const data = summary.data;
    const share = data ? estimateShare(data.chats, data.estimated) : 'none';
    const chips = data ? causeChips(data.by_cause) : [];

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('lostSales.title')}
                description={t('lostSales.description')}
                actions={
                    <SegmentedControl
                        size="sm"
                        label={t('lostSales.range')}
                        value={String(days) as `${LostDays}`}
                        onChange={(v) => set(parseDays(v), cause)}
                        options={LOST_RANGES.map((d) => ({ value: String(d) as `${LostDays}`, label: t('lostSales.days', { count: d }) }))}
                    />
                }
            />

            {summary.isError ? (
                <ErrorState error={summary.error} onRetry={() => void summary.refetch()} />
            ) : (
                // Tres tarjetas a lo ancho y el texto de apoyo en dos líneas (0.59.0): antes se cortaba («Con el valor del pedido, del carrito o d…»).
                <StatGrid className="igr:lg:grid-cols-3">
                    <StatCard
                        hintLines={2}
                        loading={summary.isPending}
                        icon={HandCoins}
                        tone="amber"
                        label={t('lostSales.stats.value')}
                        value={data ? money(data.value) : ''}
                        hint={data ? (share === 'none' ? t('lostSales.stats.valueHint') : t(`lostSales.stats.estimated.${share}`, { count: data.estimated, aov: money(data.average_order_value) })) : undefined}
                    />
                    <StatCard
                        hintLines={2}
                        loading={summary.isPending}
                        icon={MessagesSquare}
                        tone="sky"
                        label={t('lostSales.stats.chats')}
                        value={data ? formatNumber(data.chats, workspace.locale) : ''}
                        hint={data ? t('lostSales.stats.chatsHint', { hours: data.quiet_hours }) : undefined}
                    />
                    <StatCard
                        hintLines={2}
                        loading={summary.isPending}
                        icon={Undo2}
                        tone="emerald"
                        label={t('lostSales.stats.recovered')}
                        value={data ? money(data.recovered.revenue) : ''}
                        hint={
                            data
                                ? hasRecoveries(data.recovered)
                                    ? t('lostSales.stats.recoveredHint', { count: data.recovered.sent, chats: data.recovered.chats, days: data.recovery_days })
                                    : t('lostSales.stats.recoveredNone')
                                : undefined
                        }
                    />
                </StatGrid>
            )}

            <Callout tone="info">{t('lostSales.howItWorks', { hours: data?.quiet_hours ?? 24 })}</Callout>

            {chips.length > 0 ? (
                <ChipGroup label={t('lostSales.causeFilter')} scroll>
                    <Chip pressed={cause === null} onClick={() => set(days, null)} count={formatNumber(data?.chats ?? 0, workspace.locale)}>
                        {t('lostSales.allCauses')}
                    </Chip>
                    {chips.map((c) => (
                        <Chip key={c.cause} pressed={cause === c.cause} onClick={() => set(days, c.cause)} count={formatNumber(c.chats, workspace.locale)}>
                            {t(`segments.oneByOne.lost.causes.${c.cause}`)}
                        </Chip>
                    ))}
                </ChipGroup>
            ) : null}

            <OneByOneList key={lostSource(days, cause)} source={lostSource(days, cause)} emptyTitle={t('lostSales.emptyTitle')} emptyHelp={t('lostSales.emptyHelp', { count: days })} />
        </div>
    );
}
