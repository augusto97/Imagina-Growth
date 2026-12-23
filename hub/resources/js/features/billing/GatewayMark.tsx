import type { MarkSize } from '@/components/ui/mark-tile';
import { type Service, ServiceGlyph, ServiceMark } from '@/components/ui/service-mark';
import type { GatewayKey } from './api';

const LOGO: Record<GatewayKey, Service> = { mercadopago: 'mercado_pago', paypal: 'paypal' };

/** El logo de la pasarela en su mosaico, junto a su nombre. */
export function GatewayMark({ provider, size = 'md' }: { provider: GatewayKey; size?: MarkSize }) {
    return <ServiceMark service={LOGO[provider]} size={size} />;
}

/** El nombre de la pasarela con su logo delante, para una fila de tabla o una línea de texto. */
export function GatewayName({ provider, name }: { provider: GatewayKey; name: string }) {
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:align-middle">
            <ServiceGlyph service={LOGO[provider]} className="igr:size-4" />
            {name}
        </span>
    );
}
