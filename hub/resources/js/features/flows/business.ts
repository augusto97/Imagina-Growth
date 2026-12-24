import type { Workspace } from '@/api/types';
import { sellsByChat } from '@/lib/webs';

/*
 * Tienda, servicios o los dos, con la misma regla que el menú (components/layout/nav.ts `itemVisible`): lo que eligió
 * el asistente (o implica la vertical); sin eso, lo que dicen los sitios (`capabilities`); sin ninguna señal, los dos.
 * Lo usan las pantallas de Mensajes para hablar como el negocio (nunca «carrito» ni «pedido» sin tienda, ni donde la tienda no los
 * manda, 0.95.0: ahí los grupos y los datos de un pedido saldrían siempre vacíos).
 */

export type BusinessKind = 'store' | 'services' | 'both';

export function businessKind(workspace: Pick<Workspace, 'business_type' | 'capabilities'>): BusinessKind {
    if (sellsByChat(workspace)) {
        return 'services';
    }
    const declared = workspace.business_type ?? null;
    if (declared === 'store' || declared === 'services' || declared === 'both') {
        return declared;
    }
    const caps = workspace.capabilities ?? null;
    if (caps?.store === true && caps.services !== true) {
        return 'store';
    }
    if (caps?.services === true && caps.store !== true) {
        return 'services';
    }
    return 'both';
}

/** ¿Algo para `audience` aplica a este negocio? */
export function servesAudience(kind: BusinessKind, audience: 'store' | 'services' | 'both'): boolean {
    return audience === 'both' || kind === 'both' || audience === kind;
}

interface GroupOption {
    id: string;
    is_system: boolean;
    audience?: 'store' | 'services' | null;
}

/**
 * Los grupos que se ofrecen para elegir (0.84.0, U24): los propios y los automáticos del tipo de negocio, en el orden en que
 * llegan. Uno ya elegido (`keep`) sale siempre, para poder quitarlo.
 */
export function businessGroups<T extends GroupOption>(groups: readonly T[], kind: BusinessKind, keep: readonly string[] = []): T[] {
    return groups.filter((g) => keep.includes(g.id) || servesAudience(kind, g.audience ?? 'both'));
}
