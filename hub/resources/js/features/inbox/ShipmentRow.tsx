import { ExternalLink, Truck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useMedia, XL_QUERY } from '@/hooks/useMedia';
import { toast } from '@/stores/toast';
import { sendTextToComposer } from './chatBus';
import { type ShipmentFacts, shipmentLine, shipmentMessage, shipmentTone } from './shipment';

/** El envío de un pedido en «Últimos pedidos» (0.49.0): en qué va, la guía, la novedad y el enlace para seguirlo. */
export function ShipmentRow({ conversationId, shipment }: { conversationId: string; shipment: ShipmentFacts }) {
    const { t } = useTranslation();
    const line = shipmentLine(shipment);
    // Donde el panel tapa el chat (celular y tableta), se dice que el texto ya quedó en la caja.
    const beside = useMedia(XL_QUERY);
    const toChat = () => {
        const text = shipmentMessage(shipment, { intro: t('inbox.panel.shipment.intro'), follow: t('inbox.panel.shipment.follow') });
        if (!sendTextToComposer(conversationId, text)) toast.info(t('inbox.panel.shipment.notNow'));
        else if (!beside) toast.success(t('inbox.panel.shipment.placed'));
    };
    return (
        <div className="igr:space-y-1.5" data-testid="order-shipment">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <Truck className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                <Badge variant={shipmentTone(shipment.status)}>{shipment.status_label}</Badge>
                {line !== '' ? <span className="igr:truncate igr:text-caption igr:text-muted-foreground">{line}</span> : null}
            </div>
            {shipment.detail ? <p className="igr:text-caption igr:text-warning">{shipment.detail}</p> : null}
            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                <Button size="sm" variant="outline" className="igr:pointer-coarse:h-10" onClick={toChat}>
                    {t('inbox.panel.shipment.toChat')}
                </Button>
                <Button asChild size="sm" variant="ghost" className="igr:pointer-coarse:h-10">
                    <a href={shipment.tracking_page} target="_blank" rel="noopener noreferrer">
                        {t('inbox.panel.shipment.open')}
                        <ExternalLink aria-hidden />
                    </a>
                </Button>
            </div>
        </div>
    );
}
