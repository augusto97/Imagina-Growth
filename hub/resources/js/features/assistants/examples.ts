import type { Workspace } from '@/api/types';

/** De qué son los ejemplos de «Qué pedirle» (`assistants.ask.<clase>`). */
export type ExampleKind = 'leads' | 'sales' | 'setup' | 'agent';

/** Solo lo que esa persona puede hacer desde Claude o ChatGPT, que es lo mismo que en el panel: a un asesor no le sale lo de las ventas. */
export function exampleKinds(workspace: Pick<Workspace, 'abilities' | 'modules'>): ExampleKind[] {
    const can = workspace.abilities;
    const kinds: ExampleKind[] = [];
    if (can.includes('useLeads') && (workspace.modules === undefined || workspace.modules.includes('services'))) kinds.push('leads');
    if (can.includes('viewDashboards')) kinds.push('sales', 'setup');
    if (can.includes('useInbox')) kinds.push('agent');
    return kinds;
}
