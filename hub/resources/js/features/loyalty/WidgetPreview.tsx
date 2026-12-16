import { Gift, Monitor, Smartphone, Star } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { readableOn } from '@/lib/brand';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { pointsUnit } from './pointsName';
import { type BenefitItem, earnWays, type EarnWay, type PreviewProgram, purchasePoints, rewardRows, sampleBalance, sampleProgressValue, tierBenefits, tierProgress } from './preview';
import type { LauncherPosition } from './types';

export type WidgetView = 'panel' | 'product';

const FALLBACK = '#4F46E5';

/** Precio del producto de ejemplo según la moneda (redondo y creíble). */
export function samplePrice(currency: string): number {
    return currency === 'COP' ? 120000 : currency === 'MXN' ? 850 : 45;
}

interface Names {
    plural: string;
    singular: string;
}

/**
 * Lo que ve el cliente en la tienda (0.61.0): el botón «Mis recompensas» y su panel, o la ficha de un producto con
 * «Gana N puntos». Se arma con lo que se está editando, con un cliente de ejemplo, en el color de la marca.
 */
export function LoyaltyWidgetPreview({
    program,
    names,
    position = 'left',
    launcher = true,
    view,
    device,
    height,
}: {
    program: PreviewProgram;
    names: Names;
    position?: LauncherPosition;
    launcher?: boolean;
    view: WidgetView;
    device: PreviewDevice;
    height?: number;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const color = workspace.brand_kit?.color ?? FALLBACK;
    const ink = readableOn(color);
    const mobile = device === 'mobile';
    const right = position === 'right';

    return (
        <DeviceFrame device={device} label={t('loyalty.preview.region')} url={t('loyalty.preview.url')} height={height ?? (mobile ? 560 : 520)}>
            <div
                className="igr:relative igr:min-h-full igr:bg-white igr:text-[#111827]"
                style={{ fontFamily: 'system-ui, -apple-system, Segoe UI, Roboto, sans-serif' }}
                data-testid="loyalty-widget-preview"
            >
                <StorePage name={workspace.name} mobile={mobile} color={color} ink={ink} view={view} program={program} names={names} currency={workspace.currency} />
                {view === 'panel' ? (
                    <div
                        className={cn(
                            'igr:absolute igr:z-10 igr:overflow-hidden igr:bg-white igr:shadow-[0_12px_40px_rgba(0,0,0,.28)]',
                            mobile
                                ? 'igr:inset-x-0 igr:bottom-0 igr:max-h-[88%] igr:rounded-t-2xl'
                                : cn('igr:bottom-16 igr:w-[300px] igr:max-h-[calc(100%-84px)] igr:rounded-2xl', right ? 'igr:right-4' : 'igr:left-4'),
                        )}
                    >
                        <Panel program={program} names={names} color={color} ink={ink} />
                    </div>
                ) : null}
                {launcher && !(mobile && view === 'panel') ? (
                    <span
                        className={cn(
                            'igr:absolute igr:bottom-4 igr:z-10 igr:inline-flex igr:items-center igr:gap-2 igr:rounded-full igr:px-4 igr:py-2.5 igr:text-[13px] igr:font-semibold igr:shadow-[0_6px_20px_rgba(0,0,0,.25)]',
                            right ? 'igr:right-4' : 'igr:left-4',
                        )}
                        style={{ background: color, color: ink }}
                    >
                        <Gift className="igr:size-4" aria-hidden />
                        {t('loyalty.preview.launcher')}
                    </span>
                ) : null}
            </div>
        </DeviceFrame>
    );
}

/** El fondo: una página de la tienda; en «product», la ficha con «Gana N puntos». */
function StorePage({
    name,
    mobile,
    color,
    ink,
    view,
    program,
    names,
    currency,
}: {
    name: string;
    mobile: boolean;
    color: string;
    ink: string;
    view: WidgetView;
    program: PreviewProgram;
    names: Names;
    currency: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const price = samplePrice(currency);
    const earn = purchasePoints(price, program);
    return (
        <div className={cn('igr:pb-20', view === 'panel' && 'igr:opacity-35 igr:blur-[1.5px]')} aria-hidden={view === 'panel'}>
            <div className="igr:flex igr:items-center igr:justify-between igr:border-b igr:border-[#e5e7eb] igr:px-4 igr:py-3">
                <span className="igr:truncate igr:text-[14px] igr:font-bold">{name}</span>
                <span className="igr:flex igr:gap-3 igr:text-[11px] igr:text-[#6b7280]">
                    {mobile ? null : <span>{t('loyalty.preview.nav.shop')}</span>}
                    {mobile ? null : <span>{t('loyalty.preview.nav.offers')}</span>}
                    <span>{t('loyalty.preview.nav.cart')}</span>
                </span>
            </div>
            <div className={cn('igr:grid igr:gap-4 igr:p-4', mobile ? 'igr:grid-cols-1' : 'igr:grid-cols-2')}>
                <div className="igr:aspect-square igr:rounded-xl" style={{ background: `linear-gradient(135deg, ${color}22, ${color}55)` }}>
                    <div className="igr:flex igr:h-full igr:items-end igr:justify-center igr:pb-6">
                        <span className="igr:block igr:h-1/2 igr:w-2/5 igr:rounded-lg igr:bg-white/80 igr:shadow-sm" />
                    </div>
                </div>
                <div className="igr:space-y-2">
                    <p className="igr:text-[11px] igr:uppercase igr:tracking-wide igr:text-[#6b7280]">{t('loyalty.preview.productCategory')}</p>
                    <p className="igr:text-[17px] igr:font-semibold igr:leading-tight">{t('loyalty.preview.productName')}</p>
                    <p className="igr:text-[17px] igr:font-bold">{formatMoney(price, currency, workspace.locale)}</p>
                    {view === 'product' && earn > 0 ? (
                        <p className="igr:my-1.5 igr:text-[13px] igr:font-semibold igr:text-[#92400e]" data-testid="preview-earn">
                            <span className="igr:text-[#b45309]">★ </span>
                            {t('loyalty.preview.earn', { points: formatNumber(earn, workspace.locale), name: pointsUnit(earn, names.plural, names.singular) })}
                        </p>
                    ) : null}
                    <span className="igr:inline-block igr:rounded-lg igr:px-4 igr:py-2 igr:text-[13px] igr:font-semibold" style={{ background: color, color: ink }}>
                        {t('loyalty.preview.addToCart')}
                    </span>
                    <div className="igr:space-y-1.5 igr:pt-2">
                        <span className="igr:block igr:h-2 igr:w-full igr:rounded igr:bg-[#f3f4f6]" />
                        <span className="igr:block igr:h-2 igr:w-5/6 igr:rounded igr:bg-[#f3f4f6]" />
                        <span className="igr:block igr:h-2 igr:w-2/3 igr:rounded igr:bg-[#f3f4f6]" />
                    </div>
                </div>
            </div>
        </div>
    );
}

/** El panel «Mis recompensas» del widget, con un cliente de ejemplo. */
function Panel({ program, names, color, ink }: { program: PreviewProgram; names: Names; color: string; ink: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (v: number) => formatNumber(v, workspace.locale);
    const unit = (v: number) => pointsUnit(v, names.plural, names.singular);
    const balance = sampleBalance(program.rewards);
    const pending = purchasePoints(samplePrice(workspace.currency), program);
    const progress = program.tiers.length > 0 ? tierProgress(sampleProgressValue(program.tiers), program.tiers) : null;
    const rows = rewardRows(program.rewards, balance);
    const ways = earnWays(program);
    const card = 'igr:rounded-xl igr:border igr:border-[#e5e7eb] igr:p-3.5';

    return (
        <div className="igr:max-h-full igr:overflow-y-auto igr:px-3.5 igr:pb-3.5">
            <div className="igr:sticky igr:top-0 igr:flex igr:items-center igr:justify-between igr:bg-white igr:py-3">
                <strong className="igr:text-[14px]">{t('loyalty.preview.launcher')}</strong>
                <span className="igr:rounded-md igr:border igr:border-[#e5e7eb] igr:px-2.5 igr:text-[16px] igr:leading-6 igr:text-[#374151]" aria-hidden>
                    ×
                </span>
            </div>
            <div className="igr:grid igr:gap-3">
                <section className={card}>
                    <h4 className="igr:text-[15px] igr:font-semibold">{t('loyalty.preview.mine', { name: names.plural })}</h4>
                    <p className="igr:mt-1 igr:text-[30px] igr:font-bold igr:leading-none" data-testid="preview-balance">
                        {n(balance)}
                    </p>
                    {pending > 0 ? <p className="igr:mt-1.5 igr:text-[12px] igr:text-[#4b5563]">{t('loyalty.preview.pending', { points: n(pending) })}</p> : null}
                </section>
                {progress?.current ? (
                    <section className={card}>
                        <h4 className="igr:text-[14px] igr:font-semibold">{t('loyalty.preview.tier', { name: progress.current.name })}</h4>
                        {progress.next ? (
                            <>
                                <div className="igr:my-2 igr:h-2.5 igr:overflow-hidden igr:rounded-full igr:bg-[#e5e7eb]">
                                    <i className="igr:block igr:h-full" style={{ width: `${progress.pct}%`, background: color }} />
                                </div>
                                <p className="igr:text-[12px] igr:text-[#4b5563]">{t('loyalty.preview.toNext', { pct: progress.pct, name: progress.next.name })}</p>
                            </>
                        ) : null}
                        <BenefitList items={tierBenefits(progress.current)} />
                    </section>
                ) : null}
                {rows.length > 0 ? (
                    <section className={card}>
                        <h4 className="igr:text-[14px] igr:font-semibold">{t('loyalty.preview.redeem', { name: names.plural })}</h4>
                        <ul className="igr:mt-1">
                            {rows.map((r, i) => (
                                <li key={`${r.name}-${i}`} className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:border-[#e5e7eb] igr:py-2.5 igr:first:border-t-0">
                                    <span className="igr:min-w-0">
                                        <strong className="igr:block igr:text-[13px] igr:leading-snug">{r.name}</strong>
                                        <span className="igr:text-[12px] igr:text-[#4b5563]">
                                            {n(r.points)} {unit(r.points)}
                                        </span>
                                    </span>
                                    <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-2">
                                        {r.short > 0 ? <span className="igr:text-[11px] igr:text-[#4b5563]">{t('loyalty.preview.short', { points: n(r.short) })}</span> : null}
                                        <span
                                            className={cn('igr:rounded-md igr:px-2.5 igr:py-1 igr:text-[12px] igr:font-semibold', r.short > 0 && 'igr:opacity-45')}
                                            style={{ background: color, color: ink }}
                                        >
                                            {t('loyalty.preview.redeemButton')}
                                        </span>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}
                {ways.length > 0 ? (
                    <section className={card}>
                        <h4 className="igr:text-[14px] igr:font-semibold">{t('loyalty.preview.ways', { name: names.plural })}</h4>
                        <ul className="igr:mt-1.5 igr:list-disc igr:space-y-1 igr:pl-4 igr:text-[12px] igr:text-[#374151]">
                            {ways.map((w) => (
                                <li key={w.key}>
                                    <WayText way={w} names={names} />
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}
            </div>
        </div>
    );
}

function BenefitList({ items }: { items: BenefitItem[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (items.length === 0) return null;
    return (
        <ul className="igr:mt-2 igr:list-disc igr:space-y-0.5 igr:pl-4 igr:text-[12px] igr:text-[#374151]">
            {items.map((b) => (
                <li key={b.key}>
                    {b.key === 'multiplier'
                        ? t('loyalty.preview.benefit.multiplier', { m: new Intl.NumberFormat(workspace.locale, { maximumFractionDigits: 2 }).format(b.value) })
                        : b.key === 'gifts'
                          ? b.text
                          : t(`loyalty.preview.benefit.${b.key}`)}
                </li>
            ))}
        </ul>
    );
}

function WayText({ way, names }: { way: EarnWay; names: Names }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const points = formatNumber(way.points, workspace.locale);
    const name = pointsUnit(way.points, names.plural, names.singular);
    if (way.key === 'per_amount') {
        return <>{t('loyalty.preview.way.per_amount', { points, name, amount: formatMoney(way.amount, workspace.currency, workspace.locale) })}</>;
    }
    return <>{t(`loyalty.preview.way.${way.key}`, { points, name })}</>;
}

/** El panel de la vista previa con sus controles (qué pantalla y en qué dispositivo), para el lado derecho de una pantalla. */
export function PreviewAside({
    title,
    description,
    children,
    views = true,
    initialView = 'panel',
    view: controlled,
    onView,
    footer,
}: {
    title: string;
    description?: string;
    children: (state: { view: WidgetView; device: PreviewDevice }) => ReactNode;
    views?: boolean;
    initialView?: WidgetView;
    /** Qué pantalla se ve, si la decide quien la usa (el asistente la cambia con cada paso). */
    view?: WidgetView;
    onView?: (view: WidgetView) => void;
    footer?: ReactNode;
}) {
    const { t } = useTranslation();
    const [own, setOwn] = useState<WidgetView>(initialView);
    const view = controlled ?? own;
    const setView = (v: WidgetView) => (onView ? onView(v) : setOwn(v));
    const [device, setDevice] = useState<PreviewDevice>('desktop');
    return (
        <aside className="igr:space-y-3 igr:xl:sticky igr:xl:top-4" aria-label={title}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <h2 className="igr:text-[13px] igr:font-semibold">{title}</h2>
                    {description ? <p className="igr:text-caption igr:text-muted-foreground">{description}</p> : null}
                </div>
                <SegmentedControl
                    size="sm"
                    iconOnly
                    label={t('loyalty.preview.device')}
                    value={device}
                    onChange={setDevice}
                    options={[
                        { value: 'desktop', label: t('loyalty.preview.desktop'), icon: Monitor },
                        { value: 'mobile', label: t('loyalty.preview.mobile'), icon: Smartphone },
                    ]}
                />
            </div>
            {views ? (
                <SegmentedControl
                    size="sm"
                    label={t('loyalty.preview.view')}
                    value={view}
                    onChange={setView}
                    options={[
                        { value: 'panel', label: t('loyalty.preview.views.panel'), icon: Gift },
                        { value: 'product', label: t('loyalty.preview.views.product'), icon: Star },
                    ]}
                />
            ) : null}
            {children({ view, device })}
            {footer}
        </aside>
    );
}
