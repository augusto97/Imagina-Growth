import { HandCoins } from 'lucide-react';
import { useId, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { FxNote } from '@/components/ui/fx-note';
import { HelpTip } from '@/components/ui/help-tip';
import { Skeleton } from '@/components/ui/skeleton';
import { formatNumber } from '@/lib/format';
import type { AgencyEarningsAccount, Amount } from './api';
import { ChargesDue } from './ChargesDue';
import { monthBefore } from './model';
import { useEarningsText } from './text';

/**
 * «Lo que ganas con tus clientes» (0.94.0, docs/diseno/para-la-agencia.md §5): lo que entra en el mes, lo que cuesta y lo que queda, a quién le toca
 * cobrarle y a quién le falta el precio. Solo la ve quien es dueño de la agencia; la app no le cobra a nadie por esto.
 */
export function EarningsCard({ account, named, onPrice }: { account: AgencyEarningsAccount; named: boolean; onPrice: (clients: string[]) => void }) {
    const { t } = useTranslation();
    const say = useEarningsText();
    const title = useId();
    const heading = useRef<HTMLHeadingElement>(null);
    const unpriced = account.clients.filter((c) => c.state === 'none').map((c) => c.id);
    const name = named ? t('agencyEarnings.titleOf', { agency: account.name }) : t('agencyEarnings.title');

    if (account.clients.length === 0 && account.income.length === 0) return null;
    // La primera vez no hay cuentas que mostrar: qué va a ver y por dónde empieza.
    if (unpriced.length === account.clients.length && account.income.length === 0) {
        return (
            <Card className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-3 igr:p-4 igr:sm:p-5">
                <div className="igr:min-w-0 igr:flex-1 igr:basis-72">
                    <h2 className="igr:text-heading igr:font-semibold">{named ? name : t('agencyEarnings.empty.title')}</h2>
                    <p className="igr:mt-0.5 igr:max-w-3xl igr:text-support igr:text-muted-foreground">{t('agencyEarnings.empty.help')}</p>
                </div>
                <Button variant="soft" className="igr:max-sm:w-full" onClick={() => onPrice(unpriced)}>
                    <HandCoins aria-hidden />
                    {t('agencyEarnings.empty.action')}
                </Button>
            </Card>
        );
    }
    return (
        <Card role="region" aria-labelledby={title} className="igr:overflow-hidden">
            <CardHeading
                title={
                    <span ref={heading} id={title} tabIndex={-1} className="igr:outline-none">
                        {name}
                    </span>
                }
                description={t('agencyEarnings.private', { month: say.month(account.month) })}
                help={<HelpTip content={t('agencyEarnings.help')} label={t('agencyEarnings.helpLabel')} />}
            />
            <Figures account={account} label={name} />
            <Notes account={account} />
            <div className={CARD_ROWS}>
                {account.due.length > 0 ? <ChargesDue account={account} onEmpty={() => heading.current?.focus()} /> : null}
                {unpriced.length > 0 ? (
                    <div className={`${CARD_ROW} igr:justify-between igr:text-support`}>
                        <p className="igr:min-w-0 igr:text-muted-foreground">{t('agencyEarnings.missing', { count: unpriced.length })}</p>
                        <Button size="sm" variant="soft" onClick={() => onPrice(unpriced)}>
                            {t('agencyEarnings.missingAction', { count: unpriced.length })}
                        </Button>
                    </div>
                ) : null}
            </div>
        </Card>
    );
}

/** Entra, cuesta y queda. Con varias monedas, todo pasado a la de la agencia y debajo lo de cada una; sin tasa de cambio, cada una por su lado. */
function Figures({ account: a, label }: { account: AgencyEarningsAccount; label: string }) {
    const { t, i18n } = useTranslation();
    const say = useEarningsText();
    const { total, cost } = a;
    const zero: Amount = { currency: a.currency, amount: '0' };
    // Sin total, la cifra es la de su moneda y las demás van debajo, sin sumarlas.
    const shown = (all: Amount[], sum: string | undefined): { value: Amount; rest: string | null } => {
        if (total && sum !== undefined) return { value: { currency: total.currency, amount: sum }, rest: all.length > 1 || all[0]?.currency !== total.currency ? say.list(all) : null };
        const [main = zero, ...others] = all;
        return { value: main, rest: others.length > 0 ? t('agencyEarnings.plus', { list: say.list(others) }) : null };
    };
    const income = shown(a.income, total?.income);
    const left = shown(a.left, total?.left);
    const n = formatNumber(cost.clients, i18n.language);
    const plan = Number(cost.ai) > 0 ? 'costWithAi' : 'costHint';
    const spent = Number(cost.total) > 0;
    const costHint = spent
        ? t(`agencyEarnings.${plan}`, { count: cost.clients, n, plan: say.money({ currency: cost.currency, amount: cost.plan }), ai: say.money({ currency: cost.currency, amount: cost.ai }), month: say.month(cost.ai_month) })
        : t('agencyEarnings.costNone');
    return (
        <FigureStrip bleed label={label}>
            <FigureItem
                size="lg"
                label={t('agencyEarnings.income')}
                value={say.money(income.value)}
                hint={[income.rest, a.last_month.length > 0 ? t('agencyEarnings.lastMonth', { month: say.month(monthBefore(a.month)), list: say.list(a.last_month) }) : null].filter(Boolean).join(' · ') || undefined}
            />
            <FigureItem size="lg" label={t('agencyEarnings.cost')} value={say.money(total ? { currency: total.currency, amount: total.cost } : { currency: cost.currency, amount: cost.total })} hint={costHint} />
            <FigureItem size="lg" label={t('agencyEarnings.left')} value={say.money(left.value)} hint={total ? undefined : (left.rest ?? undefined)} tone={Number(left.value.amount) < 0 ? 'warning' : undefined} />
        </FigureStrip>
    );
}

/** Lo que hay que saber para entender las cifras: con qué tasa se pasaron, qué falta y quién se fue y todavía cuenta este mes. */
function Notes({ account: a }: { account: AgencyEarningsAccount }) {
    const { t, i18n } = useTranslation();
    const say = useEarningsText();
    const several = new Set([...a.income, ...a.left].map((x) => x.currency)).size > 1;
    const notes = [
        ...a.gone.map((g) => t(`agencyEarnings.gone.${g.why}`, { amount: say.money(g), name: g.name, date: say.day(g.on, a.today) })),
        ...(several && !a.total ? [t('agencyEarnings.noRate')] : []),
        ...(a.cost.ai_unknown ? [t('agencyEarnings.aiUnknown', { month: say.month(a.cost.ai_month) })] : []),
    ];
    if (notes.length === 0 && !a.total?.fx) return null;
    return (
        <div className="igr:space-y-1 igr:border-t igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
            {notes.map((note) => (
                <p key={note}>{note}</p>
            ))}
            <FxNote meta={a.total?.fx} locale={i18n.language} />
        </div>
    );
}

export function EarningsSkeleton() {
    return (
        <Card aria-busy className="igr:overflow-hidden">
            <div className="igr:space-y-2 igr:p-4 igr:sm:p-5">
                <Skeleton className="igr:h-4 igr:w-56" />
                <Skeleton className="igr:h-3 igr:w-72 igr:max-w-full" />
            </div>
            <FigureStrip bleed>
                {[0, 1, 2].map((i) => (
                    <FigureItem key={i} size="lg" label={<Skeleton className="igr:h-3 igr:w-24" />} value={<Skeleton className="igr:mt-1 igr:h-6 igr:w-20" />} />
                ))}
            </FigureStrip>
        </Card>
    );
}
