import { type QueryClient, useMutation, useMutationState, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useSyncExternalStore } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { usePollInterval, usePrivateChannel, useRealtimeBack } from '@/lib/realtime';
import { toast } from '@/stores/toast';
import { inboxKeys } from './api';
import { proposedMinutes, type StatusChoice, type TeamStatus } from './teamStatus';

/*
 * Mi estado (0.88.0, docs/diseno/equipo-en-orden.md §6). Vale para todos mis aparatos porque lo guarda el hub: aquí solo se muestra lo que
 * él dijo, encima de eso el cambio que va en camino, y una copia en el navegador para pintarlo enseguida al abrir. Hasta la 0.87.0 cada
 * navegador guardaba el suyo, y una pausa en el computador no apagaba el celular.
 *
 * - Se pone al día con el aviso en vivo (`inbox.people`), con lo que contesta el latido, al volver a la app y, si no hay más, cada tanto.
 * - Lo último que toca la persona es lo que queda: los cambios salen de uno en uno. Sin conexión no se queda esperando para salir solo más
 *   tarde: se dice que no se pudo y se vuelve a ver lo que tiene el hub.
 * - De dos respuestas que llegan cruzadas vale la más nueva (`now` del hub), y ninguna pisa un cambio hecho aquí mientras venía.
 */

/** Lo que dice el hub (`TeamStatus::mine`). */
interface Said {
    /** null: todavía no ha elegido ninguno. */
    status: TeamStatus | null;
    back_at: string | null;
    /** Cambia con cada cambio: los botones de una pregunta la mandan para no pisar uno que no se ha visto. */
    version: string;
    /** Quién se lo puso, si fue otra persona. */
    by: string | null;
    now: string;
    /** Atiende chats en este negocio (quien entra como soporte, no) y lo hace con alguien más. */
    agent?: boolean;
    team?: boolean;
}

export interface MyStatus extends Said {
    agent: boolean;
    team: boolean;
    /** Cuánto adelanta el reloj del hub al de este aparato: un celular con la hora corrida no pregunta antes de tiempo. */
    offset: number;
}

export interface StatusChange {
    status: StatusChoice;
    /** Hasta cuándo: en minutos desde ahora o a una hora («14:00», la del negocio). Sin ninguno, lo que propone el estado. */
    minutes?: number;
    at?: string;
    seen?: string;
}

/** `quiet`: no lo pidió la persona, así que si falla no se dice nada. */
type Order = StatusChange & { quiet?: boolean };

/** Menos de un minuto: con la pestaña en segundo plano el navegador revisa los relojes una vez por minuto, y la marca del hub vence a los 2. */
export const HEARTBEAT_MS = 45_000;

const orderKey = (ws: string) => ['ws', ws, 'inbox', 'status-change'] as const;
const copyKey = (ws: string, user: string) => `igr:inbox:status:${ws}:${user}`;
/** Donde vivía «Disponible» hasta la 0.87.0. */
const oldKey = (ws: string) => `igr:inbox:available:${ws}`;

/** Cuenta los cambios hechos aquí: lo que se pidió antes de uno ya no vale. */
let touched = 0;

function parse(raw: string | null): MyStatus | undefined {
    try {
        const copy = JSON.parse(raw ?? 'null') as MyStatus | null;
        return copy && typeof copy.version === 'string' && typeof copy.now === 'string' ? copy : undefined;
    } catch {
        return undefined;
    }
}

/** Sin almacenamiento (navegación privada estricta) se espera la respuesta del hub, y ya. */
function stored<T>(read: () => T): T | undefined {
    try {
        return read();
    } catch {
        return undefined;
    }
}

/** Anota lo que dijo el hub, salvo que ya se sepa algo más nuevo. El latido no dice si la persona atiende aquí: eso queda como estaba. */
function keep(qc: QueryClient, ws: string, said: Said): void {
    qc.setQueryData<MyStatus>(inboxKeys.status(ws), (known) => {
        if (known !== undefined && said.now < known.now) return known;
        if (known === undefined && said.agent === undefined) return undefined;
        return { agent: false, team: false, ...known, ...said, offset: Date.parse(said.now) - Date.now() };
    });
}

function useKnown(ws: string, poll: number | false = false) {
    const qc = useQueryClient();
    const user = useWorkspace().me.user.id;
    return useQuery({
        queryKey: inboxKeys.status(ws),
        queryFn: async ({ signal }) => {
            const before = touched;
            const said = (await api.get<{ data: Said }>(`${wsPath(ws)}/inbox/status`, signal)).data;
            const known = qc.getQueryData<MyStatus>(inboxKeys.status(ws));
            const fresh: MyStatus = { ...said, agent: said.agent === true, team: said.team === true, offset: Date.parse(said.now) - Date.now() };
            return known !== undefined && (touched !== before || said.now < known.now) ? { ...known, agent: fresh.agent, team: fresh.team } : fresh;
        },
        // Lo último que se vio en este navegador, mientras contesta: sin esto el menú y las pestañas saltan al abrir.
        initialData: () => parse(stored(() => localStorage.getItem(copyKey(ws, user))) ?? null),
        initialDataUpdatedAt: 0,
        // Mientras está «Disponible» lo dice el latido, y quien no atiende aquí no tiene ninguno.
        refetchInterval: (query) => (quiet(query.state.data) ? false : poll),
        refetchOnWindowFocus: (query) => (quiet(query.state.data) ? false : 'always'),
    });
}

const quiet = (mine: MyStatus | undefined) => mine !== undefined && (!mine.agent || mine.status === 'available');

/** ¿Ya contestó el hub, o es la copia de la última vez? Lo que se hace solo (lo que tocó en un aviso) espera a que conteste. */
export function useStatusSure(ws: string): boolean {
    return useKnown(ws).dataUpdatedAt > 0;
}

/** Mi estado como se ve: lo que dijo el hub y, encima, el cambio que va en camino. Sin él, todavía no se sabe. */
export function useMyStatus(ws: string): MyStatus | undefined {
    const known = useKnown(ws).data;
    const sent = useMutationState({
        filters: { mutationKey: orderKey(ws), status: 'pending' },
        select: (m) => ({ ...(m.state.variables as Order), submitted: m.state.submittedAt }),
    }).at(-1);
    return useMemo(() => {
        if (known === undefined || sent === undefined) return known;
        const minutes = sent.minutes ?? (sent.at === undefined ? proposedMinutes(sent.status) : null);
        return { ...known, status: sent.status, back_at: minutes === null ? null : new Date(sent.submitted + known.offset + minutes * 60_000).toISOString(), by: null };
    }, [known, sent]);
}

/** ¿Me llegan chats nuevos y llamadas? */
export function useImAvailable(ws: string): boolean {
    const mine = useMyStatus(ws);
    return mine?.agent === true && mine.status === 'available';
}

/** ¿Ya es la hora en que dijo que volvía? Un equipo dormido no cuenta el tiempo: se mira cada poco y al volver a la app. */
export function useBackDue(mine: MyStatus | undefined): boolean {
    const at = mine?.back_at && proposedMinutes(mine.status) !== null ? Date.parse(mine.back_at) - mine.offset : null;
    const subscribe = useCallback(
        (onChange: () => void) => {
            if (at === null) return () => undefined;
            const timer = window.setInterval(onChange, 15_000);
            const exact = window.setTimeout(onChange, Math.max(0, at - Date.now()) + 50);
            document.addEventListener('visibilitychange', onChange);
            return () => {
                window.clearInterval(timer);
                window.clearTimeout(exact);
                document.removeEventListener('visibilitychange', onChange);
            };
        },
        [at],
    );
    return useSyncExternalStore(subscribe, () => at !== null && Date.now() >= at);
}

export function useSetMyStatus(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    return useMutation({
        mutationKey: orderKey(ws),
        scope: { id: `inbox-status:${ws}` },
        networkMode: 'always',
        mutationFn: ({ status, minutes, at, seen }: Order) => api.put<{ data: Said }>(`${wsPath(ws)}/inbox/status`, { status, minutes, at, seen }).then((r) => r.data),
        onMutate: () => {
            touched += 1;
            return qc.cancelQueries({ queryKey: inboxKeys.status(ws) });
        },
        onSuccess: (said) => keep(qc, ws, said),
        onError: (error, { quiet, at }) => {
            const known = isApiError(error) && error.status === 409 ? (error.body as { data?: Said } | null)?.data : undefined;
            if (known !== undefined) keep(qc, ws, known);
            // Pudo llegar al hub aunque no llegara la respuesta: se le pregunta cómo quedó.
            else void qc.invalidateQueries({ queryKey: inboxKeys.status(ws) });
            // La hora propia que no sirve se dice en su campo.
            if (quiet || (at !== undefined && isApiError(error) && error.status === 422)) return;
            if (known !== undefined) toast.info(errorMessage(error, t));
            else toast.error(t('inboxNow.mine.failed'), errorMessage(error, t));
        },
        onSettled: () => {
            touched += 1;
        },
    });
}

/**
 * Lo que hace falta una sola vez en toda la app (`InboxHost`): el latido mientras estoy «Disponible» (también en segundo plano y en
 * cualquier pantalla), enterarse de los cambios hechos en otro aparato o por otra persona, y la copia para la próxima vez.
 */
export function useStatusHost(ws: string): void {
    const qc = useQueryClient();
    const user = useWorkspace().me.user.id;
    const known = useKnown(ws, usePollInterval(60_000, 300_000));
    const mine = known.data;
    const beating = mine?.agent === true && mine.status === 'available';

    const { mutate: beat } = useMutation({
        // Sin conexión falla y ya: en espera se juntaban todos y salían a la vez al volver.
        networkMode: 'always',
        mutationFn: async (before: number) => ({ ...(await api.post<{ data?: Said }>(`${wsPath(ws)}/inbox/presence`, { available: true })), before }),
        onSuccess: ({ data, before }) => {
            if (data !== undefined && touched === before) keep(qc, ws, data);
        },
    });
    useEffect(() => {
        if (!beating) return undefined;
        const now = () => beat(touched);
        now();
        const timer = window.setInterval(now, HEARTBEAT_MS);
        // El celular duerme los relojes, y sin red no llegó ninguno: al volver se avisa enseguida.
        const wake = () => {
            if (document.visibilityState === 'visible') now();
        };
        document.addEventListener('visibilitychange', wake);
        window.addEventListener('online', wake);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', wake);
            window.removeEventListener('online', wake);
        };
    }, [beating, beat]);

    const refresh = useCallback(() => void qc.invalidateQueries({ queryKey: inboxKeys.status(ws) }), [qc, ws]);
    usePrivateChannel(`workspace.${ws}.inbox`, 'inbox.people', (payload) => {
        if ((payload as { user?: string } | null)?.user === user) refresh();
        // El menú de asignar los pide al abrirse: no hace falta que cada pantalla abierta los vuelva a traer por cada cambio de alguien.
        void qc.invalidateQueries({ queryKey: inboxKeys.agents(ws), refetchType: 'none' });
    });
    useRealtimeBack(refresh);

    // La copia: para abrir con lo último que se supo y para las otras pestañas de este navegador. Sin el nombre de quien lo cambió.
    useEffect(() => {
        if (mine !== undefined) stored(() => localStorage.setItem(copyKey(ws, user), JSON.stringify({ ...mine, by: null })));
    }, [mine, ws, user]);
    useEffect(() => {
        const other = (e: StorageEvent) => {
            const copy = e.key === copyKey(ws, user) ? parse(e.newValue) : undefined;
            if (copy === undefined) return;
            // Solo lo más nuevo, y tal cual: si cada pestaña le cambiara algo, se contestarían entre ellas sin parar.
            qc.setQueryData<MyStatus>(inboxKeys.status(ws), (here) => (here !== undefined && copy.now <= here.now ? here : { ...copy, by: here?.version === copy.version ? here.by : null }));
        };
        window.addEventListener('storage', other);
        return () => window.removeEventListener('storage', other);
    }, [qc, ws, user]);

    // Quien tenía «Disponible» prendido en este navegador antes de la 0.88.0 sigue disponible, si no ha elegido nada desde entonces.
    const { mutate: change } = useSetMyStatus(ws);
    const sure = known.dataUpdatedAt > 0 ? mine : undefined;
    const carried = useRef<string | null>(null);
    useEffect(() => {
        if (sure === undefined || carried.current === ws) return;
        carried.current = ws;
        const forget = () => {
            stored(() => localStorage.removeItem(oldKey(ws)));
        };
        if (stored(() => localStorage.getItem(oldKey(ws))) === '1' && sure.agent && sure.status === null) {
            change({ status: 'available', seen: sure.version, quiet: true }, { onSuccess: forget });
        } else {
            forget();
        }
    }, [sure, ws, change]);
}
