import { create } from 'zustand';
import type { Ability } from '@/api/types';
import { itemLock, type NavContext, visibleSections } from '@/components/layout/nav';

/*
 * Crear desde ⌘K (0.84.0): una persona, una cita, un chat, un cobro, un caso (0.91.0) o una campaña sin buscar primero su pantalla. La cita y
 * la campaña van a la suya, con su diálogo abierto; las demás se abren encima de donde esté la persona (`QuickHost`).
 */

export type QuickDialog = 'contact' | 'chat' | 'charge' | 'case';
export type CreateKey = QuickDialog | 'booking' | 'quote' | 'campaign';

interface QuickState {
    what: QuickDialog | null;
    /** La pantalla donde se abrió: al irse de ella («Atrás») se cierra. */
    at: string | null;
    start: (what: QuickDialog, at: string) => void;
    close: () => void;
}

export const useQuick = create<QuickState>()((set) => ({
    what: null,
    at: null,
    start: (what, at) => set({ what, at }),
    close: () => set({ what: null, at: null }),
}));

/** Lo que esta persona puede crear en este negocio, en su orden: lo que su rol, el plan y las conexiones permiten hacer ya. */
export function createOptions(ctx: NavContext): CreateKey[] {
    const items = visibleSections(ctx).flatMap((s) => s.items);
    const ready = (key: string) => items.some((i) => i.key === key && itemLock(i, ctx) === null);
    const can = (ability: Ability) => ctx.abilities.includes(ability);
    const options: Record<CreateKey, boolean> = {
        contact: ready('contacts') && (can('editContacts') || can('useLeads')),
        booking: ready('agenda'),
        chat: ready('inbox'),
        charge: ready('inbox') && ctx.connections?.payments === true,
        // Cotizar (0.92.0): su hoja pregunta para quién y se abre encima de donde estás.
        quote: ready('leads') && can('useLeads'),
        case: ready('cases'),
        campaign: ready('campaigns') && can('manageMarketing'),
    };
    return (Object.keys(options) as CreateKey[]).filter((key) => options[key]);
}
