import { Mic, MicOff, MessageCircle, Phone, PhoneIncoming, PhoneOff, VolumeX, X } from 'lucide-react';
import type { TFunction } from 'i18next';
import { useCallback, useEffect, useReducer, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useBlocker, useNavigate } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { usePrivateChannel } from '@/lib/realtime';
import { askHowItWent } from '@/features/outcome/store';
import { useImAvailable } from '../myStatus';
import { useChatPrefs } from '../prefs';
import { unlockSound } from '../sound';
import { answerCall, callKeys, fetchCall, hangupCall, placeCall, rejectCall, useCalls } from './api';
import {
    type ActiveCall,
    apiProblem,
    type CallProblem,
    type CallSignalPayload,
    type DialTarget,
    callReducer,
    callsChannel,
    formatElapsed,
    type InboxCall,
    inCall,
    incoming,
    leavesInbox,
    MIC_PROBLEMS,
    mineLive,
    needsMicNote,
    rememberMic,
    ringLeft,
    secondsSince,
} from './calls';
import { showCallNotice } from './callNotice';
import { useDialer } from './dial';
import { startRingtone } from './ring';
import { answerOffer, CallSetupError, type CallSession, offerCall, type OutboundSession, webrtcSupported } from './webrtc';

/**
 * Las llamadas de WhatsApp dentro de la bandeja (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1). Se monta en
 * `InboxPage` (no en el marco de la app): suena a quien tiene la bandeja abierta y «Disponible», como pide el reparto. Desde
 * otra pantalla de la app suena `CallsElsewhere`, que trae aquí (0.78.0).
 *
 * - La tarjeta de la llamada que suena: nombre, último mensaje, «Contestar» y «Rechazar», con timbre (Web Audio, sin
 *   archivos) y el aviso del navegador si la pestaña está en segundo plano. La primera vez explica el micrófono.
 * - Al contestar abre el chat, pide el micrófono, arma la respuesta WebRTC con la oferta de Meta y la manda al hub.
 * - En la llamada: el tiempo que lleva, silenciar y colgar, en una barra arriba de la bandeja; el chat sigue a la vista.
 *   Salir de la bandeja corta la llamada (lo pregunta antes).
 *
 * Desde la 0.36.0 también llama (§3.2): «Llamar ahora» del diálogo del chat deja el objetivo en `useDialer`; aquí se pide
 * el micrófono, se arma la oferta, el hub la manda a Meta y la respuesta SDP llega con `call.connect` (o pidiendo la
 * llamada cada pocos segundos mientras timbra). «Llamando…» hasta que contesta (`call.accepted`); colgar antes la corta.
 *
 * Contesta y llama una persona: no hay grabación, ni transcripción, ni IA por voz.
 */
export default function CallsHost() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const ws = workspace.id;
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const desktop = useChatPrefs((s) => s.desktop);
    const calls = useCalls(ws, true);
    const [active, dispatch] = useReducer(callReducer, null);
    const [silenced, setSilenced] = useState<string[]>([]);
    const [busy, setBusy] = useState<string | null>(null);
    const [micNote] = useState(() => needsMicNote());
    const session = useRef<CallSession | null>(null);
    // La llamada que hago (0.36.0): la misma sesión, con `accept` para la respuesta de Meta.
    const outbound = useRef<OutboundSession | null>(null);
    // Colgó antes de que el hub devolviera la llamada: al volver, se cuelga.
    const cancelled = useRef(false);
    const speaker = useRef<HTMLAudioElement | null>(null);
    const activeRef = useRef<ActiveCall | null>(active);
    useEffect(() => {
        activeRef.current = active;
    }, [active]);

    const list = calls.data?.data ?? [];
    const failedHere = active?.phase === 'failed' ? active : null;
    // Solo a quien está «Disponible» (0.88.0): si se pone en pausa mientras timbra, deja de sonarle a esa persona.
    const available = useImAvailable(ws);
    const ringing = available ? incoming(list, active !== null && active.phase !== 'failed' ? active.id : null) : [];
    const first = ringing[0] ?? null;
    const orphan = active === null ? mineLive(list) : null;
    const talking = inCall(active);

    const refresh = useCallback(() => void queryClient.invalidateQueries({ queryKey: callKeys.list(ws) }), [queryClient, ws]);

    const closeSession = useCallback(() => {
        session.current?.close();
        session.current = null;
        outbound.current = null;
        if (speaker.current) {
            speaker.current.srcObject = null;
            speaker.current = null;
        }
    }, []);

    // Las señales del hub (solo IDs): vuelve a pedir la lista; si terminó la llamada que atiendo, suelta el audio.
    const channel = callsChannel(ws, me.user.id);
    const onEnded = useCallback(
        (payload: unknown) => {
            const id = ((payload ?? {}) as CallSignalPayload).call;
            if (id !== undefined && activeRef.current?.id === id) {
                closeSession();
                dispatch({ type: 'ended', at: Date.now() });
            }
            refresh();
        },
        [closeSession, refresh],
    );
    usePrivateChannel(channel, 'call.ringing', refresh);
    usePrivateChannel(channel, 'call.stopped', refresh);
    usePrivateChannel(channel, 'call.ended', onEnded);

    // La llamada que hago (0.36.0): la respuesta SDP de Meta y si ya contestó salen de `GET inbox/calls/{id}`.
    const followDial = useCallback(
        async (id: string) => {
            const s = outbound.current;
            if (s === null || activeRef.current?.id !== id) return;
            try {
                const detail = (await fetchCall(ws, id)).data;
                // Pudo colgar o terminar mientras se pedía.
                if (!isActive(activeRef, id)) return;
                if (detail.answer) await s.accept(detail.answer);
                if (detail.status === 'answered') dispatch({ type: 'accepted', at: Date.now() });
                else if (detail.status !== 'ringing') {
                    closeSession();
                    dispatch({ type: 'ended', at: Date.now(), seconds: detail.duration_seconds });
                    refresh();
                }
            } catch (error) {
                if (error instanceof CallSetupError) {
                    void hangupCall(ws, id).catch(() => undefined);
                    closeSession();
                    dispatch({ type: 'fail', problem: error.problem });
                }
                // Una falla de red al consultar: la siguiente vuelta (o la señal) lo vuelve a intentar.
            }
        },
        [ws, closeSession, refresh],
    );
    const onDialSignal = useCallback(
        (payload: unknown) => {
            const id = ((payload ?? {}) as CallSignalPayload).call;
            if (id !== undefined) void followDial(id);
        },
        [followDial],
    );
    usePrivateChannel(channel, 'call.connect', onDialSignal);
    usePrivateChannel(channel, 'call.accepted', onDialSignal);

    // Sin tiempo real (o si la señal se pierde): mientras timbra, se pregunta cada 2,5 s.
    const dialingId = active?.outbound && active.phase === 'dialing' ? active.id : null;
    useEffect(() => {
        if (dialingId === null) return undefined;
        const timer = window.setInterval(() => void followDial(dialingId), 2_500);
        return () => window.clearInterval(timer);
    }, [dialingId, followDial]);

    // «Llamar ahora» del chat: esta pestaña está ocupada mientras haya una llamada.
    const setDialBusy = useDialer((s) => s.setBusy);
    useEffect(() => setDialBusy(talking), [talking, setDialBusy]);
    useEffect(() => () => setDialBusy(false), [setDialBusy]);

    // Recargó la página con una llamada contestada: el audio se perdió, solo queda colgar.
    useEffect(() => {
        if (orphan !== null) dispatch({ type: 'resume', call: orphan });
    }, [orphan]);

    // Al terminar, «Llamada terminada · 4:12» unos segundos y se va.
    useEffect(() => {
        if (active?.phase !== 'ended') return undefined;
        const timer = window.setTimeout(() => dispatch({ type: 'clear' }), 5_000);
        return () => window.clearTimeout(timer);
    }, [active?.phase]);

    // «¿Cómo te fue?» (0.92.0): qué sigue con esa persona, si tiene una venta abierta y quien llamó usa el embudo.
    const endedId = active?.phase === 'ended' && active.id !== '' && workspace.abilities.includes('useLeads') ? active.id : null;
    useEffect(() => {
        if (endedId !== null) void askHowItWent(ws, `call=${endedId}`);
    }, [endedId, ws]);

    // El timbre: mientras suena una llamada que no silencié y no estoy hablando.
    const ringId = first !== null && !silenced.includes(first.id) && !talking ? first.id : null;
    useEffect(() => {
        if (ringId === null) return undefined;
        return startRingtone();
    }, [ringId]);

    // El aviso del navegador con la pestaña en segundo plano (si la persona dejó los avisos del sistema).
    const ringName = first?.contact.name ?? '';
    useEffect(() => {
        if (first === null || typeof Notification === 'undefined' || Notification.permission !== 'granted' || !desktop) return undefined;
        if (document.visibilityState === 'visible' && document.hasFocus()) return undefined;
        return showCallNotice(t('inbox.calls.notifyTitle', { name: ringName }), {
            body: t('inbox.calls.notifyBody'),
            tag: `igr-call-${first.id}`,
            url: `/w/${ws}/bandeja${first.conversation_id ? `/${first.conversation_id}` : ''}`,
        });
        // Solo cuando cambia la llamada que suena.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [first?.id]);

    // Cerrar la pestaña o recargar en plena llamada: el navegador pregunta antes.
    useEffect(() => {
        if (!talking) return undefined;
        const warn = (e: BeforeUnloadEvent) => e.preventDefault();
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [talking]);

    // Al salir de la bandeja (cambio de espacio de trabajo, cerrar sesión): se cuelga para no dejar al cliente esperando.
    useEffect(
        () => () => {
            const current = activeRef.current;
            if (session.current !== null && current !== null && current.id !== '') void hangupCall(ws, current.id).catch(() => undefined);
            closeSession();
        },
        [ws, closeSession],
    );

    const playRemote = useCallback((stream: MediaStream) => {
        speaker.current = playStream(speaker.current, stream);
    }, []);

    const answer = async (call: InboxCall) => {
        if (talking) return;
        unlockSound();
        dispatch({ type: 'answer', call });
        if (call.conversation_id !== null) void navigate(`/w/${ws}/bandeja/${call.conversation_id}`);
        try {
            const detail = (await fetchCall(ws, call.id)).data;
            if (detail.offer === null) throw new CallSetupError(detail.status === 'answered' ? 'taken' : 'ended');
            const s = await answerOffer(detail.offer, { onRemote: playRemote });
            session.current = s;
            rememberMic();
            s.onState((state) => dispatch({ type: 'audio', state }));
            try {
                await answerCall(ws, call.id, s.sdp);
            } catch (error) {
                closeSession();
                throw error;
            }
            dispatch({ type: 'connected', at: Date.now() });
        } catch (error) {
            if (error instanceof CallSetupError) dispatch({ type: 'fail', problem: error.problem });
            else dispatch({ type: 'fail', ...apiProblem(error) });
        } finally {
            refresh();
        }
    };

    const dial = async (target: DialTarget) => {
        if (inCall(activeRef.current)) return;
        unlockSound();
        cancelled.current = false;
        dispatch({ type: 'dial', target });
        try {
            const s = await offerCall({ onRemote: playRemote });
            if (isCancelled(cancelled)) {
                s.close();
                return;
            }
            session.current = s;
            outbound.current = s;
            rememberMic();
            s.onState((state) => dispatch({ type: 'audio', state }));
            let placed;
            try {
                placed = (await placeCall(ws, target.conversationId, s.sdp)).data;
            } catch (error) {
                closeSession();
                throw error;
            }
            if (isCancelled(cancelled)) {
                void hangupCall(ws, placed.id).catch(() => undefined);
                closeSession();
                return;
            }
            dispatch({ type: 'placed', id: placed.id });
            // La respuesta de Meta pudo llegar antes que esta respuesta del hub.
            void followDial(placed.id);
        } catch (error) {
            if (isCancelled(cancelled)) return;
            if (error instanceof CallSetupError) dispatch({ type: 'fail', problem: error.problem });
            else dispatch({ type: 'fail', ...apiProblem(error) });
        } finally {
            refresh();
            void queryClient.invalidateQueries({ queryKey: callKeys.calling(ws, target.conversationId) });
        }
    };

    // Lo que dejó «Llamar ahora» en el chat.
    const dialTarget = useDialer((s) => s.target);
    const takeTarget = useDialer((s) => s.take);
    useEffect(() => {
        if (dialTarget === null) return;
        const target = takeTarget();
        if (target !== null) void dial(target);
        // `dial` cambia en cada render; solo importa el objetivo nuevo.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dialTarget]);

    const reject = async (call: InboxCall) => {
        setBusy(call.id);
        try {
            await rejectCall(ws, call.id);
            if (activeRef.current?.id === call.id) dispatch({ type: 'clear' });
        } catch {
            // Ya no sonaba (la contestó otra persona o colgó el cliente): la lista se pone al día sola.
        } finally {
            setBusy(null);
            refresh();
        }
    };

    const hangup = async () => {
        const current = activeRef.current;
        if (current === null) return;
        // Todavía no salió (micrófono u oferta): se suelta aquí y, si el hub la devuelve, se cuelga al volver.
        if (current.outbound && current.id === '') {
            cancelled.current = true;
            closeSession();
            dispatch({ type: 'clear' });
            return;
        }
        dispatch({ type: 'hangup' });
        let seconds: number | null = null;
        try {
            seconds = (await hangupCall(ws, current.id)).data.duration_seconds;
        } catch {
            // Ya había terminado (el cliente colgó) o Meta no respondió: igual se suelta el audio aquí.
        }
        closeSession();
        dispatch({ type: 'ended', at: Date.now(), seconds });
        refresh();
    };

    const toggleMute = () => {
        if (active === null) return;
        session.current?.mute(!active.muted);
        dispatch({ type: 'mute', muted: !active.muted });
    };

    // Salir de la bandeja corta la llamada: se pregunta antes.
    const blocker = useBlocker(({ currentLocation, nextLocation }) => talking && currentLocation.pathname !== nextLocation.pathname && leavesInbox(ws, nextLocation.pathname));

    const cardProblem = first !== null && failedHere?.id === first.id ? failedHere : null;
    const strayProblem = failedHere !== null && (first === null || failedHere.id !== first.id) ? failedHere : null;

    return (
        <>
            {active !== null && active.phase !== 'failed' ? (
                <CallBar call={active} onMute={toggleMute} onHangup={() => void hangup()} onOpenChat={active.conversationId ? () => void navigate(`/w/${ws}/bandeja/${active.conversationId}`) : undefined} />
            ) : null}
            {strayProblem !== null ? <ProblemBar call={strayProblem} onClose={() => dispatch({ type: 'clear' })} /> : null}
            {first !== null ? (
                <IncomingCard
                    call={first}
                    others={ringing.length - 1}
                    talking={talking}
                    connecting={active?.id === first.id && active.phase === 'connecting'}
                    busy={busy === first.id}
                    micNote={micNote}
                    problem={cardProblem}
                    ringingSound={ringId === first.id}
                    onAnswer={() => void answer(first)}
                    onReject={() => void reject(first)}
                    onSilence={() => setSilenced((s) => [...s, first.id])}
                />
            ) : null}
            <Dialog open={blocker.state === 'blocked'} onOpenChange={(open) => !open && blocker.state === 'blocked' && blocker.reset()}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('inbox.calls.leaveTitle')}</DialogTitle>
                        <DialogDescription>{t('inbox.calls.leaveBody')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => blocker.state === 'blocked' && blocker.reset()}>
                            {t('inbox.calls.stay')}
                        </Button>
                        <Button
                            variant="destructive"
                            onClick={() => {
                                void hangup().finally(() => {
                                    if (blocker.state === 'blocked') blocker.proceed();
                                });
                            }}
                        >
                            <PhoneOff aria-hidden />
                            {t('inbox.calls.leave')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** Lee la referencia otra vez después de un `await` (TypeScript la da por igual que antes). */
function isCancelled(ref: { readonly current: boolean }): boolean {
    return ref.current;
}

function isActive(ref: { readonly current: ActiveCall | null }, id: string): boolean {
    return ref.current?.id === id;
}

/**
 * El audio del cliente por el parlante: un `<audio>` fuera de la página (sigue sonando aunque cambie el chat abierto).
 * El clic en «Contestar» ya habilitó el sonido; si el navegador igual no deja, no hay nada más que hacer aquí.
 */
function playStream(current: HTMLAudioElement | null, stream: MediaStream): HTMLAudioElement {
    const audio = current ?? new Audio();
    audio.autoplay = true;
    audio.srcObject = stream;
    try {
        void Promise.resolve(audio.play()).catch(() => undefined);
    } catch {
        // Sin reproducción automática.
    }
    return audio;
}

/** Un segundo de reloj mientras haga falta (el tiempo que lleva la llamada o lo que queda para contestar). */
function useNow(on: boolean): number {
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        if (!on) return undefined;
        const timer = window.setInterval(() => setNow(Date.now()), 1_000);
        return () => window.clearInterval(timer);
    }, [on]);
    return now;
}

function problemText(t: TFunction, problem: CallProblem | null, message: string | null): string {
    if (problem === null) return '';
    // Meta no aceptó, o el hub no dejó llamar (0.36.0): el motivo ya viene en palabras.
    if ((problem === 'meta' || problem === 'refused') && message) return message;
    return t(`inbox.calls.problem.${problem}`);
}

/** La tarjeta de la llamada que suena, arriba a la derecha (en el celular, arriba a lo ancho). */
function IncomingCard(props: {
    call: InboxCall;
    others: number;
    talking: boolean;
    connecting: boolean;
    busy: boolean;
    micNote: boolean;
    problem: ActiveCall | null;
    ringingSound: boolean;
    onAnswer: () => void;
    onReject: () => void;
    onSilence: () => void;
}) {
    const { t } = useTranslation();
    const { call } = props;
    const now = useNow(true);
    const left = ringLeft(call, now);
    const supported = webrtcSupported();
    const mic = props.problem?.problem !== undefined && props.problem.problem !== null && MIC_PROBLEMS.includes(props.problem.problem);
    const titleId = `igr-call-${call.id}`;
    return (
        <div
            role="alertdialog"
            aria-labelledby={titleId}
            className="igr:fixed igr:inset-x-3 igr:top-[calc(0.75rem+env(safe-area-inset-top))] igr:z-[60] igr:rounded-2xl igr:border igr:border-success-line igr:bg-popover igr:p-3.5 igr:shadow-xl igr:ring-1 igr:ring-black/5 igr-enter igr:sm:left-auto igr:sm:w-[22rem]"
        >
            <div className="igr:flex igr:items-start igr:gap-3">
                <span className="igr:relative igr:shrink-0">
                    <Avatar name={call.contact.name} seed={call.contact.id ?? call.id} />
                    <span className="igr:absolute igr:-right-1 igr:-bottom-1 igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded-full igr:bg-success igr:text-success-foreground igr:ring-2 igr:ring-popover">
                        <PhoneIncoming className="igr:size-3 igr:motion-safe:animate-pulse" aria-hidden />
                    </span>
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-caption igr:font-medium igr:text-success">{t('inbox.calls.incoming')}</p>
                    <p id={titleId} className="igr:truncate igr:text-support igr:font-semibold">
                        {call.contact.name}
                    </p>
                    {call.last_message ? <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{t('inbox.calls.lastMessage', { text: call.last_message.text })}</p> : null}
                    <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                        {call.channel ? `${t('inbox.calls.via', { channel: call.channel.name })} · ` : ''}
                        {t('inbox.calls.left', { seconds: left })}
                    </p>
                </div>
                {props.ringingSound ? (
                    <Button size="icon" variant="ghost" className="igr:-mt-1 igr:-mr-1 igr:size-7" onClick={props.onSilence} aria-label={t('inbox.calls.silence')} title={t('inbox.calls.silence')}>
                        <VolumeX aria-hidden />
                    </Button>
                ) : null}
            </div>
            {props.problem !== null ? (
                <p role="alert" className="igr:mt-2.5 igr:rounded-lg igr:bg-destructive-soft igr:p-2 igr:text-caption igr:text-destructive">
                    {problemText(t, props.problem.problem, props.problem.message)}
                </p>
            ) : !supported ? (
                <p className="igr:mt-2.5 igr:rounded-lg igr:bg-warning-soft igr:p-2 igr:text-caption igr:text-foreground">{t('inbox.calls.problem.unsupported')}</p>
            ) : props.talking ? (
                <p className="igr:mt-2.5 igr:text-caption igr:text-muted-foreground">{t('inbox.calls.busyNote')}</p>
            ) : props.micNote || mic ? (
                <p className="igr:mt-2.5 igr:rounded-lg igr:bg-muted igr:p-2 igr:text-caption igr:text-muted-foreground">{t('inbox.calls.micNote')}</p>
            ) : null}
            <div className="igr:mt-3 igr:grid igr:grid-cols-2 igr:gap-2">
                <Button variant="destructive" onClick={props.onReject} loading={props.busy} disabled={props.connecting}>
                    <PhoneOff aria-hidden />
                    {t('inbox.calls.reject')}
                </Button>
                <Button className="igr:bg-success igr:text-success-foreground igr:hover:bg-success/90" onClick={props.onAnswer} loading={props.connecting} disabled={!supported || props.talking || props.busy}>
                    <Phone aria-hidden />
                    {props.connecting ? t('inbox.calls.connecting') : t('inbox.calls.answer')}
                </Button>
            </div>
            {props.others > 0 ? <p className="igr:mt-2 igr:text-center igr:text-caption igr:text-muted-foreground">{t('inbox.calls.others', { count: props.others })}</p> : null}
        </div>
    );
}

/** La barra de la llamada en curso, arriba de la bandeja: el chat sigue a la vista para escribir o anotar. */
function CallBar({ call, onMute, onHangup, onOpenChat }: { call: ActiveCall; onMute: () => void; onHangup: () => void; onOpenChat?: () => void }) {
    const { t } = useTranslation();
    const live = call.phase === 'live';
    const now = useNow(live);
    const elapsed = live && call.since !== null && !call.audioLost && !call.orphan ? formatElapsed(secondsSince(call.since, now)) : null;
    const ended = call.phase === 'ended';
    // Lo que cambia y hay que decir. El reloj va aparte: un lector de pantalla lo diría cada segundo encima de la voz del cliente.
    const note = ended
        ? call.seconds !== null
            ? t('inbox.calls.lasted', { time: formatElapsed(call.seconds) })
            : t('inbox.calls.endedShort')
        : call.orphan
          ? t('inbox.calls.orphan')
          : call.phase === 'dialing'
            ? t('inbox.calls.ringingThem')
            : call.outbound && call.phase === 'connecting'
              ? t('inbox.calls.preparing')
              : call.audioLost
                ? t('inbox.calls.audioLost')
                : call.muted
                  ? t('inbox.calls.muted')
                  : elapsed === null
                    ? t('inbox.calls.connecting')
                    : '';
    return (
        <div
            role="region"
            aria-label={t('inbox.calls.region')}
            className={cn(
                'igr:mx-3 igr:mt-2 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:rounded-xl igr:border igr:px-3 igr:py-2 igr:md:mx-0 igr:md:mt-0 igr:md:mb-3',
                ended ? 'igr:bg-muted' : 'igr:border-success-line igr:bg-success-soft',
            )}
        >
            <span className={cn('igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full', ended ? 'igr:bg-card igr:text-muted-foreground' : 'igr:bg-success igr:text-success-foreground')}>
                {ended ? <PhoneOff className="igr:size-4" aria-hidden /> : <Phone className="igr:size-4" aria-hidden />}
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p role="status" className="igr:truncate igr:text-support igr:font-semibold">
                    {ended
                        ? call.outbound && call.since === null
                            ? t('inbox.calls.noAnswer', { name: call.name })
                            : t('inbox.calls.ended', { name: call.name })
                        : call.phase === 'dialing' || (call.outbound && call.phase === 'connecting')
                          ? t('inbox.calls.dialing', { name: call.name })
                          : call.phase === 'connecting'
                            ? t('inbox.calls.connectingWith', { name: call.name })
                            : t('inbox.calls.with', { name: call.name })}
                </p>
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {elapsed !== null ? <span>{elapsed}</span> : null}
                    {elapsed !== null && note !== '' ? ' · ' : null}
                    <span aria-live="polite">{note}</span>
                </p>
            </div>
            {!ended ? (
                <div className="igr:flex igr:items-center igr:gap-1.5">
                    {onOpenChat ? (
                        <Button size="sm" variant="ghost" onClick={onOpenChat} aria-label={t('inbox.calls.openChat')} title={t('inbox.calls.openChat')}>
                            <MessageCircle aria-hidden />
                            <span className="igr:max-sm:sr-only">{t('inbox.calls.openChat')}</span>
                        </Button>
                    ) : null}
                    {!call.orphan ? (
                        <Button size="sm" variant="outline" onClick={onMute} disabled={!live} aria-pressed={call.muted}>
                            {call.muted ? <MicOff aria-hidden /> : <Mic aria-hidden />}
                            {call.muted ? t('inbox.calls.unmute') : t('inbox.calls.mute')}
                        </Button>
                    ) : null}
                    <Button size="sm" variant="destructive" onClick={onHangup} loading={call.phase === 'ending'}>
                        <PhoneOff aria-hidden />
                        {t('inbox.calls.hangup')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

/** Una llamada que falló y ya no suena (la contestó otra persona, terminó o Meta no la aceptó). */
function ProblemBar({ call, onClose }: { call: ActiveCall; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <div role="alert" className="igr:mx-3 igr:mt-2 igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:border-destructive-line igr:bg-destructive-soft igr:px-3 igr:py-2 igr:md:mx-0 igr:md:mt-0 igr:md:mb-3">
            <PhoneOff className="igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-hidden />
            <p className="igr:min-w-0 igr:flex-1 igr:text-caption">
                <span className="igr:font-semibold">{call.name}</span> · {problemText(t, call.problem, call.message)}
            </p>
            <Button size="icon" variant="ghost" className="igr:size-7" onClick={onClose} aria-label={t('inbox.calls.dismiss')}>
                <X aria-hidden />
            </Button>
        </div>
    );
}
