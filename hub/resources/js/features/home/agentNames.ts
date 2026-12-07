import type { TFunction } from 'i18next';
import type { AgentSales } from './types';

/* Aparte de api.ts para que quien solo trae los datos del Inicio (la bienvenida) no cargue los textos del Inicio. */

/**
 * El nombre de un agente en «Por agente»: «Sofía (principal)» para el principal con nombre propio, y «Principal» a
 * secas cuando ese ya es su nombre (sin «Principal (principal)»).
 */
export function agentSalesName(t: TFunction, a: Pick<AgentSales, 'key' | 'name'>): string {
    if (a.key !== 'main' || a.name.trim().toLocaleLowerCase() === t('home.sales.mainWord').toLocaleLowerCase()) {
        return a.name;
    }
    return t('home.sales.mainAgent', { name: a.name });
}
