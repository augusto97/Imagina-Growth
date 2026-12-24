import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { SideSection } from '@/components/ui/side-section';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import type { ContactPanelData } from './types';

/* Lo que se muestra igual en el perfil completo (`ContactPanel`) y en el de quien solo nombraron en el chat (`mentions/NamedPanel`). */

/** El carrito que dejó o tiene abierto en la tienda. */
export function CartSection({ cart }: { cart: Omit<NonNullable<ContactPanelData['cart']>, 'restore_url'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <SideSection
            title={t('inbox.panel.cart')}
            action={<Badge variant={cart.status === 'abandoned' ? 'warning' : 'secondary'}>{t(`inbox.panel.cartStatus.${cart.status}`, { defaultValue: cart.status })}</Badge>}
        >
            <p className="igr:font-medium igr:tabular-nums">
                {t('inbox.panel.cartSummary', { count: cart.items_count, total: formatMoney(cart.subtotal, cart.currency ?? workspace.currency, workspace.locale) })}
            </p>
            <ul className="igr:mt-1 igr:text-muted-foreground">
                {cart.items.map((i, k) => (
                    <li key={k}>
                        {i.qty} × {i.name ?? '—'}
                    </li>
                ))}
            </ul>
        </SideSection>
    );
}

/** Un pedido en una línea: su número, en qué va y cuánto fue. */
export function OrderLine({ order }: { order: Pick<ContactPanelData['orders'][number], 'number' | 'status' | 'total' | 'currency'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
            <span className="igr:min-w-0">
                <span className="igr:font-medium">#{order.number ?? '—'}</span>
                <span className="igr:text-muted-foreground"> · {t(`orderStatus.${order.status}`, { defaultValue: order.status })}</span>
            </span>
            <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">{formatMoney(order.total, order.currency ?? workspace.currency, workspace.locale)}</span>
        </div>
    );
}
