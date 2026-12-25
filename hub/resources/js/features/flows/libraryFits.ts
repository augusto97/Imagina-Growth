import type { Workspace } from '@/api/types';
import { sellsByChat } from '@/lib/webs';
import { businessKind, servesAudience } from './business';
import type { LibraryFlow } from './types';

/**
 * ¿Le sirve esta automatización de la biblioteca? La regla de «Para tu negocio». A quien vende en el chat (0.95.0, `sellsByChat`) le sirven las de seguir a quien
 * preguntó y las de tienda que no esperan un pedido; las de citas, solo si además atiende por citas.
 */
export function libraryFits(workspace: Pick<Workspace, 'business_type' | 'capabilities'>, flow: Pick<LibraryFlow, 'audience' | 'goal' | 'needs_orders' | 'trigger' | 'verticals'>): boolean {
    if (!sellsByChat(workspace)) {
        return servesAudience(businessKind(workspace), flow.audience);
    }
    const books = workspace.business_type === 'both' || (workspace.business_type == null && workspace.capabilities?.services === true);
    const starts = flow.trigger?.type === 'event' ? flow.trigger.event : flow.trigger?.type === 'watch' ? flow.trigger.moment : null;
    const appointment = flow.goal === 'appointments' || (starts ?? '').includes('appointment');
    return flow.needs_orders !== true && (books || (!appointment && flow.verticals === null));
}
