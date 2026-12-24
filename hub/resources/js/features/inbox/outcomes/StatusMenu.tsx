import { AlarmClock, Check, CheckCircle2, ChevronDown, Circle, CircleSlash, Clock, type LucideIcon, Settings2 } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, type Ref, useEffect, useImperativeHandle, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useSnoozeDialog } from '../bulk/SnoozeDialog';
import { MenuKbd } from '../Premium';
import { shortcutOf } from '../shortcuts';
import type { ConversationDetail } from '../types';
import { useOutcomeProposal } from './api';
import { useCloseChat, useClosing, useStopAsking } from './closing';
import { OutcomeDot } from './OutcomeDot';
import { NO_OUTCOME } from './outcomes';
import type { CloseSettings, Outcome } from './types';

const STATUS_ICON = { open: Circle, pending: Clock, closed: CheckCircle2 } as const;

/** Un `Enter` justo cuando la IA cambia lo que está marcado vale para lo que se estaba leyendo, no para lo nuevo. */
const SETTLE_MS = 300;

/**
 * Preguntando con el teclado nada queda marcado hasta saber qué proponer: el menú de Radix marca el primero apenas abre, y un `Enter`
 * rápido cerraría como «Vendido» lo que no se vendió. (El menú desplegable no declara esta propiedad, pero se la pasa al menú.)
 */
const NOTHING_MARKED = { onEntryFocus: (e: Event) => e.preventDefault() } as object;

/**
 * El estado del chat (al cerrarlo se mide cuánto tardó en resolverse) y, desde la 0.88.0, cómo terminó. Con un clic salen el estado y los
 * resultados juntos: cerrar son dos clics, con o sin pregunta. Con `E` o ⌘K sale solo «¿Cómo terminó?», con el propuesto marcado: `E` y
 * `Enter`. Un chat cerrado dice cómo terminó y aquí mismo se corrige. En el celular va en la hoja de abajo (`CloseSheet`). «Posponer» es
 * dejarlo en espera con una hora: vuelve solo.
 */
export function StatusMenu({ c, me, onStatus }: { c: ConversationDetail; me: string | null | undefined; onStatus: (status: 'open' | 'pending') => void }) {
    const { t } = useTranslation();
    const { settings, counts, start, close, correct } = useCloseChat(me);
    const asking = useClosing((s) => s.asked?.place === 'menu' && s.asked.chat.id === c.id);
    const done = useClosing((s) => s.done);
    const [open, setOpen] = useState(false);
    // Lo que muestra se decide al abrir: mientras se va, sigue igual.
    const [quick, setQuick] = useState(false);
    if (asking && !quick) setQuick(true);
    const keys = useRef<OutcomeKeys>(null);
    const from = useRef<Element | null>(null);
    const snooze = useSnoozeDialog(c);
    useEffect(() => {
        if (asking) from.current = document.activeElement;
    }, [asking]);
    // Si se cambia de chat con la pregunta abierta, no vuelve a salir al regresar.
    useEffect(() => () => (useClosing.getState().asked?.chat.id === c.id ? done() : undefined), [c.id, done]);

    const closed = c.status === 'closed';
    const Icon = STATUS_ICON[c.status];
    const value = t(`inbox.chat.statusValue.${c.status}`);
    const result = closed ? (c.outcome ?? null) : null;
    const label = `${t('inbox.chat.status')}: ${value}${result ? `, ${result.name}` : ''}`;
    // Uno cerrado se puede corregir aunque el negocio haya elegido cerrar sin preguntar.
    const offers = settings !== undefined && counts(c) && (closed || settings.mode !== 'skip');
    const hide = () => {
        setOpen(false);
        done();
    };
    const pick = (outcome: Outcome | null) => {
        hide();
        if (closed) correct(c, outcome);
        else close(c, outcome);
    };

    const menu = (
        <DropdownMenu
            open={open || asking}
            onOpenChange={(next) => {
                if (!next) return hide();
                setQuick(false);
                setOpen(true);
            }}
        >
            <DropdownMenuTrigger asChild>
                <Button
                    size="sm"
                    variant={closed ? 'secondary' : 'ghost'}
                    className="igr:h-8 igr:max-w-52 igr:gap-1.5 igr:px-2 igr:text-foreground igr:max-md:hidden igr:pointer-coarse:h-10"
                    aria-label={label}
                    title={label}
                >
                    <Icon className={cn(closed && 'igr:text-success-icon', c.status === 'pending' && 'igr:text-warning-icon')} aria-hidden />
                    <span className={cn(result && 'igr:@max-3xl:hidden')}>{value}</span>
                    {result ? (
                        <>
                            <OutcomeDot color={result.color} />
                            <span className="igr:min-w-0 igr:truncate">{result.name}</span>
                        </>
                    ) : null}
                    <ChevronDown className="igr:size-3.5 igr:opacity-60 igr:@max-md:hidden" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                className="igr:w-72"
                onKeyDownCapture={(e) => keys.current?.onKey(e)}
                onCloseAutoFocus={(e) => {
                    // Con `E`, el foco vuelve a donde estaba (desde ⌘K, a su fila en la lista): en el botón del estado, otro `Enter`
                    // abriría el menú de nuevo.
                    if (!quick) return;
                    e.preventDefault();
                    const back = from.current?.isConnected && from.current !== document.body ? from.current : document.getElementById(`chat-row-${c.id}`);
                    if (back instanceof HTMLElement) back.focus({ preventScroll: true });
                }}
                {...(quick ? NOTHING_MARKED : {})}
            >
                {quick
                    ? null
                    : (['open', 'pending', ...(closed ? [] : (['snooze'] as const)), ...(offers ? [] : (['closed'] as const))] as const).map((s) => {
                          if (s === 'snooze') return <StateItem key={s} Icon={AlarmClock} name={t('inboxBulk.do.snooze')} help={t('inboxBulk.snooze.menuHelp')} onSelect={snooze.open} />;
                          return (
                              <StateItem
                                  key={s}
                                  Icon={STATUS_ICON[s]}
                                  name={t(`inbox.chat.statusValue.${s}`)}
                                  help={t(`inbox.chat.statusHelp.${s}`)}
                                  onSelect={() => (s === c.status ? undefined : s === 'closed' ? start(c) : onStatus(s))}
                              >
                                  {c.status === s ? <Check className="igr:mt-0.5 igr:text-primary" aria-hidden /> : s === 'open' ? null : <MenuKbd keys={shortcutOf(s === 'closed' ? 'close' : 'pending')} />}
                              </StateItem>
                          );
                      })}
                {offers ? (
                    <>
                        {quick ? null : <DropdownMenuSeparator />}
                        <OutcomeItems ref={keys} c={c} me={me} settings={settings} asking={quick} onPick={pick} onLeave={hide} />
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
    return (
        <>
            {menu}
            {snooze.dialog}
        </>
    );
}

/** Una fila del menú: el estado y para qué es. */
function StateItem({ Icon, name, help, onSelect, children }: { Icon: LucideIcon; name: string; help: string; onSelect: () => void; children?: ReactNode }) {
    return (
        <DropdownMenuItem onSelect={onSelect} className="igr:items-start">
            <Icon className="igr:mt-0.5" aria-hidden />
            <span className="igr:flex-1">
                <span className="igr:block igr:font-medium">{name}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{help}</span>
            </span>
            {children}
        </DropdownMenuItem>
    );
}

interface OutcomeKeys {
    onKey: (e: KeyboardEvent<HTMLElement>) => void;
}

/** «¿Cómo terminó?» dentro del menú: los del negocio, con el propuesto marcado, y «Cerrar sin resultado» salvo que sea obligatorio. */
function OutcomeItems({
    ref,
    c,
    me,
    settings,
    asking,
    onPick,
    onLeave,
}: {
    ref: Ref<OutcomeKeys>;
    c: ConversationDetail;
    me: string | null | undefined;
    settings: CloseSettings;
    /** Se abrió para cerrar (`E`, ⌘K): lo propuesto queda marcado para `Enter`. */
    asking: boolean;
    onPick: (outcome: Outcome | null) => void;
    onLeave: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const stop = useStopAsking(me);
    const closed = c.status === 'closed';
    const current = closed ? (c.outcome ?? null) : null;
    const required = settings.mode === 'required';
    const { proposed: wanted, why, phase } = useOutcomeProposal(workspace.id, c.id, current === null);
    // Lo que ya terminó con uno archivado lo sigue diciendo.
    const list = current && !settings.outcomes.some((o) => o.key === current.key) ? [...settings.outcomes, current] : settings.outcomes;
    const proposed = list.some((o) => o.key === wanted) ? wanted : null;
    const target = phase === 'data' ? null : (proposed ?? (required ? null : NO_OUTCOME));

    const box = useRef<HTMLDivElement>(null);
    const nodeOf = (key: string) => box.current?.querySelector<HTMLElement>(`[data-outcome="${key}"]`) ?? null;
    /** Lo marcado y, mientras no pasa `SETTLE_MS`, lo que estaba marcado antes. */
    const mark = useRef<{ key: string | null; before: string | null }>({ key: null, before: null });
    /** La persona ya se movió por la lista: lo que llegue después no le quita el lugar. */
    const touched = useRef(false);
    /** Un `Enter` antes de saber qué proponer: se cumple apenas se sepa. */
    const early = useRef(false);
    const choose = (key: string) => onPick(list.find((o) => o.key === key) ?? null);
    const latest = useRef(choose);
    useEffect(() => {
        latest.current = choose;
    });

    useEffect(() => {
        if (!asking || phase === 'data') return;
        const wasEarly = early.current;
        early.current = false;
        if (wasEarly && target !== null) {
            latest.current(target);
            return;
        }
        if (touched.current || target === null || target === mark.current.key) return;
        const now = { key: target, before: mark.current.key };
        mark.current = now;
        setTimeout(() => (now.before = null), SETTLE_MS);
        nodeOf(target)?.focus({ preventScroll: true });
    }, [asking, phase, target]);

    useImperativeHandle(ref, () => ({
        onKey: (e) => {
            if (!asking) return;
            if (e.key !== 'Enter' && e.key !== ' ') {
                // La «E» que abrió el menú, si se deja oprimida, no busca en la lista.
                if (e.repeat && e.key.length === 1) stopKey(e);
                else if (e.key !== 'Escape') touched.current = true;
                return;
            }
            const { key, before } = mark.current;
            if (e.target === e.currentTarget) {
                stopKey(e);
                if (phase === 'data') early.current = true;
            } else if (before !== null && key !== null && e.target === nodeOf(key)) {
                stopKey(e);
                choose(before);
            }
        },
    }));

    const help = phase === 'ai' ? t('closeChat.reading') : proposed && why ? t(`closeChat.why.${why}`) : closed ? '' : t('closeChat.pick');
    return (
        <DropdownMenuGroup ref={box} aria-label={t('closeChat.title')} onPointerMove={() => (touched.current = true)}>
            <DropdownMenuLabel className="igr:pb-1">
                {/* Junto al estado, que se vea que elegir uno cierra el chat. */}
                <span className="igr:flex igr:items-center igr:text-support igr:text-foreground">
                    {t(asking || closed ? 'closeChat.title' : 'closeChat.menuTitle')}
                    {asking || closed ? null : <MenuKbd keys={shortcutOf('close')} />}
                </span>
                {/* Siempre ocupa su renglón: si la propuesta llega después, los resultados no se mueven debajo del puntero. */}
                {current ? null : (
                    <span aria-live="polite" className="igr:block igr:min-h-4 igr:font-normal">
                        {help}
                    </span>
                )}
            </DropdownMenuLabel>
            {list.map((o) => (
                <DropdownMenuItem key={o.key} data-outcome={o.key} textValue={o.name} onSelect={() => onPick(o)}>
                    <OutcomeDot color={o.color} boxed />
                    <span className="igr:min-w-0 igr:flex-1 igr:truncate">{o.name}</span>
                    {o.key === current?.key ? <Check className="igr:text-primary" aria-label={t('closeChat.current')} /> : null}
                    {o.key === proposed ? <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('closeChat.proposed')}</span> : null}
                </DropdownMenuItem>
            ))}
            {required ? null : (
                <DropdownMenuItem data-outcome={NO_OUTCOME} onSelect={() => onPick(null)} className="igr:text-muted-foreground">
                    <CheckCircle2 aria-hidden />
                    <span className="igr:min-w-0 igr:flex-1 igr:truncate">{t(closed ? 'closeChat.noResult' : 'closeChat.none')}</span>
                    {closed && current === null ? <Check className="igr:text-primary" aria-label={t('closeChat.current')} /> : null}
                </DropdownMenuItem>
            )}
            {canManage && !closed ? (
                <>
                    <DropdownMenuSeparator />
                    {settings.mode === 'ask' ? (
                        <DropdownMenuItem
                            className="igr:text-muted-foreground"
                            onSelect={() => {
                                onLeave();
                                stop(asking ? c : undefined);
                            }}
                        >
                            <CircleSlash aria-hidden />
                            {t('closeChat.stopAsking')}
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuItem asChild className="igr:text-muted-foreground">
                        <Link to={`/w/${workspace.id}/bandeja?tab=ajustes#al-cerrar`}>
                            <Settings2 aria-hidden />
                            {t('closeChat.editList')}
                        </Link>
                    </DropdownMenuItem>
                </>
            ) : null}
        </DropdownMenuGroup>
    );
}

function stopKey(e: KeyboardEvent) {
    e.preventDefault();
    e.stopPropagation();
}
