import type { Group } from './types';

/*
 * Ideas para empezar (0.61.0): grupos útiles armados de antemano que la lista muestra con su conteo real (la vista previa
 * del hub) cuando el negocio todavía no tiene grupos propios. «Crear este grupo» abre el constructor con las condiciones
 * puestas. Solo condiciones de MariaDB (rápidas): nada que dependa de la navegación. Lógica pura, probada en ideas.test.ts.
 */

export type IdeaKey = 'oneOrder' | 'lapsed' | 'askedNoPurchase' | 'whatsapp' | 'wroteNoLead' | 'birthday' | 'hotLeads';

export interface GroupIdea {
    key: IdeaKey;
    definition: Group;
}

const and = (...conditions: Group['conditions']): Group => ({ op: 'and', conditions });

const IDEAS: Record<IdeaKey, Group> = {
    oneOrder: and({ type: 'purchase', field: 'orders_count', operator: 'eq', value: 1 }),
    lapsed: and({ type: 'purchase', field: 'last_order_at', operator: 'more_than_days_ago', value: 90 }),
    askedNoPurchase: and({ type: 'chat', field: 'asked_no_purchase', operator: 'days', value: 7 }),
    whatsapp: and({ type: 'consent', channel: 'whatsapp', purpose: 'marketing', status: 'granted' }),
    wroteNoLead: and(
        { type: 'chat', field: 'wrote', channel: 'any', operator: 'ever', window: { kind: 'last_days', days: 30 } },
        { type: 'lead', field: 'has_open_lead', operator: 'is_false' },
    ),
    birthday: and({ type: 'attribute', field: 'birthday', operator: 'this_month' }),
    hotLeads: and({ type: 'lead', field: 'open_temperature', operator: 'eq', value: 'hot' }),
};

/** Las ideas que aplican al negocio: compras en una tienda; procesos y citas en servicios. Cuatro como mucho. */
export function groupIdeas(store: boolean, services: boolean): GroupIdea[] {
    const keys: IdeaKey[] = store ? ['oneOrder', 'lapsed', 'askedNoPurchase', 'whatsapp'] : services ? ['hotLeads', 'wroteNoLead', 'birthday', 'whatsapp'] : ['whatsapp', 'birthday'];
    return keys.map((key) => ({ key, definition: IDEAS[key] }));
}
