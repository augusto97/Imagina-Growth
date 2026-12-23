import { MoreHorizontal, RotateCcw, SendHorizontal, ShoppingBag, X } from 'lucide-react';
import { type CSSProperties, type KeyboardEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { chatPieces } from '@/features/agent/chatText';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { tightCurrency } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { type ChatTryMessage, useChatTry } from './api';
import { useAudience } from './audience';
import { chatOfflineText, chatVars, LAUNCHER_ICONS, launcherSettings } from './launcher';
import { type ChatSettings, chatInitial, chatProactive, chatSettings } from './model';
import type { OnsiteOptions, WidgetContent, WidgetDesign } from './types';
import { shortHour, waHours } from './waButton';

/*
 * La vista previa del chat de la web (0.26.0, docs/diseno/chat-web.md §7): la misma forma, los mismos colores y los
 * mismos momentos que pinta `tracker/widgets/chat.ts` (la burbuja, el inicio con el saludo y las preguntas sugeridas, la
 * conversación con tarjetas y opciones, el paso a tu equipo con la tarjeta para dejar el WhatsApp o el correo, la
 * calificación al terminar y la vista previa sobre la burbuja). En el inicio se puede escribir: la respuesta es la de tu
 * agente de verdad (el borrador, con el canal web), como en «Pruébalo».
 *
 * Desde la 0.59.0 (§8) lleva también el botón y la ventana a la medida con las mismas variables CSS que publica el hub
 * (`chatVars`), a escala del marco: el botón, la ventana y la separación se ven un poco más chicos que en el sitio.
 */

export type ChatMoment = 'home' | 'conversation' | 'person' | 'rating' | 'closed';

interface Props {
    content: WidgetContent;
    design: WidgetDesign;
    mobile: boolean;
    moment: ChatMoment;
    /** El nombre con el que responde (el de tu agente o tu negocio). */
    agentName: string;
    /** Escribirle a tu agente desde la vista previa (solo en el editor). */
    live?: boolean;
    /** El inicio fuera de horario (0.59.0, «en línea» según el horario) con el horario del negocio. */
    away?: boolean;
    hours?: OnsiteOptions['wa_button'];
}

type Line = { id: number; from: 'visitor' | 'agent'; text: string } | { id: number; from: 'note'; text: string };

/** Lo que el chat del sitio pinta, con los colores del widget (variables del envoltorio, como en el navegador). */
const CSS = `
.wcp{position:absolute;inset:0;pointer-events:none;font-size:14px;line-height:1.45;--bg:#fff;--in:#f0f0f3;--tx:#18181b;--mt:#5d5f6b;--bd:#e5e5ea;--ib:#8a8c97;color:var(--tx);font-family:var(--ff,inherit)}
.wcp.dk{--bg:#1c1c21;--in:#2a2a31;--tx:#f4f4f5;--mt:#a7a7b1;--bd:#34343c;--ib:#74747e}
@media (prefers-color-scheme:dark){.wcp.au{--bg:#1c1c21;--in:#2a2a31;--tx:#f4f4f5;--mt:#a7a7b1;--bd:#34343c;--ib:#74747e}}
.wcp *{box-sizing:border-box}
.wcp button{font:inherit;color:inherit;border:0;background:none;padding:0;cursor:pointer}
.wcp .b{position:absolute;bottom:var(--ob);right:var(--os);pointer-events:auto;display:flex;align-items:center;gap:8px;height:var(--bs,56px);min-width:var(--bs,56px);padding:0 18px 0 14px;border-radius:var(--br,999px);background:var(--lb,var(--c));color:var(--lf,var(--f));font-weight:600;font-size:14px;box-shadow:var(--sh,0 10px 28px rgba(0,0,0,.22),0 2px 6px rgba(0,0,0,.12))}
.wcp .b svg{width:calc(var(--bs,56px)*.467);height:calc(var(--bs,56px)*.467);flex:none}.wcp .b.i,.wcp.on .b{width:var(--bs,56px);padding:0;justify-content:center}
.wcp .b img{flex:none;width:34px;height:34px;border-radius:50%;object-fit:cover}.wcp .b.i img{width:100%;height:100%;border-radius:inherit}
.wcp.l .b,.wcp.l .p,.wcp.l .t{right:auto;left:var(--os)}
.wcp .p{position:absolute;bottom:calc(var(--ob) + var(--bs,56px) + 14px);right:var(--os);pointer-events:auto;display:flex;flex-direction:column;width:var(--pw,340px);max-width:calc(100% - 24px);height:calc(100% - var(--ob) - var(--bs,56px) - 30px);max-height:var(--ph,560px);min-height:240px;background:var(--bg);color:var(--tx);border-radius:var(--pr,20px);overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.24),0 4px 14px rgba(0,0,0,.1)}
.wcp.mb .p{inset:0;width:auto;max-width:none;height:auto;max-height:none;border-radius:0}.wcp.mb.on .b{display:none}
.wcp .hd{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:10px 8px 10px 12px;border-bottom:1px solid var(--bd)}.wcp .hd>div{flex:1;min-width:0}
.wcp .hd b{display:block;font-size:14px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.wcp .hd small{display:block;font-size:12px;color:var(--mt)}
.wcp .hd>.he{display:none;flex:0 0 100%;margin:10px 0 2px;font-size:21px;font-weight:600;line-height:1.2}
.wcp .hm .hd,.wcp.ha .hd{background:var(--hb,linear-gradient(150deg,var(--c),var(--c2)));color:var(--hf,var(--f));border:0}.wcp .hm .hd{padding:16px 8px 18px 16px}.wcp .hm .hd small,.wcp.ha .hd small{color:inherit;opacity:.9}.wcp .hm .he{display:block}.wcp .hm .hd .av,.wcp.ha .hd .av{box-shadow:0 0 0 2px var(--hf,var(--f))}
.wcp .ib{display:flex;align-items:center;justify-content:center;flex:none;width:30px;height:30px;border-radius:9px}.wcp .ib svg{width:18px;height:18px}
.wcp .av{position:relative;flex:none;display:flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:50%;background:var(--c);color:var(--f);font-weight:600;font-size:14px}.wcp .av img{width:100%;height:100%;border-radius:50%;object-fit:cover}
.wcp .dt{position:absolute;right:-1px;bottom:-1px;width:10px;height:10px;border:2px solid var(--bg);border-radius:50%;background:#22c55e}.wcp .dz{background:#a1a1aa}
.wcp .ls{flex:1;overflow-y:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:4px;padding:12px 12px 6px}.wcp .ls>*{flex-shrink:0}
.wcp .dy{align-self:center;margin:6px 0 2px;font-size:11.5px;font-weight:500;color:var(--mt)}
.wcp .nm{display:flex;align-items:center;gap:6px;margin:8px 0 2px;font-size:12px;color:var(--mt)}.wcp .nm .av{width:22px;height:22px;font-size:10px}.wcp .nm .av .dt{display:none}
.wcp .m{align-self:flex-start;max-width:84%;padding:8px 12px;border-radius:17px 17px 17px 6px;background:var(--ab,var(--in));color:var(--af,var(--tx));white-space:pre-wrap;overflow-wrap:anywhere}
.wcp .m.v{align-self:flex-end;border-radius:17px 17px 6px 17px;background:var(--vb,var(--c));color:var(--vf,var(--f))}.wcp .m a{color:inherit}
.wcp .tm{float:right;margin:6px 0 -3px 10px;font-size:10.5px;line-height:1;opacity:.75}
.wcp .nt{align-self:center;max-width:92%;margin:6px 0;padding:6px 10px;border:1px dashed var(--ib);border-radius:10px;font-size:12px;color:var(--mt);text-align:center}
.wcp .ty{display:flex;gap:4px;align-self:flex-start;width:max-content;margin:2px 0 4px;padding:12px 13px;border-radius:17px 17px 17px 6px;background:var(--ab,var(--in))}.wcp .ty i{width:7px;height:7px;border-radius:50%;background:var(--mt);opacity:.5}
.wcp .cp{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:6px;margin:6px 0 2px}.wcp .cp button{padding:6px 12px;border:1.5px solid var(--c);border-radius:17px;background:var(--bg);font-size:13px;line-height:1.3;text-align:left}
.wcp .cs{display:flex;gap:8px;overflow-x:auto;margin:4px -12px;padding:2px 12px 6px;scrollbar-width:none}
.wcp .cd{position:relative;flex:none;display:flex;flex-direction:column;width:170px;border:1px solid var(--bd);border-radius:15px;overflow:hidden;background:var(--bg)}
.wcp .ph{display:flex;align-items:center;justify-content:center;height:116px;color:rgba(255,255,255,.92)}.wcp .ph svg{width:38px;height:38px}
.wcp .cd b{margin:8px 10px 2px;font-size:13px;line-height:1.3}.wcp .pr{margin:0 10px 8px;font-size:13px}.wcp .pr del{margin-left:6px;font-size:12px;color:var(--mt)}
.wcp .go{margin:auto 10px 10px;padding:7px;border-radius:9px;background:var(--c);color:var(--f);font-size:13px;font-weight:600;text-align:center}
.wcp .kc{margin:8px 0;padding:12px;border:1px solid var(--bd);border-radius:15px;background:var(--bg);box-shadow:0 4px 14px rgba(0,0,0,.06)}.wcp .kc>b{display:block;font-size:14px}.wcp .kc>p{margin:2px 0 6px;font-size:12.5px;color:var(--mt)}
.wcp .fi{margin-top:7px;padding:8px 11px;border:1px solid var(--ib);border-radius:9px;font-size:13px;color:var(--mt)}
.wcp .ck{display:flex;gap:7px;margin:7px 0 2px;font-size:11.5px}.wcp .ck span{flex:none;width:13px;height:13px;margin-top:2px;border:1.5px solid var(--ib);border-radius:3px}
.wcp .bt{display:block;width:100%;margin-top:9px;padding:9px;border-radius:9px;background:var(--c);color:var(--f);font-weight:600;font-size:13px;text-align:center}.wcp .wg{background:#075e54;color:#fff}
.wcp .ln{display:block;margin:7px auto 0;font-size:12px;color:var(--mt);text-decoration:underline}
.wcp .rt{display:flex;justify-content:space-between;margin-top:6px}.wcp .rt span{width:40px;height:40px;display:flex;align-items:center;justify-content:center;border-radius:11px;font-size:23px}
.wcp .w{display:flex;align-items:flex-end;gap:8px;margin:6px 10px 6px;padding:4px 4px 4px 13px;border:1px solid var(--ib);border-radius:22px;background:var(--bg)}.wcp .w:focus-within{border-color:var(--c);box-shadow:0 0 0 1px var(--c)}
.wcp textarea{flex:1;min-height:32px;max-height:96px;padding:6px 0;border:0;outline:0;resize:none;background:none;color:var(--tx);font:inherit;line-height:20px}.wcp textarea::placeholder{color:var(--mt);opacity:1}
.wcp .sd{display:flex;align-items:center;justify-content:center;flex:none;width:32px;height:32px;border-radius:50%;background:var(--c);color:var(--f)}.wcp .sd:disabled{opacity:.35;cursor:default}.wcp .sd svg{width:16px;height:16px}
.wcp .ft{padding:0 12px 8px;text-align:center;font-size:11px;color:var(--mt)}
.wcp .t{position:absolute;bottom:calc(var(--ob) + var(--bs,56px) + 12px);right:var(--os);pointer-events:auto;display:flex;align-items:flex-start;gap:8px;width:260px;max-width:calc(100% - 24px);padding:11px 8px 11px 11px;border-radius:15px;background:var(--bg);color:var(--tx);box-shadow:0 12px 36px rgba(0,0,0,.2)}
.wcp .t>div{flex:1;min-width:0}.wcp .t small{display:block;font-size:12px;color:var(--mt)}.wcp .t p{margin:0;font-size:13.5px}.wcp .t svg{flex:none;width:16px;height:16px;color:var(--mt)}
.wcp .n{position:absolute;top:-3px;right:-3px;min-width:20px;height:20px;padding:0 5px;border:2px solid #fff;border-radius:10px;background:#dc2626;color:#fff;font-size:10.5px;font-weight:700;line-height:16px;text-align:center}
.wcp .rs{position:absolute;top:10px;left:10px;pointer-events:auto;display:flex;align-items:center;gap:5px;padding:5px 10px;border-radius:999px;background:rgba(24,24,27,.82);color:#fff;font-size:12px;font-weight:500}.wcp .rs svg{width:13px;height:13px}
@media (prefers-reduced-motion:no-preference){.wcp .ty i{animation:wcpd 1.2s infinite}.wcp .ty i:nth-child(2){animation-delay:.15s}.wcp .ty i:nth-child(3){animation-delay:.3s}}
@keyframes wcpd{0%,60%,100%{opacity:.35;transform:none}30%{opacity:.9;transform:translateY(-3px)}}
`;

/** Los precios de ejemplo de las tarjetas, en la moneda del negocio. */
const PRICES: Record<string, [number, number, number]> = {
    COP: [189900, 229900, 159900],
    MXN: [1299, 1599, 1099],
    VES: [1890, 2290, 1590],
};

/** El ícono de la burbuja: el elegido (el globo de siempre es el mismo trazo del navegador, `LAUNCHER_ICONS.chat`). */
function BubbleIcon({ path }: { path: string }) {
    return (
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden>
            <path d={path} />
        </svg>
    );
}

function Avatar({ name, photo, online, away = false }: { name: string; photo: string | null; online?: boolean; away?: boolean }) {
    return (
        <span className="av" aria-hidden>
            {photo ? <img src={photo} alt="" referrerPolicy="no-referrer" /> : chatInitial(name)}
            {online ? <span className={away ? 'dt dz' : 'dt'} /> : null}
        </span>
    );
}

/** El texto con el formato de WhatsApp (*negrita*, _cursiva_ y enlaces), sin HTML, como `rich()` del navegador. */
function Rich({ text }: { text: string }) {
    return (
        <>
            {chatPieces(text).map((p, i) =>
                p.kind === 'bold' ? (
                    <b key={i}>{p.text}</b>
                ) : p.kind === 'italic' ? (
                    <i key={i}>{p.text}</i>
                ) : p.kind === 'strike' ? (
                    <s key={i}>{p.text}</s>
                ) : p.kind === 'mono' ? (
                    <code key={i}>{p.text}</code>
                ) : p.kind === 'link' ? (
                    <a key={i} href={p.text} target="_blank" rel="noopener noreferrer nofollow">
                        {p.text}
                    </a>
                ) : (
                    <span key={i}>{p.text}</span>
                ),
            )}
        </>
    );
}

function Bubble({ from, text, time }: { from: 'visitor' | 'agent'; text: string; time?: string }) {
    return (
        <div className={from === 'visitor' ? 'm v' : 'm'}>
            <Rich text={text} />
            {time ? <time className="tm">{time}</time> : null}
        </div>
    );
}

/** «¿Seguimos por WhatsApp o correo?» como sale en la conversación (la casilla sin marcar). */
function ContactCard({ content }: { content: WidgetContent }) {
    const { t } = useTranslation();
    return (
        <div className="kc" data-chat-contact>
            <b>{content.contact_title?.trim() || t('onsite.preview.chat.contactTitle')}</b>
            <p>{content.contact_body?.trim() || t('onsite.preview.chat.contactBody')}</p>
            <div className="fi">{t('onsite.preview.chat.contactName')}</div>
            <div className="fi">{t('onsite.preview.chat.contactPhone')}</div>
            <div className="ck">
                <span />
                {t('onsite.preview.chat.contactConsent')}
            </div>
            <span className="bt">{t('onsite.preview.chat.contactSend')}</span>
            <span className="ln">{t('onsite.preview.chat.contactLater')}</span>
        </div>
    );
}

function Name({ name, photo }: { name: string; photo: string | null }) {
    return (
        <div className="nm">
            <Avatar name={name} photo={photo} />
            <span>{name}</span>
        </div>
    );
}

export function ChatPreview({ content, design, mobile, moment, agentName: fallbackName, live = false, away = false, hours }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { store } = useAudience();
    const canTry = useCan('manageInbox') && live;
    const sandbox = useChatTry(workspace.id);
    const s: ChatSettings = chatSettings(content, design, {
        launcherText: t('onsite.editor.webChat.defaults.launcherText'),
        suggestions: t('onsite.editor.webChat.defaults.suggestions', {
            returnObjects: true,
        }) as string[],
    });
    const l = launcherSettings('web_chat', design);
    // El nombre del agente propio del chat (0.59.0) o el de tu agente o tu negocio.
    const agentName = content.agent_name?.trim() || fallbackName;
    const [lines, setLines] = useState<Line[]>([]);
    const [draft, setDraft] = useState('');
    const list = useRef<HTMLDivElement>(null);
    const seq = useRef(0);
    const talking = lines.length > 0 && moment === 'home';

    // Lo escrito vale solo en el inicio: al cambiar de momento la prueba empieza de nuevo (se ajusta al pintar, sin efecto).
    const [shownMoment, setShownMoment] = useState(moment);
    if (shownMoment !== moment) {
        setShownMoment(moment);
        setLines([]);
    }
    // Al final de la conversación de ejemplo o de lo escrito; el inicio se ve desde arriba (el saludo con su nombre).
    useEffect(() => {
        const el = list.current;
        if (el) el.scrollTop = moment === 'home' && lines.length === 0 ? 0 : el.scrollHeight;
    }, [lines, sandbox.isPending, moment]);

    const time = (h: number, m: number) =>
        dateTimeFormat(workspace.locale, { hour: 'numeric', minute: '2-digit' }).format(new Date(2026, 0, 1, h, m));
    const money = (n: number) => {
        try {
            return tightCurrency(
                new Intl.NumberFormat(workspace.locale, {
                    style: 'currency',
                    currency: workspace.currency,
                    maximumFractionDigits: 0,
                }).format(n),
            );
        } catch {
            return String(n);
        }
    };
    const prices = PRICES[workspace.currency] ?? [49, 59, 39];
    // Fuera de horario (0.59.0): el mensaje con cuándo vuelven a atender y el punto gris, como `away()` del navegador.
    const status = away
        ? chatOfflineText(content, t('onsite.waButton.tomorrowAt', { hour: shortHour(waHours(hours).start) }))
        : content.subtitle?.trim() || t('onsite.preview.chat.instant');
    const title = content.title.trim() || t('onsite.preview.chat.title');
    const greeting = content.greeting?.trim() ?? '';
    const proactive = chatProactive(content);
    const person = t('onsite.preview.chat.person');

    const send = (raw: string) => {
        const text = raw.trim().slice(0, 1000);
        if (!canTry || text === '' || sandbox.isPending) return;
        const mine: Line = { id: ++seq.current, from: 'visitor', text };
        const next = [...lines, mine];
        setLines(next);
        setDraft('');
        const history: ChatTryMessage[] = next
            .filter((l): l is Extract<Line, { from: 'visitor' | 'agent' }> => l.from !== 'note')
            .map((l) => ({
                role: l.from === 'visitor' ? ('user' as const) : ('assistant' as const),
                content: l.text,
            }))
            .slice(-20);
        sandbox.mutate(history, {
            onSuccess: (r) => {
                const add: Line[] = [];
                if (r.reply)
                    add.push({
                        id: ++seq.current,
                        from: 'agent',
                        text: r.reply,
                    });
                if (r.status === 'failed')
                    add.push({
                        id: ++seq.current,
                        from: 'note',
                        text: r.error?.message ?? t('onsite.preview.chat.tryFailed'),
                    });
                else if (r.handoff_reason)
                    add.push({
                        id: ++seq.current,
                        from: 'note',
                        text: t('onsite.preview.chat.tryHandoff'),
                    });
                else if (!r.reply)
                    add.push({
                        id: ++seq.current,
                        from: 'note',
                        text: t('onsite.preview.chat.tryEmpty'),
                    });
                setLines((cur) => [...cur, ...add]);
            },
            onError: () =>
                setLines((cur) => [
                    ...cur,
                    {
                        id: ++seq.current,
                        from: 'note',
                        text: t('onsite.preview.chat.tryFailed'),
                    },
                ]),
        });
    };
    const onKey = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
            e.preventDefault();
            send(draft);
        }
    };

    // Las variables del hub a escala del marco: el botón (56 de 60 px), la ventana (340 × 560 de 384 × 640) y la separación.
    const vars = chatVars(l, s.color.toUpperCase());
    const size = Math.round((l.size * 56) / 60);
    const scaled: Record<string, string> = { ...vars, '--bs': `${size}px` };
    if (l.shape === 'rounded') scaled['--br'] = `${Math.round(size * 0.3)}px`;
    if (vars['--pw']) scaled['--pw'] = `${Math.round((l.width * 340) / 384)}px`;
    if (vars['--ph']) scaled['--ph'] = `${Math.round((l.height * 560) / 640)}px`;
    delete scaled['--obm'];
    delete scaled['--osm'];
    if (size === 56) delete scaled['--bs'];
    const bottom = mobile ? (l.mobileOffsetBottom ?? s.offsetBottom) : s.offsetBottom;
    const sideOffset = mobile ? (l.mobileOffsetSide ?? s.offsetSide) : s.offsetSide;
    const side = mobile && l.mobilePosition ? l.mobilePosition : s.position;
    const style = {
        '--c': s.color,
        '--c2': s.shade,
        '--f': s.fg,
        '--ob': `${Math.round(bottom * 0.75)}px`,
        '--os': `${Math.round(sideOffset * 0.75)}px`,
        ...scaled,
    } as CSSProperties;
    const open = moment !== 'closed';
    const root = ['wcp', side === 'left' ? 'l' : '', s.mode === 'dark' ? 'dk' : s.mode === 'auto' ? 'au' : '', mobile ? 'mb' : '', open ? 'on' : '', l.headerAlways ? 'ha' : '']
        .filter(Boolean)
        .join(' ');
    const asPerson = moment === 'person';
    const home = moment === 'home' && !talking;
    const who = asPerson ? person : agentName;

    let body: ReactNode;
    if (moment === 'home') {
        body = (
            <>
                {greeting ? <Name name={agentName} photo={s.avatar} /> : null}
                {greeting ? <Bubble from="agent" text={greeting} /> : null}
                {talking ? (
                    lines.map((l) =>
                        l.from === 'note' ? (
                            <p key={l.id} className="nt" role="status">
                                {l.text}
                            </p>
                        ) : (
                            <Bubble key={l.id} from={l.from} text={l.text} />
                        ),
                    )
                ) : (
                    <>
                        {s.suggestions.length > 0 ? (
                            <div className="cp" data-chat-suggestions>
                                {s.suggestions.map((q, i) => (
                                    <button key={i} type="button" disabled={!canTry} onClick={() => send(q)}>
                                        {q}
                                    </button>
                                ))}
                            </div>
                        ) : null}
                        {s.whatsapp ? (
                            <div className="kc" data-chat-whatsapp>
                                <b>{content.whatsapp_title?.trim() || t('onsite.preview.chat.waTitle')}</b>
                                <p>{content.whatsapp_body?.trim() || t('onsite.preview.chat.waBody')}</p>
                                <span className="bt wg">{t('onsite.preview.chat.waButton')}</span>
                            </div>
                        ) : null}
                    </>
                )}
                {sandbox.isPending ? (
                    <div className="ty" aria-label={t('onsite.preview.chat.typing')}>
                        <i />
                        <i />
                        <i />
                    </div>
                ) : null}
            </>
        );
    } else if (moment === 'conversation') {
        const ex = store ? 'store' : 'services';
        body = (
            <>
                <span className="dy">{t('onsite.preview.chat.today')}</span>
                <Bubble from="visitor" text={t(`onsite.preview.chat.example.${ex}.q1`)} time={time(10, 21)} />
                <Name name={agentName} photo={s.avatar} />
                <Bubble from="agent" text={t(`onsite.preview.chat.example.${ex}.a1`)} time={time(10, 21)} />
                {store ? (
                    <div className="cs" data-chat-cards>
                        {[0, 1].map((i) => (
                            <div key={i} className="cd">
                                <div
                                    className="ph"
                                    style={{
                                        background: i === 0 ? 'linear-gradient(135deg,#1f2937,#4b5563)' : 'linear-gradient(135deg,#2563eb,#60a5fa)',
                                    }}
                                >
                                    <ShoppingBag aria-hidden />
                                </div>
                                <b>{t('onsite.preview.chat.example.store.product', { n: i + 1 })}</b>
                                <span className="pr">
                                    {money(i === 0 ? prices[0] : prices[2])}
                                    {i === 0 ? <del>{money(prices[1])}</del> : null}
                                </span>
                                <span className="go">{t('onsite.preview.chat.seeProduct')}</span>
                            </div>
                        ))}
                    </div>
                ) : null}
                {s.contact === 'early' ? <ContactCard content={content} /> : null}
                <Bubble from="visitor" text={t(`onsite.preview.chat.example.${ex}.q2`)} time={time(10, 23)} />
                <Name name={agentName} photo={s.avatar} />
                <Bubble from="agent" text={t(`onsite.preview.chat.example.${ex}.a2`)} time={time(10, 23)} />
                <div className="cp" data-chat-options>
                    {(
                        t(`onsite.preview.chat.example.${ex}.options`, {
                            returnObjects: true,
                        }) as string[]
                    ).map((o) => (
                        <button key={o} type="button" tabIndex={-1}>
                            {o}
                        </button>
                    ))}
                </div>
            </>
        );
    } else if (moment === 'person') {
        body = (
            <>
                <span className="dy">{t('onsite.preview.chat.today')}</span>
                <Bubble from="visitor" text={t('onsite.preview.chat.example.person.q1')} time={time(15, 2)} />
                <Name name={agentName} photo={s.avatar} />
                <Bubble from="agent" text={t('onsite.preview.chat.example.person.a1')} time={time(15, 2)} />
                <Name name={person} photo={null} />
                <Bubble
                    from="agent"
                    text={t('onsite.preview.chat.example.person.a2', {
                        name: person,
                    })}
                    time={time(15, 4)}
                />
                {s.contact === 'handoff' ? <ContactCard content={content} /> : null}
            </>
        );
    } else {
        body = (
            <>
                <span className="dy">{t('onsite.preview.chat.today')}</span>
                <Bubble from="visitor" text={t('onsite.preview.chat.example.rating.q1')} time={time(17, 40)} />
                <Name name={agentName} photo={s.avatar} />
                <Bubble from="agent" text={t('onsite.preview.chat.example.rating.a1')} time={time(17, 41)} />
                {s.rating ? (
                    <div className="kc" data-chat-rating>
                        <b>{content.rating_title?.trim() || t('onsite.preview.chat.rateTitle')}</b>
                        <p>{content.rating_body?.trim() || t('onsite.preview.chat.rateBody')}</p>
                        <div className="rt">
                            {['😞', '😕', '😐', '🙂', '😍'].map((e) => (
                                <span key={e}>{e}</span>
                            ))}
                        </div>
                    </div>
                ) : (
                    <p className="nt">{t('onsite.preview.chat.rateOff')}</p>
                )}
            </>
        );
    }

    // La vista previa sobre la burbuja con el chat cerrado: la apertura cuando duda o, si no, una respuesta nueva.
    const teaser = !open ? (proactive.enabled && proactive.text.trim() !== '' ? proactive.text.trim() : null) : null;

    return (
        <div className={root} style={style} data-chat-root>
            <style>{CSS}</style>
            {talking ? (
                <button type="button" className="rs" onClick={() => setLines([])}>
                    <RotateCcw aria-hidden />
                    {t('onsite.preview.chat.restart')}
                </button>
            ) : null}
            {open ? (
                <div className={home ? 'p hm' : 'p'} data-chat-panel>
                    <div className="hd">
                        <Avatar name={who} photo={asPerson ? null : s.avatar} online away={away && !asPerson} />
                        <div>
                            <b>{who}</b>
                            <small>{asPerson ? t('onsite.preview.chat.online') : status}</small>
                        </div>
                        <span className="ib" aria-hidden>
                            <MoreHorizontal />
                        </span>
                        <span className="ib" aria-hidden>
                            <X />
                        </span>
                        <div className="he">{title}</div>
                    </div>
                    <div className="ls" ref={list}>
                        {body}
                    </div>
                    <div className="w">
                        <textarea
                            rows={1}
                            value={draft}
                            placeholder={content.placeholder?.trim() || t('onsite.preview.chat.placeholder')}
                            aria-label={t('onsite.preview.chat.tryLabel')}
                            disabled={!canTry || moment !== 'home'}
                            onChange={(e) => setDraft(e.target.value)}
                            onKeyDown={onKey}
                        />
                        <button
                            type="button"
                            className="sd"
                            aria-label={t('onsite.preview.chat.send')}
                            disabled={!canTry || moment !== 'home' || draft.trim() === '' || sandbox.isPending}
                            onClick={() => send(draft)}
                        >
                            <SendHorizontal aria-hidden />
                        </button>
                    </div>
                    <p className="ft">{t('onsite.preview.chat.privacy')}</p>
                </div>
            ) : null}
            {teaser ? (
                <div className="t" data-chat-teaser>
                    <Avatar name={agentName} photo={s.avatar} />
                    <div>
                        <small>{agentName}</small>
                        <p>{teaser}</p>
                    </div>
                    <X aria-hidden />
                </div>
            ) : null}
            <span className={s.launcher === 'label' && !open ? 'b' : 'b i'} data-chat-bubble>
                {open ? <X aria-hidden /> : l.image ? <img src={l.image} alt="" referrerPolicy="no-referrer" /> : <BubbleIcon path={LAUNCHER_ICONS[l.icon]} />}
                {s.launcher === 'label' && !open ? <span>{s.launcherText.trim() || t('onsite.editor.webChat.defaults.launcherText')}</span> : null}
            </span>
        </div>
    );
}
