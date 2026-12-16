import type { ModelRun } from './api';

/** Valores del resumen de un modelo; la hora de cada canal en palabras («10 h» o «sin datos aún»), nunca «— h». */
export function summaryValues(run: ModelRun, hourText: (hour: number | string | null) => string): Record<string, number | string> {
    const m = run.metrics;
    const channels = run.params?.channels ?? {};
    return {
        contacts: m.contacts ?? m.contacts_with_hour ?? 0,
        transitions: m.transitions ?? 0,
        withChannel: m.contacts_with_channel ?? 0,
        whatsapp: hourText(channels.whatsapp ?? null),
        email: hourText(channels.email ?? null),
    };
}
