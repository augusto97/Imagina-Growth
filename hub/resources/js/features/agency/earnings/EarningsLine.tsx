import { HandCoins } from 'lucide-react';
import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { FxNote } from '@/components/ui/fx-note';
import { HelpTip } from '@/components/ui/help-tip';
import { Skeleton } from '@/components/ui/skeleton';
import type { AgencyEarningsAccount, Amount } from './api';
import { ChargesDue } from './ChargesDue';
import { monthBefore } from './model';
import { useEarningsText } from './text';

const ROW = 'igr:border-t igr:px-4 igr:py-3.5 igr:sm:px-5';

/**
 * Lo que gana la agencia, debajo de las cifras del mes de sus clientes y en la misma tarjeta (0.94.0, docs/diseno/para-la-agencia.md §5). En una frase
 * y no en otra franja: lo que queda, y de qué sale. Después, a quién le toca cobrarle y a quién le falta el precio. Solo lo ve quien es dueño de la
 * agencia; la app no le cobra a nadie por esto.
 */
export function EarningsLine({ account: a, named, onPrice }: { account: AgencyEarningsAccount; named: boolean; onPrice: (clients: string[]) => void }) {
    const { t, i18n } = useTranslation();
    const say = useEarningsText();
    const heading = useRef<HTMLHeadingElement>(null);
    const unpriced = a.clients.filter((c) => c.state === 'none').map((c) => c.id);
    const { total, cost } = a;
    const label = named ? t('agencyEarnings.titleOf', { agency: a.name }) : t('agencyEarnings.title');

    if (a.clients.length === 0 && a.income.length === 0) return null;
    // La primera vez no hay cuentas que mostrar: qué va a ver y por dónde empieza.
    if (unpriced.length === a.clients.length && a.income.length === 0) {
        return (
            <section aria-label={label} className={`${ROW} igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-3`}>
                <div className="igr:min-w-0 igr:flex-1 igr:basis-72">
                    <h2 className="igr:text-heading igr:font-semibold">{named ? label : t('agencyEarnings.empty.title')}</h2>
                    <p className="igr:mt-0.5 igr:max-w-3xl igr:text-support igr:text-muted-foreground">{t('agencyEarnings.empty.help')}</p>
                </div>
                <Button variant="soft" className="igr:max-sm:w-full" onClick={() => onPrice(unpriced)}>
                    <HandCoins aria-hidden />
                    {t('agencyEarnings.empty.action')}
                </Button>
            </section>
        );
    }

    // Con varias monedas y su tasa, el total en la de la agencia; sin tasa, cada una por su lado, sin sumarlas.
    const left: Amount[] = total ? [{ currency: total.currency, amount: total.left }] : a.left.length > 0 ? a.left : [{ currency: a.currency, amount: '0' }];
    const short = left.length === 1 && Number(left[0]?.amount) < 0;
    const income = a.income.length === 0 ? say.money({ currency: a.currency, amount: '0' }) : say.list(a.income);
    const spent = {
        count: cost.clients,
        n: say.number(cost.clients),
        cost: say.money({ currency: cost.currency, amount: cost.total }),
        plan: say.money({ currency: cost.currency, amount: cost.plan }),
        ai: say.money({ currency: cost.currency, amount: cost.ai }),
        month: say.month(cost.ai_month),
    };
    const facts = [
        total && a.income.length > 1 ? t('agencyEarnings.incomeTotal', { list: income, total: say.money({ currency: total.currency, amount: total.income }) }) : t('agencyEarnings.income', { list: income }),
        Number(cost.total) === 0 ? t('agencyEarnings.costNone') : t(Number(cost.ai) > 0 ? 'agencyEarnings.costWithAi' : 'agencyEarnings.cost', spent),
        a.last_month.length > 0 ? t('agencyEarnings.lastMonth', { month: say.month(monthBefore(a.month)), list: say.list(a.last_month) }) : null,
    ];
    const notes = [
        ...a.gone.map((g) => t(`agencyEarnings.gone.${g.why}`, { amount: say.money(g), name: g.name, date: say.day(g.on, a.today) })),
        ...(left.length > 1 ? [t('agencyEarnings.noRate')] : []),
        ...(cost.ai_unknown ? [t('agencyEarnings.aiUnknown', { month: spent.month })] : []),
    ];
    return (
        <>
            <section aria-label={label} className={`${ROW} igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-x-6 igr:gap-y-3`}>
                <div className="igr:min-w-0 igr:flex-1 igr:basis-80">
                    <div className="igr:flex igr:items-center igr:gap-1.5">
                        <h2 ref={heading} tabIndex={-1} className="igr:text-heading igr:font-semibold igr:tabular-nums igr:outline-none">
                            {named ? `${a.name}: ` : null}
                            {short ? t('agencyEarnings.short', { amount: say.money({ currency: left[0]?.currency ?? a.currency, amount: String(-Number(left[0]?.amount)) }) }) : t('agencyEarnings.leaves', { list: say.list(left) })}
                        </h2>
                        <HelpTip content={t('agencyEarnings.help')} label={t('agencyEarnings.helpLabel')} />
                    </div>
                    <p className="igr:mt-0.5 igr:max-w-4xl igr:text-support igr:text-muted-foreground igr:tabular-nums">{facts.filter(Boolean).join(' ')}</p>
                    <div className="igr:mt-1 igr:max-w-4xl igr:space-y-0.5 igr:text-caption igr:text-muted-foreground">
                        {notes.map((note) => (
                            <p key={note}>{note}</p>
                        ))}
                        <FxNote meta={total?.fx} locale={i18n.language} />
                        <p>{t('agencyEarnings.private')}</p>
                    </div>
                </div>
                {unpriced.length > 0 ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:text-support">
                        <span className="igr:text-muted-foreground">{t('agencyEarnings.missing', { count: unpriced.length })}</span>
                        <Button size="sm" variant="soft" onClick={() => onPrice(unpriced)}>
                            {t('agencyEarnings.missingAction', { count: unpriced.length })}
                        </Button>
                    </div>
                ) : null}
            </section>
            {a.due.length > 0 ? <ChargesDue account={a} className={ROW} onEmpty={() => heading.current?.focus()} /> : null}
        </>
    );
}

export function EarningsSkeleton() {
    return (
        <div aria-busy className={`${ROW} igr:space-y-2`}>
            <Skeleton className="igr:h-5 igr:w-56" />
            <Skeleton className="igr:h-3.5 igr:w-96 igr:max-w-full" />
        </div>
    );
}
