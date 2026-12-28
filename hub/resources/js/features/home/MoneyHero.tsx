import { ArrowDownRight, ArrowRight, ArrowUpRight, Coins, Minus, Plug, Rocket } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { HeroCard } from '@/components/ui/hero-card';
import { HelpTip } from '@/components/ui/help-tip';
import { useBusiness } from '@/features/contacts/business';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatChange, formatEstimate, formatMoney, formatPercent } from '@/lib/format';
import { heroMode, moneyPartRows, moneyTrend } from './api';
import { Figure } from './Figure';
import { MonthPace } from './MonthPace';
import { stretchLabel } from './greeting';
import type { Home } from './types';

/*
 * La tarjeta héroe del Inicio (docs/diseno/rediseno-v2.md §5.2): «Generado este mes» (0.29.0, R2), cuánto generó la
 * plataforma este mes, de dónde salió (los chats con la IA y el equipo, las automatizaciones, las campañas y lo demás:
 * `MoneyGenerated::parts`, la misma cifra de Resultados) y cómo va contra el mismo tramo del mes anterior. Cada cifra
 * abre sus ventas. En cero o muy bajo, el potencial con datos reales y el botón para
 * prender la estrategia que lo recupera; sin nada todavía, el primer paso (conectar la web o prender una estrategia).
 */

function Trend({ home }: { home: Pick<Home, 'money' | 'period' | 'workspace'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const trend = moneyTrend(home.money);
    if (trend === null || home.money.change_pct === null) {
        return null;
    }
    const Arrow = trend === 'up' ? ArrowUpRight : trend === 'down' ? ArrowDownRight : Minus;
    return (
        <span
            className={cn(
                'igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:tabular-nums',
                trend === 'up' && 'igr:bg-success-soft igr:text-success',
                trend === 'down' && 'igr:bg-destructive-soft igr:text-destructive',
                trend === 'flat' && 'igr:bg-muted igr:text-muted-foreground',
            )}
        >
            <Arrow className="igr:size-3.5" aria-hidden />
            {formatChange(home.money.change_pct / 100, workspace.locale)} {t('home.money.vs', { period: stretchLabel(home.money.previous.from, home.money.previous.to, workspace.locale) })}
        </span>
    );
}

/** De dónde salió el dinero: cada parte con su valor, su barra delgada y, debajo de los chats, quién cerró la venta. */
function Parts({ home }: { home: Pick<Home, 'money' | 'workspace'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = moneyPartRows(home.money.parts);
    if (rows.length === 0) {
        return null;
    }
    const money = (v: string) => formatMoney(v, home.workspace.currency, workspace.locale);
    return (
        <div>
            <p className="igr:mb-2.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('home.money.byPart')}</p>
            <ul className="igr:space-y-3">
                {rows.map((row) => (
                    <li key={row.label} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-3 igr:gap-y-1.5">
                        <span className="igr:truncate igr:text-support igr:text-foreground">{t(row.label)}</span>
                        <Figure metric={row.metric} period="month" label={t(`home.detail.open.${row.metric}`)} className="igr:text-support igr:font-semibold igr:text-foreground">
                            {money(row.revenue)}
                        </Figure>
                        <span aria-hidden className="igr:col-span-2 igr:h-1 igr:overflow-hidden igr:rounded-full igr:bg-primary/15">
                            <span className="igr:block igr:h-full igr:rounded-full igr:bg-primary/90" style={{ width: `${row.bar}%` }} />
                        </span>
                        {row.sub.length > 0 ? (
                            <ul className="igr:col-span-2 igr:flex igr:flex-wrap igr:gap-x-3 igr:gap-y-0.5 igr:text-caption igr:text-muted-foreground">
                                {row.sub.map((sub) => (
                                    <li key={sub.key} className="igr:inline-flex igr:items-baseline igr:gap-1">
                                        {t(sub.label)}
                                        <Figure metric={sub.metric} period="month" label={t(`home.detail.open.${sub.metric}`)} className="igr:text-caption igr:font-medium igr:text-foreground">
                                            {money(sub.revenue)}
                                        </Figure>
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </li>
                ))}
            </ul>
        </div>
    );
}

export function MoneyHero({ home, base }: { home: Home; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const mode = heroMode(home);
    const currency = home.workspace.currency;
    const money = (v: string | number) => formatMoney(v, currency, workspace.locale);
    const services = home.business_type === 'services';
    // Una tienda que no manda sus pedidos (0.95.0) vende en el chat: se le habla de sus productos y de sus ventas, sin carritos ni citas.
    const { byChat } = useBusiness();
    const canStrategies = workspace.abilities.includes('manageMarketing');
    const site = workspace.connections?.site;
    const hasSite = site === undefined || site === 'connected' || site === 'disconnected';
    const total = Number(home.money.total);

    if (mode === 'money') {
        return (
            <HeroCard
                tone="ink"
                icon={Coins}
                eyebrow={
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        {t('home.money.eyebrow')}
                        <HelpTip content={t('home.money.help')} label={t('home.money.helpLabel')} />
                    </span>
                }
                corner={
                    <Button asChild variant="ghost" size="sm" className="igr:text-foreground">
                        <Link to={`${base}/resultados`}>
                            {t('home.money.details')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                }
                value={
                    <Figure metric="generated" period="month" label={t('home.detail.open.generated')}>
                        {money(home.money.total)}
                    </Figure>
                }
                aside={
                    moneyPartRows(home.money.parts).length > 0 ? (
                        <div className="igr:w-72">
                            <Parts home={home} />
                        </div>
                    ) : undefined
                }
                asideWhenRoom
                className="igr:h-full"
            >
                <div className="igr:-mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1.5">
                    <Trend home={home} />
                    {Number(home.money.store_total) > 0 ? (
                        <span className="igr:text-caption igr:text-muted-foreground">
                            {t(services && !byChat ? 'home.money.shareServices' : 'home.money.share', {
                                total: money(home.money.store_total),
                                pct: formatPercent(home.money.share_pct / 100, workspace.locale, home.money.share_pct < 10 ? 1 : 0),
                            })}
                        </span>
                    ) : null}
                </div>
                <MonthPace daily={home.money.daily} previousTotal={home.money.previous.total} monthStart={home.period.from} currency={currency} />
                <div className="igr:mt-5 igr:border-t igr:pt-4 igr:@2xl:hidden">
                    <Parts home={home} />
                </div>
            </HeroCard>
        );
    }

    if (mode === 'potential' && home.potential) {
        const p = home.potential;
        return (
            <HeroCard
                icon={Rocket}
                eyebrow={t('home.potential.eyebrow')}
                value={p.estimated !== null && Number(p.estimated) > 0 ? t('home.potential.value', { amount: formatEstimate(p.estimated, home.workspace.currency, workspace.locale) }) : undefined}
                title={p.estimated !== null && Number(p.estimated) > 0 ? undefined : (p.headline ?? p.summary)}
                description={
                    p.estimated !== null && Number(p.estimated) > 0 && p.rate !== null
                        ? `${p.headline ?? ''} ${t('home.potential.assumption', { rate: formatPercent(p.rate, workspace.locale, 0), name: p.name })}`.trim()
                        : t('home.potential.recovers', { name: p.name })
                }
                actions={
                    <>
                        {canStrategies ? (
                            // El nombre de la estrategia puede ser largo: el botón baja de línea en vez de salirse de la tarjeta.
                            <Button asChild variant="brand" className="igr:h-auto igr:min-h-9 igr:max-w-full igr:py-1.5 igr:text-center igr:whitespace-normal">
                                <Link to={`${base}/estrategias/${p.strategy}`}>
                                    {t(p.status === 'paused' ? 'home.potential.resume' : 'home.potential.cta', { name: p.name })}
                                    <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        ) : null}
                        {total > 0 ? <span className="igr:text-support igr:text-muted-foreground">{t('home.potential.soFar', { amount: money(total) })}</span> : null}
                    </>
                }
                illustration="strategies"
                asideWhenRoom
                className="igr:h-full"
            />
        );
    }

    if (hasSite && home.strategies.active.length > 0) {
        // Ya hay estrategias prendidas y todavía no generaron: que se sepa que están trabajando.
        return (
            <HeroCard
                icon={Rocket}
                eyebrow={t('home.money.eyebrow')}
                value={money(home.money.total)}
                title={t('home.working.title', { count: home.strategies.active.length })}
                description={t(byChat ? 'home.working.bodyByChat' : services ? 'home.working.bodyServices' : 'home.working.body')}
                actions={
                    <Button asChild variant="outline" size="sm" className="igr:bg-card/80">
                        <Link to={`${base}/estrategias`}>
                            {t('home.working.cta')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                }
                illustration="strategies"
                asideWhenRoom
                className="igr:h-full"
            />
        );
    }

    return (
        <HeroCard
            icon={hasSite ? Rocket : Plug}
            eyebrow={t('home.money.eyebrow')}
            title={hasSite ? t('home.empty.title') : t(services ? 'home.empty.connectTitleServices' : 'home.empty.connectTitle')}
            description={hasSite ? t(byChat ? 'home.empty.bodyByChat' : services ? 'home.empty.bodyServices' : 'home.empty.body') : t(services ? 'home.empty.connectBodyServices' : 'home.empty.connectBody')}
            actions={
                <Button asChild variant="brand">
                    <Link to={hasSite ? `${base}/estrategias` : `${base}/configurar`}>
                        {hasSite ? t('home.empty.cta') : t('home.empty.connectCta')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            }
            illustration={hasSite ? 'strategies' : 'web'}
            asideWhenRoom
            className="igr:h-full"
        />
    );
}
