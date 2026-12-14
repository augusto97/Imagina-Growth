import type { ComponentProps } from 'react';
import { lazyDialog } from './lazyDialog';
import type { CouponDialog, ProductDialog, TemplateDialog } from './SellDialogs';

/**
 * Plantilla, productos y cupón bajo demanda (0.42.0): `SellDialogs` (la búsqueda del catálogo, el carrito y las fotos)
 * se baja la primera vez que se abre uno de los tres, no con la bandeja.
 */
const loadSell = () => import('./SellDialogs');

export const LazyTemplateDialog = lazyDialog<ComponentProps<typeof TemplateDialog>>(() => loadSell().then((m) => m.TemplateDialog));
export const LazyProductDialog = lazyDialog<ComponentProps<typeof ProductDialog>>(() => loadSell().then((m) => m.ProductDialog));
export const LazyCouponDialog = lazyDialog<ComponentProps<typeof CouponDialog>>(() => loadSell().then((m) => m.CouponDialog));
