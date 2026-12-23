import { lazy, Suspense, type ReactNode } from 'react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { DescriptionList } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney, formatNumber, formatPercent, formatRelative } from '@/lib/format';
import { answerLabel, useHdyhauSurvey } from '@/features/survey/api';
import { useContactAbilities } from '../abilities';
import type { ContactProfile, ContactServices, Touch } from '../api';
import { touchDetail } from '../labels';
import { Skeleton } from '@/components/ui/skeleton';

/** La gráfica mensual (Recharts) llega en su propio chunk; mientras, un esqueleto de su alto (docs/rendimiento.md §7.1, 3). */
const MonthlyChart = lazy(async () => ({ default: (await import('./MonthlyChart')).MonthlyChart }));

/**
 * El resumen del perfil. En el escritorio (0.61.0) la actividad va aquí, en el centro y al final (a lo HubSpot), y «De
 * dónde llegó» pasa a la columna de la derecha (`activity` presente); en el celular y la tableta, como antes.
 */
export function SummaryTab({
    profile,
    servicesOnly = false,
    services,
    activity,
}: {
    profile: ContactProfile;
    servicesOnly?: boolean;
    services?: ContactServices | undefined;
    activity?: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = profile.stats;
    const locale = workspace.locale;
    const avgDays = s.avg_days_between_orders === null ? null : Number(s.avg_days_between_orders);
    const couponRatio = s.coupon_orders_ratio === null ? null : Number(s.coupon_orders_ratio);
    const origin = activity ?? <OriginCard profile={profile} servicesOnly={servicesOnly} />;
    const count = (n: number) => (n > 0 ? formatNumber(n, locale) : null);

    // Los cobros que pagó (0.80.0), por enlace o anotados a mano, no son pedidos: van aparte y solo si pagó alguno.
    const charges: Figure = {
        label: t('contacts.profile.stats.charges'),
        value: (s.charges_count ?? 0) > 0 ? formatMoney(s.charges_total ?? '0', profile.currency, locale) : null,
        help: t('contacts.profile.stats.chargesHelp'),
        hint: t('contacts.profile.stats.chargesCount', { count: s.charges_count ?? 0 }),
    };

    if (servicesOnly) {
        const totals = services?.totals;
        return (
            <div className="igr:space-y-4">
                {totals === undefined ? (
                    <Skeleton className="igr:h-14 igr:rounded-lg" />
                ) : (
                    <Figures
                        items={[
                            {
                                label: t('contacts.services.kpi.won'),
                                value: Number(totals.won_value) > 0 ? formatMoney(totals.won_value, services?.currency ?? workspace.currency, locale) : null,
                                help: t('contacts.services.kpi.wonHelp'),
                            },
                            { label: t('contacts.services.kpi.attended'), value: count(totals.appointments_completed) },
                            { label: t('contacts.services.kpi.noShow'), value: count(totals.appointments_no_show) },
                            { label: t('contacts.services.kpi.quotes'), value: count(totals.quotes) },
                            charges,
                        ]}
                    />
                )}
                {origin}
            </div>
        );
    }

    return (
        <div className="igr:space-y-4">
            {/* Lo que no dicen los destacados (K7): cuánto ha comprado, la última compra y la próxima van solo allá. */}
            <Figures
                items={[
                    { label: t('contacts.profile.stats.aov'), value: s.orders_count > 0 ? formatMoney(s.aov_ws, profile.currency, locale) : null },
                    { label: t('contacts.profile.stats.avgDays'), value: avgDays !== null && Number.isFinite(avgDays) ? t('contacts.profile.stats.days', { count: Math.round(avgDays) }) : null },
                    // Con una sola compra, la primera es la última, que ya dicen los destacados (0.81.0).
                    { label: t('contacts.profile.stats.firstOrder'), value: s.orders_count > 1 && s.first_order_at ? formatDate(s.first_order_at, locale, workspace.timezone) : null },
                    { label: t('contacts.profile.stats.refunds'), value: count(s.refunds_count) },
                    { label: t('contacts.profile.stats.coupons'), value: couponRatio !== null && Number.isFinite(couponRatio) && couponRatio > 0 ? formatPercent(couponRatio, locale) : null },
                    charges,
                ]}
            />

            {s.orders_count > 0 ? (
                <Suspense fallback={<Skeleton className="igr:h-[290px] igr:rounded-xl" />}>
                    <MonthlyChart monthly={profile.monthly} currency={profile.currency} locale={locale} />
                </Suspense>
            ) : null}

            {origin}
        </div>
    );
}

interface Figure {
    label: string;
    /** null: no hay, así que no sale. */
    value: string | null;
    help?: string;
    hint?: string;
}

/** Las cifras de la persona (0.84.0): solo lo que hay. Con todo en cero no sale ninguna: una fila de ceros no le dice nada a nadie. */
function Figures({ items }: { items: Figure[] }) {
    const { t } = useTranslation();
    const known = items.filter((i) => i.value !== null);
    if (known.length === 0) return null;
    return (
        <FigureStrip label={t('contacts.profile.figures')}>
            {known.map((i) => (
                <FigureItem key={i.label} label={i.label} value={i.value} help={i.help} hint={i.hint} />
            ))}
        </FigureStrip>
    );
}

/** De dónde vino una visita, o null si no se sabe: entonces su renglón no sale. */
function touchValue(t: TFunction, touch: Touch | null, locale: string, timezone: string): ReactNode {
    if (!touch?.channel) return null;
    const detail = touchDetail(touch);
    return (
        <span>
            {t(`contacts.channels.${touch.channel}`, { defaultValue: touch.channel })}
            {detail && <span className="igr:text-muted-foreground"> · {detail}</span>}
            {touch.at && <span className="igr:text-muted-foreground"> · {formatDate(touch.at, locale, timezone)}</span>}
        </span>
    );
}

/** «De dónde llegó»: la primera visita, el origen de la primera compra, la encuesta y cuándo lo vimos. Lo que no se sabe no sale. */
export function OriginCard({ profile, servicesOnly = false }: { profile: ContactProfile; servicesOnly?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useContactAbilities();
    const survey = useHdyhauSurvey(workspace.id, can.viewDashboards && profile.hdyhau !== null);
    const { locale, timezone } = workspace;
    const rows: [string, ReactNode][] = [
        ['first', touchValue(t, profile.first_source, locale, timezone)],
        ['firstOrder', servicesOnly ? null : touchValue(t, profile.first_order_source, locale, timezone)],
        ['hdyhau', answerLabel(survey.data, profile.hdyhau)],
        ['firstSeen', profile.first_seen_at ? formatDate(profile.first_seen_at, locale, timezone) : null],
        ['lastSeen', profile.last_seen_at ? formatRelative(profile.last_seen_at, locale) : null],
        ['merged', profile.merged_count > 0 ? t('contacts.profile.origin.mergedCount', { count: profile.merged_count }) : null],
    ];
    const known = rows.filter(([, value]) => value !== null && value !== undefined && value !== '');
    if (known.length === 0) return null;
    return (
        <Card>
            <CardHeader>
                <CardTitle as="h3">{t('contacts.profile.origin.title')}</CardTitle>
            </CardHeader>
            <CardContent>
                <DescriptionList items={known.map(([key, value]) => ({ label: t(`contacts.profile.origin.${key}`), value }))} />
            </CardContent>
        </Card>
    );
}
