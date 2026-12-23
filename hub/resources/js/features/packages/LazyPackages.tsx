import type { ComponentProps } from 'react';
import { lazy, Suspense } from 'react';
import { lazyDialog } from '@/features/inbox/lazyDialog';
import type { SellDialogs } from './SellDialogs';

/** «Vender un paquete» y «Registrar una compra» se bajan la primera vez que se abren, no con el chat ni con el perfil. */
export const LazySellDialogs = lazyDialog<ComponentProps<typeof SellDialogs>>(() => import('./SellDialogs').then((m) => m.SellDialogs));

const Panel = lazy(() => import('./PurchasePanel').then((m) => ({ default: m.PurchasePanel })));

export function LazyPurchasePanel({ id, onClose }: { id: string | null; onClose: () => void }) {
    if (id === null) return null;
    return (
        <Suspense fallback={null}>
            <Panel id={id} onClose={onClose} />
        </Suspense>
    );
}
