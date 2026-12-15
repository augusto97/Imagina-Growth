import type { ComponentProps } from 'react';
import { lazyDialog } from '@/features/inbox/lazyDialog';
import type { ChargeDialog } from './ChargeDialog';

/** «Cobrar» bajo demanda (0.51.0): el diálogo se baja la primera vez que se abre, no con la bandeja ni con el lead. */
export const LazyChargeDialog = lazyDialog<ComponentProps<typeof ChargeDialog>>(() => import('./ChargeDialog').then((m) => m.ChargeDialog));
