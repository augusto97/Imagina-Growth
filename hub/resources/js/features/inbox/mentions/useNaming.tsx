import { AtSign, Users } from 'lucide-react';
import { type ReactNode, type SyntheticEvent, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast, useToasts } from '@/stores/toast';
import { composerMode } from '../lib';
import { PersonStatusLine } from '../StatusMark';
import type { ConversationDetail } from '../types';
import { LINK } from './look';
import { matchMates, nameQuery, namesIn, pickedIn, withAt, withName, withoutNames } from './names';
import { type Stop, useNameGuard } from './NameGuard';
import { type MateOption, useMates } from './useMates';

/** Con las flechas, el elegido no se sale de la lista. */
function keepInView(el: HTMLElement | null) {
    if (el && 'scrollIntoView' in el) el.scrollIntoView({ block: 'nearest' });
}

export interface NamingEditor {
    text: string;
    /** «Nota interna»; si no, «Responder». */
    note: boolean;
    /** La nota es una instrucción para la IA: ahí no se nombra a nadie. */
    forAi: boolean;
    getText: () => string;
    setText: (text: string) => void;
    setNote: (note: boolean) => void;
    /** Lo escrito pasa a ser una nota para el equipo (no una instrucción para la IA). */
    teamNote: () => void;
    /** Lo seleccionado en la caja. */
    selection: () => { start: number; end: number } | null;
    /** El cursor de vuelta a la caja, en ese sitio si se dice. */
    focus: (cursor?: number) => void;
}

/**
 * Nombrar a un compañero con «@» desde el editor (0.88.0, docs/diseno/equipo-en-orden.md §3). En una nota interna, «@» (o el botón) abre
 * la lista de quienes atienden y de los equipos: filtra al escribir, flechas, Enter o Tab, y Escape la cierra. Debajo del texto dice a
 * quién le llegará el aviso.
 *
 * El nombre es texto y **no le llega al cliente**: al pasar la nota a «Responder» se quita y se dice (`toReply`); si queda uno en un
 * mensaje, se avisa al escribirlo y al enviarlo se pregunta (`stops`). Con una sola persona en el negocio, nada de esto existe.
 */
export function useNaming(c: ConversationDetail, editor: NamingEditor) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { text, note, forAi } = editor;
    const { mates, loading } = useMates(note || text.includes('@'));
    const guard = useNameGuard(c, mates);
    const id = `inbox-names-${c.id}`;
    const list = (names: string[]) => new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names);

    const [cursor, setCursor] = useState(0);
    // Escape la cierra para esa «@», y elegir a alguien también: «@Ana mira» no vuelve a buscar mientras siga diciendo «Ana».
    const [shut, setShut] = useState<{ at: number; name: string } | null>(null);
    if (shut !== null && text.charAt(shut.at) !== '@') setShut(null);
    const asked = note && !forAi && mates.length > 0 ? nameQuery(text, Math.min(cursor, text.length), mates) : null;
    const query = asked !== null && !(shut?.at === asked.at && text.startsWith(shut.name, shut.at + 1)) ? asked : null;
    const entries = query === null ? [] : matchMates(mates, query.query);
    const [moved, setMoved] = useState<{ query: string; to: string } | null>(null);
    const highlight = Math.max(moved?.query === query?.query ? entries.findIndex((m) => m.id === moved?.to) : -1, 0);
    const optionId = (n: number) => `${id}-${n}`;

    // A quién se eligió en la lista: con eso el hub sabe cuál de dos que se llaman igual.
    const [picked, setPicked] = useState<string[]>([]);
    const put = (next: { text: string; cursor: number }) => {
        editor.setText(next.text);
        setCursor(next.cursor);
        editor.focus(next.cursor);
    };
    const pick = (n: number) => {
        const mate = entries[n];
        if (!mate || query === null) return;
        setPicked((now) => [...now.filter((x) => x !== mate.id), mate.id]);
        setShut({ at: query.at, name: mate.name });
        put(withName(text, Math.min(cursor, text.length), query.at, mate.name));
    };
    /** Las flechas, Enter, Tab y Escape con la lista abierta. true: la tecla ya hizo lo suyo. */
    const onKey = (key: string): boolean => {
        if (entries.length === 0 || query === null) return false;
        if (key === 'ArrowDown' || key === 'ArrowUp') {
            const next = entries[(highlight + (key === 'ArrowDown' ? 1 : -1) + entries.length) % entries.length];
            if (next) setMoved({ query: query.query, to: next.id });
        } else if (key === 'Enter' || key === 'Tab') pick(highlight);
        else if (key === 'Escape') setShut({ at: query.at, name: '' });
        else return false;
        return true;
    };
    const call = () => {
        const { start, end } = editor.selection() ?? { start: text.length, end: text.length };
        // Con una «@» ya puesta, se vuelve a abrir su lista en vez de poner otra.
        if (nameQuery(text, end, mates) !== null) {
            setShut(null);
            setCursor(end);
            editor.focus(end);
        } else put(withAt(text, start, end));
    };

    // Los nombres que ya están en el texto, sin el que se está buscando en la lista.
    const found = useMemo(() => namesIn(text, mates), [text, mates]);
    const said = entries.length > 0 ? found.filter((f) => f.at !== query?.at) : found;
    const chosen = (ids: string[]) => (ids.length === 1 ? ids : ids.filter((x) => picked.includes(x)));
    const reached = [...new Set(said.flatMap((f) => chosen(f.ids)))].flatMap((x) => mates.find((m) => m.id === x)?.name ?? []);
    const unsure = said.find((f) => chosen(f.ids).length === 0);

    const kept = useRef<{ was: string; now: string; notice: number } | null>(null);
    /** Los nombres que se quitaron ya no van a volver (o ya volvieron): su aviso se cierra. */
    const settle = () => {
        if (kept.current !== null) useToasts.getState().dismiss(kept.current.notice);
        kept.current = null;
    };
    /** Pasa a «Responder»: los nombres del equipo se quitan y se dice. */
    const toReply = () => {
        const was = editor.getText();
        const now = note ? withoutNames(was, mates) : was;
        // Con la ventana cerrada, «Responder» no tiene caja: lo escrito espera como está y, si algún día va a salir, se pregunta.
        if (now !== was && composerMode(c) !== 'template') {
            settle();
            editor.setText(now);
            const notice = toast.undo(
                t('named.removed', { count: namesIn(was, mates).length }),
                t('named.backToNote'),
                () => {
                    if (editor.getText() === now) editor.setText(was);
                    kept.current = null;
                    editor.setNote(true);
                    editor.focus();
                },
                t('named.removedHelp'),
            );
            kept.current = { was, now, notice };
        }
        editor.setNote(false);
    };
    /** Pasa a «Nota interna»: si no se cambió nada, los nombres que se habían quitado vuelven. */
    const toNote = () => {
        if (!note && kept.current !== null && editor.getText() === kept.current.now) editor.setText(kept.current.was);
        settle();
        editor.setNote(true);
    };

    const popup =
        entries.length > 0 ? (
            <div className="igr:absolute igr:bottom-full igr:left-0 igr:z-10 igr:mb-1.5 igr:flex igr:max-h-[min(22rem,45vh)] igr:w-88 igr:max-w-full igr:flex-col igr:rounded-lg igr:border igr:bg-popover igr:shadow-lg">
                <p id={`${id}-title`} className="igr:px-3 igr:pt-2 igr:pb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                    {t('named.list')}
                </p>
                <ul id={id} role="listbox" aria-labelledby={`${id}-title`} aria-describedby={`${id}-help`} className="igr:min-h-0 igr:overflow-y-auto igr:overscroll-contain">
                    {entries.map((mate, n) => (
                        <li key={mate.id} id={optionId(n)} ref={n === highlight ? keepInView : undefined} role="option" aria-selected={n === highlight}>
                            <button
                                type="button"
                                tabIndex={-1}
                                className={cn('igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:px-3 igr:py-1.5 igr:text-left igr:pointer-coarse:min-h-11', n === highlight && 'igr:bg-accent')}
                                onMouseDown={(e) => {
                                    e.preventDefault();
                                    pick(n);
                                }}
                            >
                                <MateRow mate={mate} />
                            </button>
                        </li>
                    ))}
                </ul>
                <p id={`${id}-help`} className="igr:border-t igr:px-3 igr:py-1.5 igr:text-caption igr:text-muted-foreground">
                    {t('named.listHelp')}
                </p>
            </div>
        ) : null;

    const says = (): ReactNode => {
        if (said.length === 0) return null;
        if (forAi) return t('named.forAi');
        if (!note) {
            return (
                <>
                    {t('named.toCustomer')}{' '}
                    <button
                        type="button"
                        className={LINK}
                        onClick={() => {
                            editor.teamNote();
                            editor.focus();
                        }}
                    >
                        {t('named.makeNote')}
                    </button>
                </>
            );
        }
        if (unsure) return t('named.which', { name: unsure.label });
        return t('named.will', { count: reached.length, names: list(reached) });
    };

    return {
        list: popup,
        onKey,
        /** Lo que va en la caja. Mientras se busca un nombre, la lista sigue al cursor; pasar por uno que ya está puesto no la abre. */
        field: {
            ...(asked !== null ? { onSelect: (e: SyntheticEvent<HTMLTextAreaElement>) => setCursor(e.currentTarget.selectionEnd) } : {}),
            ...(entries.length > 0 ? { 'aria-controls': id, 'aria-activedescendant': optionId(highlight) } : {}),
        },
        /** Al escribir: dónde quedó el cursor, que puede ir en la mitad del texto. */
        track: (el: HTMLTextAreaElement) => setCursor(el.selectionEnd),
        /** «Nombrar a alguien»: pone la «@» y abre la lista. */
        button:
            note && !forAi && mates.length > 0 ? (
                <Button size="sm" variant="ghost" className="igr:size-8 igr:shrink-0 igr:px-0 igr:pointer-coarse:size-10" onClick={call} title={t('named.button')}>
                    <AtSign aria-hidden />
                    <span className="igr:sr-only">{t('named.button')}</span>
                </Button>
            ) : null,
        /** Debajo del texto: a quién le llegará el aviso o, en un mensaje, que esto le llega al cliente. */
        line:
            mates.length > 0 ? (
                <p role="status" className={cn('igr:px-3 igr:pb-1 igr:text-caption igr:text-pretty igr:empty:hidden', note && !forAi && !unsure ? 'igr:text-muted-foreground' : 'igr:text-warning')}>
                    {says()}
                </p>
            ) : null,
        /** ¿Hay a quién nombrar? */
        offered: mates.length > 0,
        /** Falta saber quiénes son: en un mensaje con «@», «Enviar» espera ese instante. */
        loading: !note && loading,
        /** Lo que se manda al guardar la nota. */
        mentions: (body: string): { mentions?: string[] } => {
            const ids = pickedIn(body, picked, mates);
            return ids.length > 0 ? { mentions: ids } : {};
        },
        /** Dice a quién se le avisó y a quién no se supo. */
        tell: ({ told = [], which = [] }: { told?: string[]; which?: string[] }) => {
            if (told.length > 0) toast.success(t('named.saved'), t('named.told', { count: told.length, names: list(told) }));
            else toast.success(t('inbox.notes.saved'));
            for (const name of which) toast.info(t('named.notTold', { name }), t('named.notToldHelp'));
        },
        toReply,
        toNote,
        /** Un mensaje que lleva un nombre del equipo: true si se detuvo y se preguntó. */
        stops: (stop: Omit<Stop, 'written'>) => {
            const stopped = guard.stops({ ...stop, written: editor.getText().trim() });
            if (stopped) settle();
            return stopped;
        },
        dialog: guard.dialog,
    };
}

function MateRow({ mate }: { mate: MateOption }) {
    const { t } = useTranslation();
    return (
        <>
            {mate.kind === 'user' ? (
                <Avatar name={mate.name} seed={mate.id} size="sm" />
            ) : (
                <span aria-hidden className="igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-muted-foreground">
                    <Users className="igr:size-4" />
                </span>
            )}
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{mate.name}</span>
                {mate.person ? <PersonStatusLine person={mate.person} /> : <span className="igr:text-caption igr:text-muted-foreground">{t('named.members', { count: mate.members ?? 0 })}</span>}
            </span>
        </>
    );
}
