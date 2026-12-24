import { useMemo } from 'react';
import { itemLock, locatePage, navContext, visibleSections, type NavLock } from '@/components/layout/nav';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Qué le falta a una pantalla para poder abrirse (el plan, la web o un canal), o null. A una pantalla cerrada no se lleva a nadie. */
export function useLockAt(base: string): (to: string) => NavLock | null {
    const { workspace } = useWorkspace();
    return useMemo(() => {
        const ctx = navContext(workspace);
        const visible = visibleSections(ctx);
        return (to) => {
            const item = locatePage(visible, ctx, `${base}/${to.replace(/\?.*$/, '')}`, base)?.item;
            return item ? itemLock(item, ctx) : null;
        };
    }, [workspace, base]);
}
