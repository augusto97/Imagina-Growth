import { useTranslation } from 'react-i18next';
import { formatMoney, formatNumber } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import type { Amount, Every } from './api';

/** Cómo se dicen los valores y las fechas de la cuenta de la agencia. Las fechas son días de su calendario, sin hora: se leen en UTC al mediodía. */
export function useEarningsText() {
    const { t, i18n } = useTranslation();
    const locale = i18n.language;
    const date = (iso: string, options: Intl.DateTimeFormatOptions) => dateTimeFormat(locale, { timeZone: 'UTC', ...options }).format(new Date(`${iso}T12:00:00Z`));
    const money = (a: Amount) => formatMoney(a.amount, a.currency, locale);
    return {
        money,
        number: (n: number) => formatNumber(n, locale),
        /** «$600.000, US$100,00 y MXN 3.000,00»: cada moneda por su lado. */
        list: (amounts: Amount[]) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(amounts.map(money)),
        /** «5 de diciembre»; con el año si no es el de `near`. */
        day: (iso: string, near: string) => date(iso, { day: 'numeric', month: 'long', ...(iso.slice(0, 4) === near.slice(0, 4) ? {} : { year: 'numeric' }) }),
        /** «diciembre», de un AAAA-MM. */
        month: (month: string) => date(`${month}-15`, { month: 'long' }),
        /** «cobras $400.000 al mes». */
        charge: (a: Amount & { every: Every }) => t(`agencyEarnings.charge.${a.every}`, { amount: money(a) }),
    };
}
