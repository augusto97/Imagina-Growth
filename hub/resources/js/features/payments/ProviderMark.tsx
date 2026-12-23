import { CreditCard } from 'lucide-react';
import { IconTile } from '@/components/ui/icon-tile';
import { ServiceMark } from '@/components/ui/service-mark';
import type { PaymentProvider } from './api';

/** El logo de una pasarela junto a su nombre escrito (0.84.0). Wompi no tiene uno exacto que podamos usar: conserva su ícono. */
export function ProviderMark({ provider }: { provider: PaymentProvider }) {
    return provider === 'mercadopago' ? <ServiceMark service="mercado_pago" size="sm" /> : <IconTile icon={CreditCard} tone="emerald" size="sm" />;
}
