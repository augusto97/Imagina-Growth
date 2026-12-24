import { type FocusEvent, type MouseEvent, type PointerEvent, type RefObject, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useMedia } from '@/hooks/useMedia';
import { toast } from '@/stores/toast';
import type { ConversationListQuery } from '../api';
import type { RowExtras } from '../ListRowExtras';
import { useInboxShortcuts } from '../shortcuts';
import { useStatusClock } from '../statusClock';
import type { ConversationSummary } from '../types';
import { useBulkChats, useUndoBulk } from './api';
import { chosenRows, hiddenPicks, isFull, MAX_PICKS, NO_PICKS, pickRows, type Picks, pickThrough, togglePick } from './picks';
import { type BulkNames, type BulkRequest, bulkText, keepsPicks, undoText } from './results';

/** Los menús de la barra: con el teclado también se abren (E cierra, S pospone). `reply`: escoger una respuesta rápida. */
export type BulkMenu = 'assign' | 'labels' | 'snooze' | 'close' | 'more' | 'reply';

/** Lo que responde pedir la página siguiente de la lista (TanStack Query). */
interface NextPage {
    data?: { data: ConversationSummary[] };
    hasNextPage?: boolean;
    isFetchNextPageError?: boolean;
}

/** El chat de la fila donde está el puntero o el foco. */
const rowId = (target: EventTarget | null) => (target instanceof Element ? (target.closest('li')?.querySelector('[data-conversation]')?.getAttribute('data-conversation') ?? null) : null);

/**
 * Elegir varios chats de la lista y hacer algo con ellos (0.88.0, docs/diseno/equipo-en-orden.md §2). Con el mouse, la casilla que sale en
 * el sitio de la foto; con el dedo, mantener presionado; con el teclado, X. Lo elegido va por su ID (`picks.ts`): sigue ahí aunque la
 * lista cambie de orden, de filtro o de página.
 *
 * Lo que recibe cada fila es estable y los que no cambian no se vuelven a pintar, también con 50 elegidos.
 */
export function usePicks({ rows, list, view, selected, onSelect, extras, listRef, hidden }: {
    rows: ConversationSummary[];
    list: ConversationListQuery;
    /** Qué lista es (sus filtros): «Elegir todos» no sigue con otra. */
    view: string;
    selected: string | undefined;
    onSelect: (id: string) => void;
    extras: RowExtras;
    listRef: RefObject<HTMLDivElement | null>;
    /** En el celular, con un chat abierto encima, la lista no se ve: sus atajos no actúan. */
    hidden: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const me = useMe().data?.user;
    const clock = useStatusClock();
    const [picks, setPicks] = useState<Picks>(NO_PICKS);
    // Lo elegido es de un negocio: al cambiar a otro sin salir de la pantalla, se suelta.
    const [ofWorkspace, setOfWorkspace] = useState(workspace.id);
    if (ofWorkspace !== workspace.id) {
        setOfWorkspace(workspace.id);
        setPicks(NO_PICKS);
    }
    const [menu, setMenu] = useState<BulkMenu | null>(null);
    const [loadingAll, setLoadingAll] = useState(false);
    const bulk = useBulkChats(workspace.id);
    const undo = useUndoBulk(workspace.id);
    const touch = useMedia('(pointer: coarse)');
    const count = picks.chats.size;
    const picking = count > 0;

    // Lo último, para que lo que reciben las filas no cambie en cada render.
    const live = useRef({ rows, list, view, selected, onSelect, picks, picking, touch, t });
    useEffect(() => {
        live.current = { rows, list, view, selected, onSelect, picks, picking, touch, t };
    });
    /** El último chat que se tocó al elegir. */
    const last = useRef<string | null>(null);
    const put = useCallback((next: Picks) => {
        last.current = next.anchor ?? live.current.picks.anchor;
        live.current.picks = next;
        live.current.picking = next.chats.size > 0;
        setPicks(next);
    }, []);

    const pick = useCallback(
        (id: string, through = false) => {
            const now = live.current;
            const row = now.rows.find((r) => r.id === id) ?? now.picks.chats.get(id)?.row;
            if (!row) return;
            // Sin ninguno elegido, Mayús cuenta desde el chat abierto.
            const from = now.picks.anchor === null && now.selected !== undefined ? { ...now.picks, anchor: now.selected } : now.picks;
            const next = through ? pickThrough(from, now.rows, id) : togglePick(now.picks, row);
            if (isFull(next) && !next.chats.has(id)) toast.info(now.t('inboxBulk.bar.full', { count: MAX_PICKS }));
            put(next);
        },
        [put],
    );

    // Con qué se tocó por última vez: el dedo elige mientras se elige; el mouse abre el chat, que para elegir tiene la casilla.
    const pointer = useRef('');
    const tap = useCallback(
        (id: string, shift = false) => {
            const now = live.current;
            if (shift) pick(id, true);
            else if (now.picking && (now.touch || pointer.current === 'touch')) pick(id);
            else now.onSelect(id);
        },
        [pick],
    );

    // El chat señalado: el último que se tocó con el puntero o con el foco; si no hay, el abierto.
    const pointed = useRef<string | null>(null);
    useEffect(() => {
        pointed.current = null;
    }, [selected]);
    const point = (e: PointerEvent | FocusEvent) => {
        if ('pointerType' in e && e.pointerType === 'touch') return;
        pointed.current = rowId(e.target) ?? pointed.current;
    };
    const unpoint = () => {
        pointed.current = null;
    };
    const area = {
        onPointerDownCapture: (e: PointerEvent) => {
            pointer.current = e.pointerType;
        },
        onPointerOver: point,
        onPointerMove: point,
        onPointerLeave: unpoint,
        onFocus: point,
        onBlur: unpoint,
        // Mayús y clic en una lista marcaba el texto de las filas.
        onMouseDown: (e: MouseEvent) => {
            if (e.shiftKey) e.preventDefault();
        },
    };

    const clear = () => {
        put(NO_PICKS);
        setMenu(null);
    };

    // Al salir la barra, que va abajo y le quita alto a la lista, el que se acaba de elegir sigue a la vista. Al irse, si el foco estaba en
    // ella, vuelve al último chat que se tocó: se quedaba en ninguna parte.
    useEffect(() => {
        const find = (id: string | null) => (id === null ? null : listRef.current?.querySelector<HTMLElement>(`[data-conversation="${CSS.escape(id)}"]`));
        if (picking) {
            const row = find(live.current.picks.anchor);
            if (row && 'scrollIntoView' in row) row.scrollIntoView({ block: 'nearest' });
            return undefined;
        }
        if (last.current === null || live.current.touch) return undefined;
        const id = last.current;
        last.current = null;
        const timer = window.setTimeout(() => {
            if (document.activeElement === null || document.activeElement === document.body) find(id)?.focus({ preventScroll: true });
        }, 0);
        return () => window.clearTimeout(timer);
    }, [picking, listRef]);

    /** «Elegir todos»: los de esta vista, pidiendo las páginas que falten, hasta el tope. Se detiene si se cambió la vista o se soltó la selección. */
    const pickAll = async () => {
        const at = live.current.view;
        put(pickRows(live.current.picks, live.current.rows));
        const wants = () => live.current.picking && live.current.view === at && !isFull(live.current.picks);
        let more = live.current.list.hasNextPage === true;
        setLoadingAll(more);
        while (more && wants()) {
            const page = (await live.current.list.fetchNextPage?.()) as NextPage | undefined;
            if (!page?.data || !wants()) break;
            if (page.isFetchNextPageError) {
                // Se dice: si no, los que ya estaban en la lista parecerían ser todos.
                toast.error(t('inboxBulk.bar.allFailed'), t('inboxBulk.bar.allFailedHelp', { count: live.current.picks.chats.size }));
                break;
            }
            put(pickRows(live.current.picks, page.data.data));
            more = page.hasNextPage === true;
        }
        setLoadingAll(false);
    };

    // Con promesas y no con los avisos de cada envío: así se dice cómo terminó, y se puede deshacer, aunque ya se haya cambiado de pantalla.
    const undoLast = (token: string) =>
        undo.mutateAsync(token).then(
            (result) => {
                const { title, detail } = undoText(result, { t });
                toast.info(title, detail);
            },
            (e: unknown) => toast.error(t('inboxBulk.result.undoFailed'), errorMessage(e, t)),
        );
    const run = (request: BulkRequest, names: BulkNames = {}) => {
        if (bulk.isPending) return;
        void bulk.mutateAsync({ picks: live.current.picks, request }).then(
            (result) => {
                const { title, detail } = bulkText(request, result, names, clock);
                const { undo: token } = result;
                if (token !== null) toast.undo(title, t('common.undo'), () => void undoLast(token), detail);
                else toast.info(title, detail);
                setMenu(null);
                if (!keepsPicks(request, result)) clear();
            },
            (e: unknown) => {
                toast.error(errorMessage(e, t));
                setMenu(null);
            },
        );
    };

    const pickPointed = (through: boolean) => {
        const id = pointed.current ?? selected;
        if (id !== undefined) pick(id, through);
    };
    const open = (next: BulkMenu) => (bulk.isPending ? undefined : setMenu(next));
    // Con chats elegidos, las teclas del chat son de los elegidos: cerrar el que está abierto al lado sería otra cosa. Escucha antes que él
    // porque la lista se monta primero, así que no se quita ni se pone según haya algo elegido.
    const own = picking && !hidden;
    useInboxShortcuts({
        pick: hidden ? undefined : () => pickPointed(false),
        pickThrough: hidden ? undefined : () => pickPointed(true),
        unpick: own ? () => clear() : undefined,
        close: own ? () => open('close') : undefined,
        pending: own ? () => open('snooze') : undefined,
        assignMe: own ? () => (me ? run({ action: 'assign', user_id: me.id }, { me: true, name: me.name }) : undefined) : undefined,
        take: own ? () => open('assign') : undefined,
        giveBack: own ? () => open('more') : undefined,
    });

    const chosen = useMemo(() => chosenRows(picks, rows), [picks, rows]);
    const { onPrefetch, onSwipe } = extras;
    // Mientras se elige, deslizar no cierra ni asigna: un dedo torcido cerraría un chat.
    const rowExtras = useMemo<RowExtras>(() => ({ onPrefetch, onHold: pick, ...(picking ? {} : { onSwipe }) }), [onPrefetch, onSwipe, pick, picking]);
    return {
        picks,
        picking,
        count,
        /** Cada uno como está ahora en la lista. */
        chosen,
        hidden: hiddenPicks(picks, rows),
        full: isFull(picks),
        /** Queda alguno por elegir en esta vista. */
        canPickAll: !isFull(picks) && (list.hasNextPage === true || rows.some((r) => !picks.chats.has(r.id))),
        loadingAll,
        pickAll,
        clear,
        pick,
        tap,
        touch,
        area,
        rowExtras,
        menu,
        setMenu,
        run,
        busy: bulk.isPending ? bulk.variables.request.action : null,
    };
}

export type PicksControl = ReturnType<typeof usePicks>;
