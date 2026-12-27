import { useTranslation } from 'react-i18next';
import { chargeWhen } from '@/features/charges/charges';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { gapOf, whyKeys } from './model';
import type { BankCandidate, BankPayment } from './types';

/** La fecha corta, como en «Cobros»: sin el año si es este. */
export function useWhen(): (iso: string) => string {
    const { workspace } = useWorkspace();
    const now = useNow();
    return (iso) => chargeWhen(iso, workspace.locale, workspace.timezone, now);
}

/** Por qué se propone uno, en palabras: el comprobante, el nombre, si el valor es justo o cuánto falta, y desde cuándo espera. */
export function useWhy(p: Pick<BankPayment, 'amount' | 'currency'>): (c: BankCandidate) => string[] {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = useWhen();
    return (c) => {
        const gap = gapOf(p.amount, c);
        const money = (v: number) => formatMoney(v, p.currency ?? workspace.currency, workspace.locale);
        const value = c.paid ? 'paid' : c.expects === null ? null : gap === null ? 'exact' : Number(gap) > 0 ? 'short' : 'over';
        return [
            value !== null ? t(`bankNotices.why.${value}`, { amount: gap !== null ? money(Math.abs(Number(gap))) : '' }) : null,
            ...whyKeys(c).map((k) => t(`bankNotices.why.${k}`)),
            c.kind === 'quote' && c.agreed ? t('bankNotices.why.agreed') : null,
            c.since !== null && !c.paid ? t('bankNotices.why.since', { when: when(c.since) }) : null,
        ].filter((x) => x !== null);
    };
}
