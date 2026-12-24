import { ApiError } from '@/lib/api';
import { proposedMinutes, type TeamStatus } from './teamStatus';

/** El hub de mentira para el estado de una persona (0.88.0): contesta como `InboxStatusController`, con su hora, su versión y el choque. */
export interface StatusHub {
    status: TeamStatus | null;
    back_at: string | null;
    version: string;
    by: string | null;
    agent: boolean;
    team: boolean;
    /** Cuánto adelanta su reloj al de este aparato. */
    ahead: number;
    sent: Record<string, unknown>[];
    show: () => Record<string, unknown>;
    beat: () => Record<string, unknown>;
    save: (body: Record<string, unknown>) => Record<string, unknown>;
    /** Lo cambia otro aparato u otra persona. */
    move: (status: TeamStatus, back_at?: string | null, by?: string | null) => void;
}

export function statusHub(over: Partial<Pick<StatusHub, 'status' | 'back_at' | 'agent' | 'team' | 'by' | 'ahead'>> = {}): StatusHub {
    let changes = 0;
    const hub: StatusHub = {
        status: null, back_at: null, version: 'none', by: null, agent: true, team: true, ahead: 0, sent: [],
        beat: () => ({ status: hub.status, back_at: hub.back_at, version: hub.version, by: hub.by, now: new Date(Date.now() + hub.ahead).toISOString() }),
        show: () => ({ ...hub.beat(), agent: hub.agent, team: hub.team }),
        move: (status, back_at = null, by = null) => {
            changes += 1;
            Object.assign(hub, { status, back_at, by, version: `v${changes}` });
        },
        save: (body) => {
            hub.sent.push(body);
            if (body.seen !== undefined && body.seen !== hub.version) {
                throw new ApiError(409, 'server', 'Ya habías cambiado tu estado en otro dispositivo.', {}, { message: 'Ya habías cambiado tu estado en otro dispositivo.', data: hub.show() });
            }
            const status = body.status as TeamStatus;
            const minutes = (body.minutes as number | undefined) ?? proposedMinutes(status);
            hub.move(status, minutes === null ? null : new Date(Date.now() + hub.ahead + minutes * 60_000).toISOString());
            return hub.show();
        },
        ...over,
    };
    if (hub.status !== null) hub.version = 'v0';
    return hub;
}
