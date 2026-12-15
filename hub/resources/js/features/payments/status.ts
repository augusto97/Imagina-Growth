import type { CardStatus } from '@/features/connections/hub';
import type { PaymentsData } from './api';

/*
 * Cobros (0.51.0): el estado de la tarjeta de Conexiones. Aparte de `payments.ts` para que el chat y el lead no carguen
 * Conexiones.
 */

/** La tarjeta: sin cuenta, una cuenta que falló (llaves cambiadas) o lista, con la pasarela que cobra. */
export function paymentsStatus(data: PaymentsData | undefined): CardStatus | undefined {
    if (!data) return undefined;
    if (data.accounts.length === 0) return { tone: 'off', label: 'paymentsOff' };
    if (data.accounts.some((a) => a.status === 'error')) return { tone: 'attention', label: 'paymentsError' };
    const main = data.accounts.find((a) => a.is_default) ?? data.accounts[0];
    return { tone: 'on', label: main?.mode === 'test' ? 'paymentsTest' : 'paymentsOn', detail: data.accounts.map((a) => a.provider_label).join(' · ') };
}
