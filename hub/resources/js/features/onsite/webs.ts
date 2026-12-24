import type { OnsiteOptions, WidgetKind } from './types';

/*
 * Qué puede salir en las webs del negocio (0.95.0, `WidgetSites` en el hub, docs/diseno/en-cualquier-web.md §3 y §5): lo que no puede en
 * ninguna no se ofrece, y el editor dice en cuáles de las elegidas no va a salir y por qué. Con un dato que falta, todo como siempre. En
 * un WordPress con el plugin manda su versión (`pluginNotice`): aquí no se dice nada de él.
 */
type Webs = Pick<OnsiteOptions, 'sites' | 'needs' | 'coupons'>;
type Web = OnsiteOptions['sites'][number];

const withPlugin = (web: Pick<Web, 'can'>) => !Array.isArray(web.can) || web.can.includes('commands');

const lacks = (options: Webs, kind: WidgetKind, web: Web): boolean => {
    const need = options.needs?.[kind];
    return need !== undefined && Array.isArray(web.can) && !web.can.includes(need);
};

/** ¿Este tipo sale al menos en una de sus webs? */
export function kindWorks(options: Webs, kind: WidgetKind): boolean {
    return options.sites.length === 0 || options.sites.some((web) => !lacks(options, kind, web));
}

/** ¿Alguna de sus webs puede crear cupones? */
export const couponsWork = (options: Pick<Webs, 'coupons'>): boolean => options.coupons !== false;

/** Por qué no sale: promete un cupón que ahí nadie crea, o necesita la tienda (`store`) o sus puntos y referidos (`loyalty`). */
export type LeftOutReason = 'coupon' | 'store' | 'loyalty';

export interface LeftOut {
    webs: string[];
    reason: LeftOutReason;
    /** En ninguna de las elegidas. */
    everywhere: boolean;
}

/** Las webs elegidas (`siteId`, o todas) donde el widget no va a salir aunque se publique; null si sale en todas. */
export function leftOut(options: Webs | undefined, kind: WidgetKind, siteId: string | null, givesCoupon: boolean): LeftOut | null {
    const chosen = (options?.sites ?? []).filter((web) => web.status === 'connected' && (siteId === null || web.id === siteId));
    if (!options || chosen.length === 0) return null;
    const without = chosen.filter((web) => !withPlugin(web) && lacks(options, kind, web));
    if (without.length > 0) {
        return { webs: without.map((web) => web.name), reason: kind === 'referral_welcome' ? 'loyalty' : 'store', everywhere: without.length === chosen.length };
    }
    const noCoupon = givesCoupon ? chosen.filter((web) => !withPlugin(web) && web.coupons === false) : [];
    return noCoupon.length > 0 ? { webs: noCoupon.map((web) => web.name), reason: 'coupon', everywhere: noCoupon.length === chosen.length } : null;
}

/** Con qué se pone algo dentro de una página en las webs elegidas: con el plugin, su código corto; en las demás, la etiqueta que llena la línea de código. */
export function embedWays(sites: readonly Pick<Web, 'id' | 'can'>[], siteId: string | null): { wordpress: boolean; html: boolean } {
    const chosen = sites.filter((web) => siteId === null || web.id === siteId);
    return { wordpress: chosen.length === 0 || chosen.some(withPlugin), html: chosen.some((web) => !withPlugin(web)) };
}
