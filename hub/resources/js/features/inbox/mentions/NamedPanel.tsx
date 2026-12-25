import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { SIDE_SECTIONS, SideSection } from '@/components/ui/side-section';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { websCan } from '@/lib/webs';
import { sellsOnline } from '../lib';
import { CartSection, OrderLine } from '../PanelPurchases';
import { ShipmentRow } from '../ShipmentRow';
import type { GuestPanel } from './types';

/**
 * El panel al lado del chat para quien solo nombraron en él (0.88.0): lo que sirve para responderle, sin el resto de su perfil. Lo recorta
 * el hub (`Support\NamedPanel`). `children`: el visitante, si el chat es de la web.
 */
export function NamedPanel({ conversationId, seed, data, children }: { conversationId: string; seed: string | undefined; data: GuestPanel; children?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const store = sellsOnline(workspace);
    const { contact, orders, cart } = data;
    return (
        <div className={cn(SIDE_SECTIONS, 'igr:text-support')}>
            <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                <Avatar name={contact.name} seed={seed} size="lg" />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:truncate igr:text-body igr:font-semibold">{contact.name}</p>
                    <p className="igr:truncate igr:text-muted-foreground">{[contact.phone, contact.city].filter(Boolean).join(' · ')}</p>
                </div>
            </div>
            {children}
            {store && cart ? <CartSection cart={cart} /> : null}
            {store && (orders.length > 0 || websCan(workspace, 'orders')) ? (
                <SideSection title={t('inbox.panel.lastOrders')}>
                    {orders.length > 0 ? (
                        <ul className="igr:divide-y">
                            {orders.map((o) => (
                                <li key={o.id} className="igr:space-y-2 igr:py-3 igr:first:pt-1 igr:last:pb-0">
                                    <OrderLine order={o} />
                                    {o.shipment ? <ShipmentRow conversationId={conversationId} shipment={o.shipment} /> : null}
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="igr:text-muted-foreground">{t('named.panel.none')}</p>
                    )}
                </SideSection>
            ) : null}
            <p className="igr:text-caption igr:text-pretty igr:text-muted-foreground">{t('named.panel.note')}</p>
        </div>
    );
}
