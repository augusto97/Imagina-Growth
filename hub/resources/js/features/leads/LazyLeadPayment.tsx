import type { ComponentProps } from 'react';
import { lazyDialog } from '@/features/inbox/lazyDialog';
import type { LeadPaymentDialog } from './LeadPaymentDialog';

/** «Anotar un pago» bajo demanda: se baja la primera vez que se abre, no con el tablero ni con la bandeja. */
export const LazyLeadPayment = lazyDialog<ComponentProps<typeof LeadPaymentDialog>>(() => import('./LeadPaymentDialog').then((m) => m.LeadPaymentDialog));
