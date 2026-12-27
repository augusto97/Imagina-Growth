import { itemVisible, navContext } from '@/components/layout/nav';
import { useWorkspace } from '@/hooks/useWorkspace';
import { websCan } from '@/lib/webs';

/**
 * ¿Tienda, servicios o los dos? Lo mismo que decide el menú (`workspace.business_type`; si no, las capacidades): una
 * pantalla de En tu web muestra lo de tienda (cupón, carrito, ventas) solo si aplica. Sin saberlo, los dos. `orders` (0.95.0): la tienda
 * manda sus pedidos, así que se puede decir cuánto vendió cada widget.
 */
export function useAudience(): { store: boolean; services: boolean; orders: boolean } {
    const { workspace } = useWorkspace();
    const ctx = navContext(workspace);
    const store = itemVisible({ audience: 'store' }, ctx);
    return { store, services: itemVisible({ audience: 'services' }, ctx), orders: store && websCan(workspace, 'orders') };
}
